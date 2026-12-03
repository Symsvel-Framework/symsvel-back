#!/usr/bin/env bash
# Integrated dev revisions, real native modules, disposable database and HTTP.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
[[ $# == 3 || $# == 4 ]] || exit 1
core="$(cd "$1" && pwd -P)"
tooling="$(cd "$2" && pwd -P)"
settings="$(cd "$3" && pwd -P)"
documents=''
if [[ $# == 4 ]]; then documents="$(cd "$4" && pwd -P)"; fi
extra_sources=()
if [[ -n "$documents" ]]; then extra_sources+=("$documents"); fi
workspace="$(mktemp -d)"
target="$workspace/backend"
server_pid=''
control_transferred=false
cleanup() {
    if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; fi
    if [[ "$control_transferred" == true ]]; then
        # Restore only ownership of this disposable fixture for cleanup.
        sudo -n chown "$(id -u):$(id -g)" "$workspace/.symsvel" \
            "$workspace/.symsvel/setup.json" "$workspace/.symsvel/maintenance-state.lock" \
            "$workspace/.symsvel/maintenance-requests.lock" "$target/.git"
        # A failed scenario may leave a fixture-only pending release.
        if sudo -n test -f "$target/.git/symsvel-deploy.pending"; then
            sudo -n rm -- "$target/.git/symsvel-deploy.pending"
        fi
    fi
    rm -rf -- "$workspace"
}
trap cleanup EXIT
mkdir -p "$target" "$workspace/.symsvel"
git -C "$root" archive HEAD | tar -x -C "$target"
rm -f "$target/composer.lock"
php "$root/tests/Fixtures/Composer/prepare-native-dev-resolution.php" "$target" --prepare bo-only
php "$root/tests/Fixtures/Deployment/prepare-maintenance-assembly.php" "$target" "$core" "$tooling" "$settings" "${extra_sources[@]}"
composer --working-dir="$target" update --no-install --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
composer --working-dir="$target" audit --locked
composer --working-dir="$target" install --no-scripts --no-interaction --no-progress --prefer-dist
composer --working-dir="$target" dump-autoload --no-interaction
pairs=("core:$core" "tooling:$tooling" "module-settings:$settings")
if [[ -n "$documents" ]]; then pairs+=("module-documents:$documents"); fi
for pair in "${pairs[@]}"; do
    package="${pair%%:*}"; source="${pair#*:}"
    test -L "$target/vendor/symsvel-framework/$package"
    test "$(realpath "$target/vendor/symsvel-framework/$package")" = "$source"
    expected="$(git -C "$source" rev-parse HEAD)"
    php -r '$lock = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); $packages = array_column(array_merge($lock["packages"], $lock["packages-dev"]), null, "name"); $dist = $packages["symsvel-framework/".$argv[2]]["dist"] ?? []; if (($dist["type"] ?? null) !== "path" || ($dist["reference"] ?? null) !== $argv[3]) { throw new RuntimeException("Unexpected locked qualification source ".$argv[2]); }' "$target/composer.lock" "$package" "$expected"
done
cd "$target"
php scripts/symsvel-module-precache.php
php "$root/tests/Fixtures/Deployment/activate-maintenance-assembly.php" "$target"
mkdir -p var
cat > .env.local <<'ENV'
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=symsvel-maintenance-qualification-only
DATABASE_URL="sqlite:///%kernel.project_dir%/var/qualification.sqlite"
SYMSVEL_BO_ORIGIN="https://bo.qualification.test"
SYMSVEL_APP_ORIGIN="https://app.qualification.test"
SYMSVEL_FRONT_ORIGIN="https://front.qualification.test"
SYMSVEL_CORS_ALLOW_ORIGIN='^https://(bo|app|front)\.qualification\.test$'
ENV
if [[ -n "$documents" ]]; then
    # Setup's actual provisioner owns the volume. Publish only test paths.
    php -r 'require "vendor/autoload.php"; $result=\App\Setup\DocumentStorageSetup::prepare(getcwd(), "", false); \App\Setup\DocumentStorageSetup::assertParameters($result); foreach ($result as $key=>$value) { echo $key."=".\App\Setup\DocumentStorageSetup::encode($key, $value).PHP_EOL; }' >> .env.local
    # Verify the exact values using the runtime parser before booting Symfony.
    php -r 'require "vendor/autoload.php"; $values=(new \Symfony\Component\Dotenv\Dotenv())->parse(file_get_contents(".env.local")); if (($values["STORAGE_ROOT"] ?? null) !== dirname(getcwd())."/storage" || ($values["STORAGE_PUBLIC_URL"] ?? null) !== "" || !is_dir($values["STORAGE_ROOT"])) { throw new RuntimeException("Documents fixture: dotenv storage configuration mismatch."); }'
    printf '%s\n' 'SYMSVEL_BACK_ORIGIN="http://127.0.0.1:18766"' >> .env.local
    # Install the consuming business controller only in the disposable assembly.
    [[ "$GITHUB_ACTIONS" == true ]]
    test ! -e src/Controller/DocumentsBusinessController.php
    cp "$root/tests/Fixtures/Deployment/DocumentsBusinessController.php" src/Controller/DocumentsBusinessController.php
    # Test-only public alias to resolve the actual production service.
    cat >> config/services.yaml <<'YAML'
    symsvel.fixture.document_service:
        alias: SymSvel\Module\Documents\DocumentService
        public: true
YAML
fi
export APP_ENV=prod APP_DEBUG=0
export DATABASE_URL="sqlite:///$target/var/qualification.sqlite"
printf '{"schema":1,"status":"running"}\n' > ../.symsvel/setup.json
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20000000000000' --up --no-interaction
php bin/console symsvel:module:migrations:compile --source=composer --workspace="$workspace" --execute --setup-initial --no-interaction
php bin/console symsvel:settings:sync --no-interaction
# Diagnose provider registration and synchronization before HTTP startup.
php -r '$db = new PDO("sqlite:var/qualification.sqlite"); $row = $db->query("SELECT value FROM symsvel_settings WHERE setting_key = '\''settings.maintenance'\''")->fetch(PDO::FETCH_ASSOC); if ($row === false || $row["value"] !== "0") { fwrite(STDERR, "Native maintenance default was not synchronized.\n"); exit(1); }'
printf '{"schema":1,"status":"database_ready"}\n' > ../.symsvel/setup.json
printf '%s' '{"email":"dev@qualification.test","password":"Qualification-Only-2026!","language":"en"}' | php bin/console symsvel:admins:bootstrap:stdin --no-interaction
php bin/console symsvel:admins:bootstrap:verify --no-interaction
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
php bin/console cache:clear --env=prod --no-interaction
php -S 127.0.0.1:18766 -t public public/index.php > "$workspace/http.log" 2>&1 &
server_pid=$!
for attempt in $(seq 1 30); do
    if curl --silent --output /dev/null http://127.0.0.1:18766/api/health; then break; fi
    sleep 1
done
if ! php "$root/tests/Fixtures/Deployment/check-assembled-maintenance.php" "$target"; then
    tail -n 120 "$workspace/http.log" >&2
    exit 1
fi
if [[ -n "$documents" ]]; then
    # Actual distinct Linux identities only in this isolated CI checkout.
    # Runner remains the PHP/Console/document owner; the other account owns
    # the native delivery locks and a synthetic pending-release directory.
    [[ "$GITHUB_ACTIONS" == true && "$(uname -s)" == Linux && "$(id -u)" != 0 ]]
    deploy_owner=www-data
    [[ "$(id -u)" != "$(id -u "$deploy_owner")" ]]
    [[ -d "$workspace/.symsvel" && ! -L "$workspace/.symsvel" ]]
    [[ ! -e "$target/.git" && ! -L "$target/.git" ]]
    for name in setup.json maintenance-state.lock maintenance-requests.lock; do
        [[ -f "$workspace/.symsvel/$name" && ! -L "$workspace/.symsvel/$name" ]]
    done
    mkdir "$target/.git"
    chmod 0711 "$workspace" "$target/.git"
    chmod 0755 "$workspace/.symsvel"
    chmod 0644 "$workspace/.symsvel/setup.json" "$workspace/.symsvel/maintenance-state.lock" "$workspace/.symsvel/maintenance-requests.lock"
    control_transferred=true
    sudo -n chown "$deploy_owner:$(id -gn "$deploy_owner")" \
        "$workspace/.symsvel" "$workspace/.symsvel/setup.json" \
        "$workspace/.symsvel/maintenance-state.lock" "$workspace/.symsvel/maintenance-requests.lock" "$target/.git"
    if ! php "$root/tests/Fixtures/Deployment/check-assembled-documents.php" "$target" "$deploy_owner"; then
        printf '%s\n' '::group::HTTP diagnostics after Documents qualification failure'
        tail -n 120 "$workspace/http.log" >&2
        printf '%s\n' '::endgroup::'
        printf '%s\n' '::error::Assembled Documents qualification failed. See the PHP exception immediately before the HTTP diagnostics group.'
        exit 1
    fi
    if ! php "$root/tests/Fixtures/Deployment/check-documents-business-http.php" "$target"; then
        printf '%s\n' '::group::HTTP diagnostics after business Documents qualification failure'
        tail -n 120 "$workspace/http.log" >&2
        printf '%s\n' '::endgroup::'
        printf '%s\n' '::error::Business Documents HTTP qualification failed. See the PHP exception above.'
        exit 1
    fi
fi
echo 'Actual native Back HTTP, SQLite, ACL recovery and CLI readiness qualified.'
