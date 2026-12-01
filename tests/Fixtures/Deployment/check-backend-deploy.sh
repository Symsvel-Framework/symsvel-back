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

tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
export GIT_CONFIG_GLOBAL="$tmp/gitconfig" GIT_CONFIG_NOSYSTEM=1
git config --global user.name Fixture
git config --global user.email fixture@example.test
git init -q -b main "$tmp/source"
mkdir -p "$tmp/source/public" "$tmp/source/src/Setup" "$tmp/bin"
printf '{}\n' > "$tmp/source/composer.json"
printf '{}\n' > "$tmp/source/composer.lock"
touch "$tmp/source/public/index.php" "$tmp/source/src/Setup/StandaloneSetup.php"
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

reject() {
    if bash "$script" "$@" false "" https://api.example.com/api/health; then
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
bash "$script" "$tmp/fresh/backend" example/project "$revision" false "" https://api.example.com/api/health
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
printf '<?php\n' > "$tmp/source/bin/console"
printf '<?php\n' > "$tmp/source/migrations/Version20261201000001.php"
printf '{"packages":[],"packages-dev":[]}\n' > "$tmp/source/composer.lock"
git -C "$tmp/source" add .
git -C "$tmp/source" commit -qm assembled
next="$(git -C "$tmp/source" rev-parse HEAD)"
mkdir -p "$tmp/fresh/.symsvel"
printf '{"schema":1,"status":"completed"}' > "$tmp/fresh/.symsvel/setup.json"
printf 'keep private env' > "$tmp/fresh/backend/.env.local"
rm "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
rm "$tmp/fresh/backend/composer-called"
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
printf '%s\n' "$*" >> "$CALLS"
PHP
cat > "$tmp/bin/composer" <<'COMPOSER'
#!/usr/bin/env bash
set -eu
[[ "$*" == "install --prefer-dist --no-interaction --no-progress --no-scripts" ]]
printf '%s\n' "$*" >> "$CALLS"
COMPOSER
cat > "$tmp/bin/curl" <<'CURL'
#!/usr/bin/env bash
printf '%s\n' 'healthcheck' >> "$CALLS"
printf '%s' "${HEALTH_STATUS:-200}"
CURL
chmod +x "$tmp/bin/composer" "$tmp/bin/php" "$tmp/bin/curl"
export REAL_PHP="$real_php" CALLS="$tmp/update-calls"
reject "$tmp/fresh/backend" example/project "$next"
test ! -e "$CALLS"
bash "$script" "$tmp/fresh/backend" example/project "$next" true "" https://api.fixture.test/api/health
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
test "$(cat "$tmp/fresh/backend/.env.local")" = 'keep private env'
test "$(cat "$tmp/fresh/.symsvel/setup.json")" = '{"schema":1,"status":"completed"}'
test ! -e "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
grep -Fx 'install --prefer-dist --no-interaction --no-progress --no-scripts' "$CALLS"
grep -Fx 'bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed' "$CALLS"
grep -Fx 'healthcheck' "$CALLS"
# The automatic path requires an external maintenance hook and a completed
# Setup. Hook entry must precede all changes; a failed health check retains the
# exact pending revision and does not reopen the service.
cat > "$tmp/maintenance" <<'HOOK'
#!/usr/bin/env bash
set -eu
printf '%s\n' "maintenance:$1" >> "$CALLS"
if [[ "$1" == enter ]]; then
    touch "$CALLS.maintenance"
    rm -f "$CALLS.probe"
elif [[ "$1" == probe ]]; then
    test -f "$CALLS.maintenance"
    touch "$CALLS.probe"
elif [[ "$1" == leave ]]; then
    test -f "$CALLS.probe"
    rm "$CALLS.maintenance" "$CALLS.probe"
else
    exit 1
fi
HOOK
chmod +x "$tmp/maintenance"
if bash "$script" "$tmp/moved/backend" example/project "$next" auto "" https://api.fixture.test/api/health "$tmp/maintenance"; then
    exit 1
fi
printf 'second release\n' > "$tmp/source/release.txt"
git -C "$tmp/source" add release.txt
git -C "$tmp/source" commit -qm 'second release'
second="$(git -C "$tmp/source" rev-parse HEAD)"
if bash "$script" "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
: > "$CALLS"
if HEALTH_STATUS=503 bash "$script" "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health "$tmp/maintenance"; then
    exit 1
fi
test "$(head -n 1 "$CALLS")" = maintenance:enter
test "$(tail -n 2 "$CALLS" | head -n 1)" = maintenance:probe
test "$(tail -n 1 "$CALLS")" = healthcheck
test -f "$CALLS.maintenance"
test -f "$CALLS.probe"
test "$(cat "$tmp/fresh/backend/.git/symsvel-deploy.pending")" = "$second"
printf 'third release\n' > "$tmp/source/release.txt"
git -C "$tmp/source" commit -qam 'third release'
third="$(git -C "$tmp/source" rev-parse HEAD)"
if bash "$script" "$tmp/fresh/backend" example/project "$third" auto "" https://api.fixture.test/api/health "$tmp/maintenance"; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$second"
bash "$script" "$tmp/fresh/backend" example/project "$second" auto "" https://api.fixture.test/api/health "$tmp/maintenance"
test "$(tail -n 1 "$CALLS")" = maintenance:leave
test ! -e "$CALLS.maintenance"
test ! -e "$CALLS.probe"
test ! -e "$tmp/fresh/backend/.git/symsvel-deploy.pending"
bash "$script" "$tmp/fresh/backend" example/project "$third" auto "" https://api.fixture.test/api/health "$tmp/maintenance"
next="$third"
# An immutable migration cannot be rewritten in production.
printf '<?php // changed\n' > "$tmp/source/migrations/Version20261201000001.php"
git -C "$tmp/source" commit -qam 'unsafe migration modification'
unsafe="$(git -C "$tmp/source" rev-parse HEAD)"
if bash "$script" "$tmp/fresh/backend" example/project "$unsafe" true "" https://api.fixture.test/api/health; then
    exit 1
fi
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$next"
printf '%s\n' "Backend incremental deployment fixture passed"
