#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
script="$root/.github/scripts/deploy-backend.sh"
bash -n "$script"
# The framework publishes an inactive template; an installed project may activate it.
if [[ "${GITHUB_REPOSITORY:-}" == "Symsvel-Framework/symsvel-back" || ! -f "$root/.symsvel/project.json" ]]; then
    test -f "$root/.github/workflows/deploy.yml.stub"
    test ! -f "$root/.github/workflows/deploy.yml"
else
    test -f "$root/.github/workflows/deploy.yml.stub" || test -f "$root/.github/workflows/deploy.yml"
fi

# Exercise the exact CI qualification shell block without GitHub or SSH.
stub="$root/.github/workflows/deploy.yml.stub"
[[ -f "$stub" ]] || stub="$root/.github/workflows/deploy.yml"
grep -Fxq '  workflow_run:' "$stub"
grep -Fxq '    workflows: [CI]' "$stub"
grep -Fxq '    types: [completed]' "$stub"
if grep -Fxq '  push:' "$stub"; then exit 1; fi
grep -Fq "github.event.workflow_run.conclusion == 'success'" "$stub"
grep -Fq "github.event.workflow_run.event == 'push'" "$stub"
grep -Fq 'github.event.workflow_run.head_repository.full_name == github.repository' "$stub"
grep -Fq 'ref: ${{ needs.qualify.outputs.sha }}' "$stub"
gate_dir=$(mktemp -d)
(
    trap 'rm -rf -- "$gate_dir"' EXIT
    awk '
      /^      - name: Verify qualified main revision$/ { active=1; next }
      active && /^        run: \|$/ { script=1; next }
      script && /^          / { sub(/^          /, ""); print; next }
      script { exit }
    ' "$stub" > "$gate_dir/gate"
    test -s "$gate_dir/gate"
    bash -n "$gate_dir/gate"
    cat > "$gate_dir/gh" <<'GH'
#!/usr/bin/env bash
set -euo pipefail
case "$2" in
    */git/ref/heads/main) printf '%s\n' "$FIXTURE_MAIN" ;;
    */actions/workflows/ci.yml/runs*) printf '%s\n' "$FIXTURE_CI" ;;
    *) exit 99 ;;
esac
GH
    chmod +x "$gate_dir/gh"
    sha=0123456789012345678901234567890123456789
    other=abcdef0123456789abcdef0123456789abcdef01
    qualify() {
        local expected=$1 event=$2 main=$3 ci=$4 actual=0
        : > "$gate_dir/result"
        env PATH="$gate_dir:$PATH" GITHUB_REPOSITORY=example/project GITHUB_EVENT_NAME="$event" \
            GITHUB_OUTPUT="$gate_dir/result" DEPLOY_SHA="$sha" FIXTURE_MAIN="$main" FIXTURE_CI="$ci" \
            bash "$gate_dir/gate" || actual=$?
        [[ "$actual" == "$expected" ]]
    }
    qualify 0 workflow_run "$sha" success
    grep -Fxq "sha=$sha" "$gate_dir/result"
    qualify 0 workflow_run "$sha" failure
    test ! -s "$gate_dir/result"
    qualify 0 workflow_run "$sha" cancelled
    test ! -s "$gate_dir/result"
    qualify 0 workflow_run "$other" success
    test ! -s "$gate_dir/result"
    qualify 1 workflow_dispatch "$sha" ''
    test ! -s "$gate_dir/result"
    qualify 0 workflow_dispatch "$sha" success
    grep -Fxq "sha=$sha" "$gate_dir/result"
)

tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
export GIT_CONFIG_GLOBAL="$tmp/gitconfig" GIT_CONFIG_NOSYSTEM=1
git config --global user.name Fixture
git config --global user.email fixture@example.test
git init -q -b main "$tmp/source"
mkdir -p "$tmp/source/public" "$tmp/source/src/Setup" "$tmp/source/src/Maintenance" "$tmp/bin"
cp "$root/public/index.php" "$tmp/source/public/index.php"
cp "$root/src/Maintenance/TechnicalMaintenance.php" "$tmp/source/src/Maintenance/TechnicalMaintenance.php"
printf '{}\n' > "$tmp/source/composer.json"
printf '{}\n' > "$tmp/source/composer.lock"
touch "$tmp/source/src/Setup/StandaloneSetup.php"
git -C "$tmp/source" add .
git -C "$tmp/source" commit -qm fixture
revision="$(git -C "$tmp/source" rev-parse HEAD)"
git config --global url."file://$tmp/source".insteadOf git@github.com:example/project.git
cat > "$tmp/bin/composer" <<'COMPOSER'
#!/usr/bin/env bash
set -eu
[[ "$*" == "install --prefer-dist --no-interaction --no-progress" ]]
mkdir -p vendor
touch vendor/autoload.php vendor/autoload_runtime.php
printf '%s\n' "$*" > composer-called
COMPOSER
cat > "$tmp/bin/php" <<'PHP'
#!/usr/bin/env bash
exit 0
PHP
chmod +x "$tmp/bin/composer" "$tmp/bin/php"
export PATH="$tmp/bin:$PATH"

# The persistent volume already exists beside the checkout. Compare structure,
# permissions, file identity and bytes after every delivery attempt, including
# rejected preflight, a failed HTTP gate, failed verification and exact resume.
storage="$tmp/fresh/storage"
mkdir -p "$storage/public/pages" "$storage/private/invoices/2026" "$storage/system/templates"
chmod 0711 "$storage"
chmod 0755 "$storage/public" "$storage/public/pages"
chmod 0700 "$storage/private" "$storage/private/invoices" "$storage/private/invoices/2026" "$storage/system" "$storage/system/templates"
printf 'public fixture\000bytes\n' > "$storage/public/pages/hero.webp"
printf 'private fixture\000bytes\n' > "$storage/private/invoices/2026/invoice.pdf"
printf 'internal fixture\000bytes\n' > "$storage/system/templates/mail.html"
printf 'hidden recovery fixture\n' > "$storage/.documents-recovery-fixture"
chmod 0644 "$storage/public/pages/hero.webp"
chmod 0600 "$storage/private/invoices/2026/invoice.pdf" "$storage/system/templates/mail.html" "$storage/.documents-recovery-fixture"

storage_manifest() (
    set -euo pipefail
    cd -- "$storage"
    LC_ALL=C find . -printf '%P|%y|%m|%U|%G|%i|%l\n' | LC_ALL=C sort
    LC_ALL=C find . -type f -print0 | LC_ALL=C sort -z | xargs -0 -r sha256sum
)
storage_manifest > "$tmp/storage-before"
assert_storage_unchanged() {
    if ! storage_manifest > "$tmp/storage-after" || ! diff -u "$tmp/storage-before" "$tmp/storage-after"; then
        printf '%s\n' 'Backend delivery modified persistent document storage.' >&2
        exit 1
    fi
}

deploy_checked() {
    local status=0
    bash "$script" "$@" || status=$?
    assert_storage_unchanged
    return "$status"
}

reject() {
    if deploy_checked "$@" false "" https://api.example.com/api/health; then
        printf '%s\n' "Unexpected successful deployment: $*" >&2
        exit 1
    fi
}
mkdir -p "$tmp/fresh/backend" "$tmp/occupied/backend" "$tmp/initialized/backend" "$tmp/initialized/.symsvel" "$tmp/moved/backend" "$tmp/linked"
printf 'keep' > "$tmp/occupied/backend/.env.local"
printf 'state' > "$tmp/initialized/.symsvel/setup.json"
ln -s "$tmp/fresh/backend" "$tmp/linked/backend"
reject "$tmp/occupied/backend" example/project "$revision"
test "$(cat "$tmp/occupied/backend/.env.local")" = keep
reject "$tmp/initialized/backend" example/project "$revision"
test "$(cat "$tmp/initialized/.symsvel/setup.json")" = state
test -z "$(find "$tmp/initialized/backend" -mindepth 1 -print -quit)"
reject "$tmp/linked/backend" example/project "$revision"
reject "$tmp/moved/backend" example/project 0000000000000000000000000000000000000000
test ! -e "$tmp/moved/backend/composer-called"
deploy_checked "$tmp/fresh/backend" example/project "$revision" false "" https://api.example.com/api/health
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$revision"
test -f "$tmp/fresh/backend/vendor/autoload_runtime.php"
test -f "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
reject "$tmp/fresh/backend" example/project "$revision"
printf '%s\n' "Backend deployment fixture passed"

