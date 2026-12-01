#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
script="$root/.github/scripts/deploy-backend.sh"
bash -n "$script"
test -f "$root/.github/workflows/deploy.yml.stub"
test ! -f "$root/.github/workflows/deploy.yml"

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
    if bash "$script" "$@"; then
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
bash "$script" "$tmp/fresh/backend" example/project "$revision"
test "$(git -C "$tmp/fresh/backend" rev-parse HEAD)" = "$revision"
test -f "$tmp/fresh/backend/vendor/autoload_runtime.php"
test -f "$tmp/fresh/backend/src/Setup/StandaloneSetup.php"
reject "$tmp/fresh/backend" example/project "$revision"
printf '%s\n' "Backend deployment fixture passed"
