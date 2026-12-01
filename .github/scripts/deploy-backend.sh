#!/usr/bin/env bash
# Initial installation only. Production setup and subsequent updates are separate.
set -euo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }

[[ $# == 3 ]] || fail "Usage: deploy-backend.sh TARGET OWNER/REPO SHA"
target=$1
repository=$2
revision=$3
[[ "$target" =~ ^/[A-Za-z0-9._/-]+$ && "$target" != /var/www/example/backend ]] || fail "Invalid deployment target"
[[ "$repository" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || fail "Invalid repository"
[[ "$revision" =~ ^[a-f0-9]{40}$ ]] || fail "Invalid commit"
[[ $(id -u) != 0 ]] || fail "Use a dedicated non-root deployment account"
[[ -d "$target" && ! -L "$target" ]] || fail "Create the empty backend directory first"
cd -P -- "$target"
[[ "$(pwd -P)" == "$target" && "$target" != / ]] || fail "Deployment target must be canonical"
[[ ! -L ../.symsvel && ! -e ../.symsvel/setup.json && ! -L ../.symsvel/setup.json ]] || fail "Existing setup state: use the documented maintenance procedure"
[[ -z "$(find . -mindepth 1 -maxdepth 1 -print -quit)" ]] || fail "Backend directory is not empty; refusing to overwrite it"
command -v git >/dev/null || fail "Git is required"
command -v composer >/dev/null || fail "Composer is required"
command -v php >/dev/null || fail "PHP is required"
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || fail "PHP 8.4 or newer is required"

export GIT_TERMINAL_PROMPT=0 COMPOSER_NO_INTERACTION=1
git -c core.sshCommand='ssh -o BatchMode=yes -o StrictHostKeyChecking=yes' clone --branch main --single-branch "git@github.com:$repository.git" .
[[ "$(git rev-parse HEAD)" == "$revision" ]] || fail "main changed after dispatch; no dependencies installed"
[[ -f composer.json && -f composer.lock && -f public/index.php && -f src/Setup/StandaloneSetup.php ]] || fail "Incomplete SymSvel project"
composer install --prefer-dist --no-interaction --no-progress
git diff --exit-code -- composer.json composer.lock
[[ -f vendor/autoload.php && -f vendor/autoload_runtime.php ]] || fail "Composer installation incomplete"
printf '%s\n' "Backend installed. Restrict access to /prod_settings and complete the production setup."