# Test the production update path using a real local Git remote and stand-ins
# for PHP/Composer. Full SQL behavior is covered in Tooling and Back integration.
git -C "$tmp/source" config user.name Fixture
git -C "$tmp/source" config user.email fixture@example.test
mkdir -p "$tmp/source/.symsvel" "$tmp/source/scripts" "$tmp/source/bin" "$tmp/source/migrations"
printf '{"schema":1,"entries":[]}\n' > "$tmp/source/.symsvel/translation-sources.json"
printf '{}\n' > "$tmp/source/.symsvel/modules.json"
printf '<?php\n' > "$tmp/source/scripts/symsvel-module-precache.php"
cat > "$tmp/source/bin/console" <<'VERIFY'
<?php
$root = dirname(__DIR__, 2);
$state = json_decode((string) file_get_contents($root.'/.symsvel/maintenance.json'), true, 8, JSON_THROW_ON_ERROR);
$expected = ['symsvel:production:verify', '--env=prod', '--no-interaction', '--revision='.$state['revision']];
if (array_slice($argv, 1) !== $expected) exit(3);
$lock = fopen($root.'/.symsvel/maintenance-requests.lock', 'rb');
if (flock($lock, LOCK_SH | LOCK_NB)) exit(4);
file_put_contents(getenv('CALLS'), "verify\n", FILE_APPEND);
exit(getenv('FAIL_VERIFY') === '1' ? 1 : 0);
VERIFY
printf '<?php\n' > "$tmp/source/migrations/Version20261201000001.php"
printf '{"packages":[],"packages-dev":[]}\n' > "$tmp/source/composer.lock"
git -C "$tmp/source" add .
git -C "$tmp/source" commit -qm assembled
next="$(git -C "$tmp/source" rev-parse HEAD)"
mkdir -p "$tmp/fresh/.symsvel"
printf '{"schema":1,"status":"completed"}' > "$tmp/fresh/.symsvel/setup.json"
printf 'STORAGE_ROOT="%s"\nSTORAGE_PUBLIC_URL=""\nPRIVATE_FIXTURE="keep private env"\n' "$storage" > "$tmp/fresh/backend/.env.local"
cp "$tmp/fresh/backend/.env.local" "$tmp/expected-env"
rm "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
rm "$tmp/fresh/backend/composer-called"
touch "$tmp/fresh/.symsvel/maintenance-requests.lock"
tooling_dir="${SYMSVEL_DELIVERY_TOOLING_DIR:-$root/vendor/symsvel-framework/tooling}"
installed="$tmp/fresh/backend/vendor/symsvel-framework/tooling"
mkdir -p "$installed/bin" "$installed/src/Installation"
cp "$tooling_dir/bin/symsvel-production-deliver.php" "$installed/bin/"
for class in SetupState TechnicalMaintenanceState GitProductionDelivery; do
    cp "$tooling_dir/src/Installation/$class.php" "$installed/src/Installation/"
