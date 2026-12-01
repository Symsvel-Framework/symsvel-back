#!/usr/bin/env bash
# Deploy the exact locally assembled project; never resolve or install modules here.
set -euo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }

[[ $# == 6 || $# == 7 ]] || fail "Usage: deploy-backend.sh TARGET OWNER/REPO SHA MAINTENANCE RUNTIME_USER HEALTH_URL [MAINTENANCE_HOOK]"
target=$1
repository=$2
revision=$3
maintenance=$4
runtime_user=$5
health_url=$6
maintenance_hook=${7:-}
[[ "$target" =~ ^/[A-Za-z0-9._/-]+$ && "$target" != /var/www/example/backend ]] || fail "Invalid deployment target"
[[ "$repository" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || fail "Invalid repository"
[[ "$revision" =~ ^[a-f0-9]{40}$ ]] || fail "Invalid commit"
[[ "$maintenance" == true || "$maintenance" == false || "$maintenance" == auto ]] || fail "Invalid maintenance confirmation"
[[ -z "$runtime_user" || "$runtime_user" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]*$ ]] || fail "Invalid runtime user"
[[ "$health_url" =~ ^https://[A-Za-z0-9.-]+(:[0-9]+)?/api/health$ ]] || fail "Invalid health URL"
[[ $(id -u) != 0 ]] || fail "Use a dedicated non-root deployment account"
[[ -d "$target" && ! -L "$target" ]] || fail "Create the backend directory first"
cd -P -- "$target"
[[ "$(pwd -P)" == "$target" && "$target" != / && "$(basename "$target")" == backend ]] || fail "Deployment target must be a canonical backend directory"
[[ ! -L ../.symsvel && ! -L ../.symsvel/setup.json ]] || fail "Unsafe Setup state"
command -v git >/dev/null || fail "Git is required"
command -v composer >/dev/null || fail "Composer is required"
command -v php >/dev/null || fail "PHP is required"
php -r 'exit(PHP_VERSION_ID >= 80400 ? 0 : 1);' || fail "PHP 8.4 or newer is required"

export GIT_TERMINAL_PROMPT=0 COMPOSER_NO_INTERACTION=1
git_ssh=(git -c core.sshCommand='ssh -o BatchMode=yes -o StrictHostKeyChecking=yes')
if [[ ! -e ../.symsvel/setup.json ]]; then
    [[ "$maintenance" != auto ]] || fail "Complete manual installation and Setup before automatic delivery"
    [[ -z "$(find . -mindepth 1 -maxdepth 1 -print -quit)" ]] || fail "Backend directory is not empty; refusing initial installation"
    "${git_ssh[@]}" clone --branch main --single-branch "git@github.com:$repository.git" .
    [[ "$(git rev-parse HEAD)" == "$revision" ]] || fail "main changed after dispatch; no dependencies installed"
    [[ -f composer.json && -f composer.lock && -f public/index.php && -f src/Setup/StandaloneSetup.php ]] || fail "Incomplete SymSvel project"
    composer install --prefer-dist --no-interaction --no-progress
    git diff --exit-code -- composer.json composer.lock
    [[ -f vendor/autoload.php && -f vendor/autoload_runtime.php ]] || fail "Composer installation incomplete"
    printf '%s\n' "Backend installed. Restrict access to /prod_settings and complete the production setup."
    exit 0
fi

[[ "$maintenance" == true || "$maintenance" == auto ]] || fail "Stop production writes and confirm maintenance before updating"
if [[ "$maintenance" == auto ]]; then
    [[ -n "$maintenance_hook" ]] || fail "Configure a server maintenance hook before automatic delivery"
fi
if [[ -n "$maintenance_hook" ]]; then
    [[ "$maintenance_hook" =~ ^/[A-Za-z0-9._/-]+$ && -f "$maintenance_hook" && -x "$maintenance_hook" && ! -L "$maintenance_hook" ]] || fail "Invalid server maintenance hook"
    [[ "$(realpath -- "$maintenance_hook")" == "$maintenance_hook" && "$maintenance_hook" != "$(dirname "$target")/"* ]] || fail "Maintenance hook must be canonical and outside the project workspace"
fi
[[ "$health_url" != https://api.example.com/api/health ]] || fail "Configure HEALTH_URL for the project"
[[ -d .git && ! -L .git && ! -L .env.local && -f .env.local && ! -L .symsvel ]] || fail "Existing production checkout or environment is unsafe"
command -v flock >/dev/null || fail "flock is required for updates"
command -v curl >/dev/null || fail "curl is required for updates"
# Keep the SSH deployment lock in .git so it is not published or reset by a merge.
[[ ! -L .git/symsvel-deploy.lock ]] || fail "Unsafe deployment lock"
exec 9>.git/symsvel-deploy.lock
flock -n 9 || fail "Another backend deployment is running"
[[ "$(git symbolic-ref --short HEAD)" == main ]] || fail "Production checkout must be on main"
remote="$(git config --local --get remote.origin.url)"
[[ "$remote" == "git@github.com:$repository.git" || "$remote" == "https://github.com/$repository.git" || "$remote" == "ssh://git@github.com/$repository.git" ]] || fail "Unexpected production remote"

php_bin="$(command -v php)"
runtime=("$php_bin")
if [[ -n "$runtime_user" && "$runtime_user" != "$(id -un)" ]]; then
    [[ "$(id -u "$runtime_user")" != 0 ]] || fail "Runtime user must not be root"
    runtime=(sudo -n -u "$runtime_user" -- "$php_bin")
fi
"${runtime[@]}" -r '$p="../.symsvel/setup.json"; $s=json_decode((string)file_get_contents($p),true,512,JSON_THROW_ON_ERROR); exit(PHP_VERSION_ID>=80400 && is_readable(".env.local") && ($s["schema"]??null)===1 && ($s["status"]??null)==="completed" ? 0 : 1);' || fail "Completed Setup and readable runtime environment required"
for journal in migration-recovery.json module-removal-recovery.json; do
    [[ ! -e "../.symsvel/$journal" && ! -L "../.symsvel/$journal" ]] || fail "Resolve pending migration or removal recovery first"
done

previous="$(git rev-parse HEAD)"
pending=.git/symsvel-deploy.pending
[[ ! -L "$pending" && ( ! -e "$pending" || -f "$pending" ) ]] || fail "Unsafe pending deployment state"
if [[ -f "$pending" ]]; then
    [[ "$(cat -- "$pending")" == "$revision" ]] || fail "Resume the interrupted backend revision before delivering a newer one"
fi
"${git_ssh[@]}" fetch --no-tags origin main
if [[ -f "$pending" ]]; then
    git merge-base --is-ancestor "$revision" FETCH_HEAD || fail "Interrupted revision is no longer on main"
else
    [[ "$(git rev-parse FETCH_HEAD)" == "$revision" ]] || fail "main changed after dispatch"
fi
git merge-base --is-ancestor "$previous" "$revision" || fail "Non-fast-forward delivery refused"
# A pending SQL delivery can only resume the exact checked-out release.
if [[ -e ../.symsvel/production-migrations.json || -L ../.symsvel/production-migrations.json ]]; then
    [[ "$previous" == "$revision" && ! -L ../.symsvel/production-migrations.json ]] || fail "Resume the interrupted release before a newer deployment"
fi
# Never let a push remove or rewrite a previously versioned migration.
[[ -z "$(git diff --name-only --diff-filter=DMRT "$previous" "$revision" -- 'migrations/Version*.php')" ]] || fail "Modified or removed versioned migrations require a separate reviewed procedure"
# Reject tracked environment/private runtime files before the checkout changes.
while IFS= read -r -d '' path; do
    case "$path" in
        .env.local|.env.local.php|.env.*.local|config/secrets/prod/prod.decrypt.private.php|var/*|vendor/*|.symsvel/transactions/*) fail "Release contains private runtime files" ;;
    esac
done < <(git ls-tree -r --name-only -z "$revision")

# Module removal remains a distinct operation, including modules without migrations.
git show "$revision:composer.lock" | php -r '
$old=json_decode((string)file_get_contents("composer.lock"),true,512,JSON_THROW_ON_ERROR);
$new=json_decode((string)stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$modules=static function(array $lock): array {
    $names=[];
    foreach (array_merge($lock["packages"]??[], $lock["packages-dev"]??[]) as $p) {
        if (str_starts_with($p["name"],"symsvel-framework/module-")) {$names[]=$p["name"];}
    }
    return $names;
};
exit(array_diff($modules($old),$modules($new))===[] ? 0 : 1);
' || fail "Module removal or invalid lockfile: use the separate removal procedure"

git diff --cached --quiet || fail "Staged production changes refused"
# Native Setup deletes its bootstrap. The Composer inventory is regenerated
# with server paths. No other tracked local modifications are overwritten.
while IFS= read -r -d '' entry; do
    case "$entry" in
        ' D src/Setup/StandaloneSetup.php'|' M .symsvel/modules.json') ;;
        *) fail "Unexpected tracked production modification: $entry" ;;
    esac
done < <(git status --porcelain=v1 -z --untracked-files=no)
# Record the exact release before any local mutation. A failed operation must
# not silently advance to another revision, even if SQL has not started yet.
(umask 077; printf '%s\n' "$revision" > "$pending")
if [[ -n "$maintenance_hook" ]]; then
    "$maintenance_hook" enter "$target" "$revision" || fail "Unable to establish production maintenance"
fi
for path in src/Setup/StandaloneSetup.php .symsvel/modules.json; do
    if ! git diff --quiet -- "$path"; then
        [[ ! -L "$path" ]] || fail "Unsafe generated path"
        git restore --source=HEAD --worktree -- "$path"
    fi
done
# No force checkout/reset, and Git must not overwrite ignored local files.
git merge --ff-only --no-overwrite-ignore "$revision"
[[ "$(git rev-parse HEAD)" == "$revision" ]] || fail "Unexpected deployed commit"
[[ -f composer.lock && -f composer.json && -f .symsvel/translation-sources.json ]] || fail "Incomplete locally assembled release"

# Composer writes vendor as the deployment account. Database/cache operations
# use the configured PHP runtime account, without weakening secret permissions.
APP_ENV=prod APP_DEBUG=0 composer install --prefer-dist --no-interaction --no-progress --no-scripts
git diff --exit-code -- composer.json composer.lock
php scripts/symsvel-module-precache.php --production-metadata
"${runtime[@]}" scripts/symsvel-module-precache.php --cache-only
"${runtime[@]}" bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed
"${runtime[@]}" bin/console assets:install public --env=prod --no-interaction
"${runtime[@]}" bin/console cache:clear --env=prod --no-interaction
# Setup remains locked throughout, including after any restoration of its file.
if [[ -f src/Setup/StandaloneSetup.php ]]; then
    rm -- src/Setup/StandaloneSetup.php
fi
# Keep maintenance enabled on failure. The server hook owns the web-server policy.
# Only expose the real health endpoint after vendor, migrations and cache are ready.
if [[ -n "$maintenance_hook" ]]; then
    "$maintenance_hook" probe "$target" "$revision" || fail "Unable to enable the isolated health probe"
fi
status="$(curl --fail --silent --show-error --max-time 30 --retry 2 --output /dev/null --write-out '%{http_code}' "$health_url")"
[[ "$status" == 200 ]] || fail "Health endpoint did not return HTTP 200"
if [[ -n "$maintenance_hook" ]]; then
    "$maintenance_hook" leave "$target" "$revision" || fail "Unable to release production maintenance"
    printf '%s\n' "Backend revision $revision delivered; maintenance released."
else
    printf '%s\n' "Backend revision $revision delivered and health endpoint reachable. Check the application, then release maintenance."
fi
rm -- "$pending"
