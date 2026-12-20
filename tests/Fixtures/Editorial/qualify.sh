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
# Preserve the shared solver's source/target isolation guard. Copy the actual
# distributed native manifest without adding candidate requirements.
definition="$workspace/definition"
mkdir -p "$definition/config" "$definition/tests/Fixtures/Composer"
cp "$target/composer.json" "$definition/composer.json"
cp "$target/config/symsvel-native-modules.json" "$definition/config/symsvel-native-modules.json"
cp "$root/tests/Fixtures/Composer/prepare-native-dev-resolution.php" "$definition/tests/Fixtures/Composer/"
solver="$definition/tests/Fixtures/Composer/prepare-native-dev-resolution.php"
# Refuse any checkout drift before the solver. Path lock references alone
# prove the installed checkout, not that it is the requested candidate.
for entry in \
    tooling:955107e35c6dbc5623c7c10786c1d03b4e07c6fa \
    module-settings:982c4d41e69631435c72f54674bbed278652b6ec \
    module-languages:eaf8c321e90bf022aa2a0a98af434388b793e039 \
    module-documents:22f8de0630d9f6886ca53826826a7d28ce6a6207 \
    module-contents:ba19a3389d7aebceef5c92826493281b68ede3d8; do
    test "$(git -C "$sources/${entry%%:*}" rev-parse HEAD)" = "${entry#*:}"
done
# Freeze only the three manifests whose feature pins would change on dev
# integration. All package code and Git references remain those qualified above.
original_sources="$sources"
sources="$workspace/candidate-sources"
mkdir -p "$sources"
for slug in core tooling module-settings module-auth module-menus module-gdpr; do
    ln -s "$original_sources/$slug" "$sources/$slug"
done
for slug in module-languages module-documents module-contents; do
    cp -a "$original_sources/$slug" "$sources/$slug"
    test -z "$(git -C "$sources/$slug" status --porcelain --untracked-files=no)"
done
php "$root/tests/Fixtures/Editorial/prepare.php" "$target" "$sources" normalize
for slug in module-languages module-documents module-contents; do
    test "$(git -C "$sources/$slug" rev-parse HEAD)" = "$(git -C "$original_sources/$slug" rev-parse HEAD)"
    test "$(git -C "$sources/$slug" diff --name-only)" = composer.json
    test -z "$(git -C "$original_sources/$slug" status --porcelain --untracked-files=no)"
done
php "$solver" "$target" --prepare "$variant"
php "$root/tests/Fixtures/Deployment/prepare-maintenance-assembly.php" "$target" "$sources/core" "$sources/tooling" "$sources/module-settings"
php "$root/tests/Fixtures/Editorial/prepare.php" "$target" "$sources" repositories
composer --working-dir="$target" update --no-install --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist
php "$solver" "$target" --verify "$variant"
composer --working-dir="$target" audit --locked
composer --working-dir="$target" install --no-scripts --no-interaction --no-progress --prefer-dist
for slug in core tooling module-settings module-languages module-documents module-auth module-contents module-menus module-gdpr; do
    test -L "$target/vendor/symsvel-framework/$slug"
    test "$(realpath "$target/vendor/symsvel-framework/$slug")" = "$(realpath "$sources/$slug")"
    expected="$(git -C "$sources/$slug" rev-parse HEAD)"
    php -r '$lock=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); $packages=array_column(array_merge($lock["packages"],$lock["packages-dev"]),null,"name"); if (($packages["symsvel-framework/".$argv[2]]["dist"]["reference"]??null)!==$argv[3]) throw new RuntimeException("Unexpected locked candidate ".$argv[2]);' "$target/composer.lock" "$slug" "$expected"
done
cd "$target"
php scripts/symsvel-module-precache.php
php "$root/tests/Fixtures/Deployment/activate-maintenance-assembly.php" "$target"
for slug in contents menus gdpr documents; do
    test -f "config/routes/$slug.yaml"
    php -r '$file="config/routes/".$argv[1].".yaml"; $ledger=json_decode(file_get_contents(".symsvel/composer-routes.json"),true,32,JSON_THROW_ON_ERROR); if (($ledger["files"][$file]??null)!==hash_file("sha256",$file)) throw new RuntimeException("Route ownership mismatch ".$file);' "$slug"
done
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
if [[ "$variant" == bo-only ]]; then
    # Setup publishes empty origins for uninstalled components.
    sed -i 's|^SYMSVEL_APP_ORIGIN=.*|SYMSVEL_APP_ORIGIN=""|;s|^SYMSVEL_FRONT_ORIGIN=.*|SYMSVEL_FRONT_ORIGIN=""|' .env.local
fi
php -r 'require "vendor/autoload.php"; $result=\App\Setup\DocumentStorageSetup::prepare(getcwd(),"",false); \App\Setup\DocumentStorageSetup::assertParameters($result); foreach($result as $key=>$value) echo $key."=".\App\Setup\DocumentStorageSetup::encode($key,$value).PHP_EOL;' >> .env.local
export APP_ENV=prod APP_DEBUG=0 APP_SECRET=symsvel-editorial-qualification-only
# Deliberately unavailable worker configuration. Passive reads, Setup and
# maintenance verification must not instantiate a native image worker.
export SYMSVEL_IMAGE_MAX_PIXELS=invalid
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
php bin/console symsvel:documents:projections:verify --locale=en --no-interaction | grep -F "Projection metadata consistency verified. No physical operation performed."
php bin/console symsvel:documents:projections:verify --locale=fr --no-interaction | grep -F "Cohérence des métadonnées des projections vérifiée. Aucune opération physique effectuée."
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
php bin/console symsvel:documents:projections:verify --locale=en --no-interaction
echo "Qualified real native editorial assembly: $variant"