done
# Stub only the application and Composer. Use real PHP for release preflight.
# The previous fixture installed a php shim, so find PHP without its bin dir.
real_php="$(PATH="${PATH#"$tmp/bin:"}" command -v php)"
cat > "$tmp/bin/php" <<'PHP'
#!/usr/bin/env bash
set -eu
if [[ "$1" == -r ]]; then
    if [[ "$2" == *'PHP_VERSION_ID'* && "$2" != *'setup.json'* ]]; then
        exit 0
    fi
    exec "$REAL_PHP" "$@"
fi
if [[ "$1" == */bin/symsvel-production-deliver.php ]]; then
    exec "$REAL_PHP" "$@"
fi
printf '%s\n' "$*" >> "$CALLS"
PHP
cat > "$tmp/bin/composer" <<'COMPOSER'
#!/usr/bin/env bash
set -eu
[[ "$*" == "install --prefer-dist --no-interaction --no-progress --no-scripts" ]]
test -f ../.symsvel/maintenance.json
printf '%s\n' "$*" >> "$CALLS"
COMPOSER
cat > "$tmp/bin/curl" <<'CURL'
#!/usr/bin/env bash
set -eu
test -f ../.symsvel/maintenance.json
printf '%s\n' 'technical-gate' >> "$CALLS"
printf '%s\n%s' '{"maintenance":true,"maintenance_mode":"technical","error":{"code":"maintenance"}}' "${HEALTH_STATUS:-503}"
CURL
chmod +x "$tmp/bin/composer" "$tmp/bin/php" "$tmp/bin/curl"
export REAL_PHP="$real_php" CALLS="$tmp/update-calls"
reject "$tmp/fresh/backend" example/project "$next"
test ! -e "$CALLS"
deploy_checked "$tmp/fresh/backend" example/project "$next" true "" https://api.fixture.test/api/health
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
cmp "$tmp/expected-env" "$tmp/fresh/backend/.env.local"
test "$(cat "$tmp/fresh/.symsvel/setup.json")" = '{"schema":1,"status":"completed"}'
test ! -e "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
grep -Fx 'install --prefer-dist --no-interaction --no-progress --no-scripts' "$CALLS"
grep -Fx 'bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed' "$CALLS"
grep -Fx 'technical-gate' "$CALLS"
test "$(head -n 1 "$CALLS")" = technical-gate
test "$(tail -n 1 "$CALLS")" = verify
test ! -e "$tmp/fresh/.symsvel/maintenance.json"
# The native automatic path never invokes a server-specific hook. A failed
# public gate proof prevents every mutation; failed readiness retains the SHA.
if deploy_checked "$tmp/moved/backend" example/project "$next" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
printf 'second release\n' > "$tmp/source/release.txt"
git -C "$tmp/source" add release.txt
git -C "$tmp/source" commit -qm 'second release'
second="$(git -C "$tmp/source" rev-parse HEAD)"
: > "$CALLS"
if HEALTH_STATUS=200 deploy_checked "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(cat "$CALLS")" = technical-gate
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
test -f "$tmp/fresh/.symsvel/maintenance.json"
test "$(cat "$tmp/fresh/backend/.git/symsvel-deploy.pending")" = "$second"
: > "$CALLS"
if FAIL_VERIFY=1 deploy_checked "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(head -n 1 "$CALLS")" = technical-gate
test "$(tail -n 1 "$CALLS")" = verify
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$second"
test -f "$tmp/fresh/.symsvel/maintenance.json"
printf 'third release\n' > "$tmp/source/release.txt"
git -C "$tmp/source" commit -qam 'third release'
third="$(git -C "$tmp/source" rev-parse HEAD)"
if deploy_checked "$tmp/fresh/backend" example/project "$third" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$second"
deploy_checked "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health
test "$(tail -n 1 "$CALLS")" = verify
test ! -e "$tmp/fresh/.symsvel/maintenance.json"
test ! -e "$tmp/fresh/backend/.git/symsvel-deploy.pending"
deploy_checked "$tmp/fresh/backend" example/project "$third" auto "" https://api.fixture.test/api/health
next="$third"
# The in-place native bootstrap itself must not be changed by this transport.
printf '\n// changed native gate\n' >> "$tmp/source/src/Maintenance/TechnicalMaintenance.php"
git -C "$tmp/source" commit -qam 'unsafe gate modification'
gate_change="$(git -C "$tmp/source" rev-parse HEAD)"
if deploy_checked "$tmp/fresh/backend" example/project "$gate_change" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
test ! -e "$tmp/fresh/.symsvel/maintenance.json"
git -C "$tmp/source" revert --no-edit "$gate_change"
next="$(git -C "$tmp/source" rev-parse HEAD)"
deploy_checked "$tmp/fresh/backend" example/project "$next" auto "" https://api.fixture.test/api/health
# An immutable migration cannot be rewritten in production.
printf '<?php // changed\n' > "$tmp/source/migrations/Version20261201000001.php"
git -C "$tmp/source" commit -qam 'unsafe migration modification'
unsafe="$(git -C "$tmp/source" rev-parse HEAD)"
if deploy_checked "$tmp/fresh/backend" example/project "$unsafe" true "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
cmp "$tmp/expected-env" "$tmp/fresh/backend/.env.local"
assert_storage_unchanged
printf '%s\n' "Backend incremental deployment fixture passed; persistent document storage unchanged"
