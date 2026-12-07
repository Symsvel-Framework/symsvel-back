#!/usr/bin/env bash
# Real native dependency graph, container, migrations, route recipes and HTTP.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
[[ $# == 2 ]]
sources="$(cd "$1" && pwd -P)"
variant="$2"
[[ "$variant" == bo-only || "$variant" == all ]]
workspace="$(mktemp -d)"
target="$workspace/backend"
server_pid=''
cleanup() {
    if [[ -n "$server_pid" ]]; then kill "$server_pid" 2>/dev/null || true; wait "$server_pid" 2>/dev/null || true; fi
    rm -rf -- "$workspace"
}
trap cleanup EXIT
mkdir -p "$target" "$workspace/.symsvel"
touch "$workspace/.editorial-fixture"
git -C "$root" archive HEAD | tar -x -C "$target"
rm -f "$target/composer.lock"
php "$root/tests/Fixtures/Editorial/prepare.php" "$target" "$sources" manifest
# Preserve the shared solver's source/target isolation guard. Its candidate
# manifest lives in a separate disposable definition, not the install target.
definition="$workspace/definition"
mkdir -p "$definition/config" "$definition/tests/Fixtures/Composer"
cp "$target/composer.json" "$definition/composer.json"
cp "$target/config/symsvel-native-modules.json" "$definition/config/symsvel-native-modules.json"
cp "$root/tests/Fixtures/Composer/prepare-native-dev-resolution.php" "$definition/tests/Fixtures/Composer/"
solver="$definition/tests/Fixtures/Composer/prepare-native-dev-resolution.php"
php "$solver" "$target" --prepare "$variant"
php "$root/tests/Fixtures/Deployment/prepare-maintenance-assembly.php" "$target" "$sources/core" "$sources/tooling" "$sources/module-settings"
php "$root/tests/Fixtures/Editorial/prepare.php" "$target" "$sources" repositories
composer --working-dir="$target" update --no-install --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
php "$solver" "$target" --verify "$variant"
composer --working-dir="$target" audit --locked
composer --working-dir="$target" install --no-scripts --no-interaction --no-progress --prefer-dist
for slug in core tooling module-settings module-auth module-contents module-menus module-gdpr; do
    test -L "$target/vendor/symsvel-framework/$slug"
    test "$(realpath "$target/vendor/symsvel-framework/$slug")" = "$(realpath "$sources/$slug")"
    expected="$(git -C "$sources/$slug" rev-parse HEAD)"
    php -r '$lock=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); $packages=array_column(array_merge($lock["packages"],$lock["packages-dev"]),null,"name"); if (($packages["symsvel-framework/".$argv[2]]["dist"]["reference"]??null)!==$argv[3]) throw new RuntimeException("Unexpected locked candidate ".$argv[2]);' "$target/composer.lock" "$slug" "$expected"
done
cd "$target"
php scripts/symsvel-module-precache.php
php "$root/tests/Fixtures/Deployment/activate-maintenance-assembly.php" "$target"
for slug in contents menus gdpr; do
    test -f "config/routes/$slug.yaml"
    php -r '$file="config/routes/".$argv[1].".yaml"; $ledger=json_decode(file_get_contents(".symsvel/composer-routes.json"),true,32,JSON_THROW_ON_ERROR); if (($ledger["files"][$file]??null)!==hash_file("sha256",$file)) throw new RuntimeException("Route ownership mismatch ".$file);' "$slug"
done
cp "$root/tests/Fixtures/Editorial/QualificationNavigationProvider.php" src/QualificationNavigationProvider.php
cat >> config/services.yaml <<'YAML'

    App\QualificationNavigationProvider:
        autoconfigure: false
        tags: ['symsvel.menus.definition_provider']
YAML
mkdir -p var
cat > .env.local <<'ENV'
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=symsvel-editorial-qualification-only
DATABASE_URL="sqlite:///%kernel.project_dir%/var/qualification.sqlite"
SYMSVEL_BACK_ORIGIN="http://127.0.0.1:18766"
SYMSVEL_BO_ORIGIN="https://bo.qualification.test"
SYMSVEL_APP_ORIGIN="https://app.qualification.test"
SYMSVEL_FRONT_ORIGIN="https://front.qualification.test"
SYMSVEL_CORS_ALLOW_ORIGIN='^https://(bo|app|front)\.qualification\.test$'
ENV
php -r 'require "vendor/autoload.php"; $result=\App\Setup\DocumentStorageSetup::prepare(getcwd(),"",false); \App\Setup\DocumentStorageSetup::assertParameters($result); foreach($result as $key=>$value) echo $key."=".\App\Setup\DocumentStorageSetup::encode($key,$value).PHP_EOL;' >> .env.local
export APP_ENV=prod APP_DEBUG=0 APP_SECRET=symsvel-editorial-qualification-only
export DATABASE_URL="sqlite:///$target/var/qualification.sqlite"
printf '{"schema":1,"status":"running"}\n' > ../.symsvel/setup.json
php bin/console lint:container --env=prod --no-interaction
php bin/console doctrine:migrations:execute 'DoctrineMigrations\Version20000000000000' --up --no-interaction
php bin/console symsvel:module:migrations:compile --source=composer --workspace="$workspace" --execute --setup-initial --no-interaction
php bin/console symsvel:settings:sync --no-interaction
printf '%s' '{"language":"en"}' | php bin/console symsvel:languages:bootstrap:stdin --no-interaction
printf '{"schema":1,"status":"database_ready"}\n' > ../.symsvel/setup.json
printf '%s' '{"email":"dev@qualification.test","password":"Qualification-Only-2026!","language":"en"}' | php bin/console symsvel:admins:bootstrap:stdin --no-interaction
php bin/console symsvel:admins:bootstrap:verify --no-interaction
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
php bin/console cache:clear --env=prod --no-interaction
php -S 127.0.0.1:18766 -t public public/index.php > "$workspace/http.log" 2>&1 &
server_pid=$!
for attempt in $(seq 1 30); do
    if curl --silent --fail --output /dev/null http://127.0.0.1:18766/api/health; then break; fi
    sleep 1
done
if ! php "$root/tests/Fixtures/Editorial/check.php" "$target" "$variant"; then
    tail -n 120 "$workspace/http.log" >&2
    exit 1
fi
echo "Qualified real native editorial assembly: $variant"
