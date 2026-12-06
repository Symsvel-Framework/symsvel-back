#!/usr/bin/env bash
# Deploy the exact locally assembled project; never resolve or install modules here.
set -euo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }

[[ $# == 6 ]] || fail "Usage: deploy-backend.sh TARGET OWNER/REPO SHA MAINTENANCE RUNTIME_USER HEALTH_URL"
target=$1
repository=$2
revision=$3
maintenance=$4
runtime_user=$5
health_url=$6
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
    SYMSVEL_PRODUCTION_HTTP_USER="$runtime_user" composer install --prefer-dist --no-interaction --no-progress
    git diff --exit-code -- composer.json composer.lock
    [[ -f vendor/autoload.php && -f vendor/autoload_runtime.php ]] || fail "Composer installation incomplete"
    printf '%s\n' "Backend installed. Restrict access to /prod_settings and complete the production setup."
    exit 0
fi

[[ "$maintenance" == true || "$maintenance" == auto ]] || fail "Stop production writes and confirm maintenance before updating"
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
else
    runtime_user=""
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
# The installed gate must survive the entire in-place delivery. Changes to its
# own entry point or implementation require a separately qualified baseline.
[[ -f public/index.php && ! -L public/index.php && -f src/Maintenance/TechnicalMaintenance.php && ! -L src/Maintenance/TechnicalMaintenance.php ]] || fail "Install and qualify the native maintenance baseline first"
git diff --quiet "$previous" "$revision" -- public/index.php src/Maintenance/TechnicalMaintenance.php || fail "Native gate changes require a separate baseline delivery"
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
# The installed Tooling supervisor must already exist before changing vendor.
# It loads the three coordination classes directly, not the Composer autoloader.
adapter="$target/vendor/symsvel-framework/tooling/bin/symsvel-production-deliver.php"
[[ -f "$adapter" && -r "$adapter" && ! -L "$adapter" ]] || fail "Install and qualify native delivery Tooling before updating"
[[ -f ../.symsvel/maintenance-requests.lock && ! -L ../.symsvel/maintenance-requests.lock ]] || fail "Native request lock is not initialized"
# Record the exact release before any local mutation.
(umask 077; printf '%s\n' "$revision" > "$pending")

# Runs only inside the Tooling supervisor's marker and exclusive request lock.
# No user-supplied code and no external maintenance hook.
mutate_release() {
    set -euo pipefail
    local revision=$1 health_url=$2 php_bin=$3 runtime_user=$4
    local -a runtime=("$php_bin")
    if [[ "$runtime_user" != - ]]; then
        runtime=(sudo -n -u "$runtime_user" -- "$php_bin")
    fi
    # The public API must demonstrably see the technical marker before any
    # tracked files, dependencies, cache, database or assets are mutated.
    local probe
    probe="$(curl --silent --show-error --proto '=https' --max-time 30 --header 'Cache-Control: no-cache' --write-out $'\n%{http_code}' "$health_url")"
    printf '%s' "$probe" | "$php_bin" -r '
$raw=stream_get_contents(STDIN);
$split=strrpos($raw,"\n");
if ($split===false || substr($raw,$split+1)!=="503") exit(1);
try {$data=json_decode(substr($raw,0,$split),true,16,JSON_THROW_ON_ERROR);}
catch (Throwable) {exit(1);}
exit(($data["maintenance"]??null)===true && ($data["maintenance_mode"]??null)==="technical" && ($data["error"]["code"]??null)==="maintenance" ? 0 : 1);
'
    for path in src/Setup/StandaloneSetup.php .symsvel/modules.json; do
        if ! git diff --quiet -- "$path"; then
            [[ ! -L "$path" ]]
            git restore --source=HEAD --worktree -- "$path"
        fi
    done
    git merge --ff-only --no-overwrite-ignore "$revision"
    [[ "$(git rev-parse HEAD)" == "$revision" ]]
    [[ -f composer.lock && -f composer.json && -f .symsvel/translation-sources.json ]]

    APP_ENV=prod APP_DEBUG=0 composer install --prefer-dist --no-interaction --no-progress --no-scripts
    git diff --exit-code -- composer.json composer.lock
    "$php_bin" scripts/symsvel-module-precache.php --production-metadata
    "${runtime[@]}" scripts/symsvel-module-precache.php --cache-only
    "${runtime[@]}" bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed
    "${runtime[@]}" bin/console assets:install public --env=prod --no-interaction
    "${runtime[@]}" bin/console cache:clear --env=prod --no-interaction
    if [[ -f src/Setup/StandaloneSetup.php ]]; then
        rm -- src/Setup/StandaloneSetup.php
    fi
}
# The parent retains its existing deployment lock; the supervisor owns both
# native locks through mutation and fresh local Symfony/DB verification.
# Neither the mutation command nor the transport can clear the marker.
APP_ENV=prod APP_DEBUG=0 "$php_bin" "$adapter" "$target" "$revision" "$runtime_user" -- \
    bash -c "$(declare -f mutate_release)"$'\n''mutate_release "$@"' native-delivery \
    "$revision" "$health_url" "$php_bin" "${runtime_user:--}"
rm -- "$pending"
printf '%s\n' "Backend revision $revision delivered and internally verified; technical maintenance released."
