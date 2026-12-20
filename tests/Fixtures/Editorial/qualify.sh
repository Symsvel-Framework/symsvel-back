#!/usr/bin/env bash
# Real native dependency graph, container, migrations, route recipes and HTTP.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
[[ $# == 2 ]]
sources="$(cd "$1" && pwd -P)"
variant="$2"
active=0
if [[ "$variant" == all-active ]]; then active=1; variant=all; fi
[[ "$variant" == bo-only || "$variant" == all ]]
workspace="$(mktemp -d)"
target="$workspace/backend"
server_pid=''
media_pid=''
cleanup() {
    if [[ -n "$media_pid" ]]; then kill "$media_pid" 2>/dev/null || true; wait "$media_pid" 2>/dev/null || true; fi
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
# The CLI ordinarily stages the translation manifest from the installed
# module graph and interface destinations. Use the same native collector.
# The transient empty directories select scopes only; no static host build
# is claimed by this backend qualification.
scopes=(bo)
if [[ "$variant" == all ]]; then scopes+=(app front); fi
for scope in "${scopes[@]}"; do mkdir "$workspace/$scope"; done
php -r 'require "vendor/autoload.php"; $backend=getcwd(); $modules=(new \SymSvel\Tooling\Module\ComposerModuleSynchronizer())->prepare($backend); $catalog=new \SymSvel\Tooling\I18n\TranslationSourceCatalog(); $inventory=$catalog->collect($backend,$modules); $count=$catalog->assertNativeBilingual($inventory); $catalog->publish($backend,$inventory); echo "Qualified native translation keys: ".$count.PHP_EOL;'
for scope in "${scopes[@]}"; do rmdir "$workspace/$scope"; done
# Activate the exact three proposed writer bindings only in the disposable
# candidate copy, after source reference and manifest normalization checks.
if [[ "$active" == 1 ]]; then
    php "$root/tests/Fixtures/Editorial/activate-image-writers.php" "$target" "$sources/module-contents"
    test "$(git -C "$sources/module-contents" diff --name-only | sort)" = "$(printf '%s\n' back/src/ContentsBundle.php composer.json)"
    php -l "$sources/module-contents/back/src/ContentsBundle.php"
fi
# Exercise the real two-phase local HTTP wizard. The worker must remain
# unresolved throughout setup, migration, settings and translation bootstrap.
unset APP_ENV APP_DEBUG APP_SECRET DATABASE_URL
export SYMSVEL_IMAGE_MAX_PIXELS=invalid
php -r 'require "vendor/autoload.php"; (new \SymSvel\Tooling\Installation\SetupState())->initialize(dirname(getcwd())); (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->initializeLocks(dirname(getcwd()));'
php -S 127.0.0.1:18766 -t public public/index.php > "$workspace/setup-http.log" 2>&1 &
server_pid=$!
if ! python3 "$root/tests/Fixtures/Editorial/setup.py" "$workspace" "$variant"; then
    tail -n 80 "$workspace/setup-http.log" >&2
    if [[ -f "$workspace/.symsvel/setup-error.log" ]]; then tail -n 60 "$workspace/.symsvel/setup-error.log" >&2; fi
    exit 1
fi
kill "$server_pid"
wait "$server_pid" 2>/dev/null || true
server_pid=''
# Use the actual persisted Setup secret, origins, storage and database.
# Change only the runtime environment for the prod-kernel qualification.
export APP_ENV=prod APP_DEBUG=0
export DATABASE_URL="sqlite:///$target/var/qualification.sqlite"
php bin/console lint:container --env=prod --no-interaction
php bin/console cache:clear --env=prod --no-interaction
php bin/console symsvel:documents:projections:verify --locale=en --no-interaction | grep -F "Projection metadata consistency verified. No physical operation performed."
php bin/console symsvel:documents:projections:verify --locale=fr --no-interaction | grep -F "Cohérence des métadonnées des projections vérifiée. Aucune opération physique effectuée."
if [[ "$active" == 1 ]]; then
    # Separate loopback origin, no PHP fallback or shared cache.
    cat > "$workspace/nginx.conf" <<EOF
daemon off;
master_process off;
pid $workspace/nginx.pid;
error_log stderr;
events {}
http {
    access_log off;
    include $QA_NGINX_ROOT/etc/nginx/mime.types;
    client_body_temp_path $workspace/body;
    proxy_temp_path $workspace/proxy;
    fastcgi_temp_path $workspace/fastcgi;
    uwsgi_temp_path $workspace/uwsgi;
    scgi_temp_path $workspace/scgi;
    server {
        listen 127.0.0.1:18767;
        location = /ready { return 204; }
        location /media/ {
            alias $workspace/storage/public/;
            disable_symlinks on;
        }
        location / { return 404; }
    }
}
EOF
    "$QA_NGINX_ROOT/usr/sbin/nginx" -p "$workspace/" -c "$workspace/nginx.conf" -e stderr &
    media_pid=$!
    curl -fsS --retry 5 --retry-connrefused --max-time 3 http://127.0.0.1:18767/ready
    kill -0 "$media_pid"
    # CI-only budgets matching the module's actual synthetic worker test.
    # Setup and first verification above ran with the worker unavailable.
    export SYMSVEL_QA_ENABLE_IMAGES=1
    export SYMSVEL_IMAGE_MAX_PIXELS=4000000 SYMSVEL_IMAGE_MAX_WORKING_BYTES=134217728
    export SYMSVEL_IMAGE_MAX_OUTPUT_BYTES=1048576 SYMSVEL_IMAGE_ADDRESS_SPACE_BYTES=805306368
    export SYMSVEL_IMAGE_CPU_SECONDS=15 SYMSVEL_IMAGE_WALL_SECONDS=25
    export SYMSVEL_IMAGE_FILE_BYTES=16777216 SYMSVEL_IMAGE_TIMEOUT_SECONDS=30
fi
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
if [[ "$active" == 1 ]]; then
    # The HTTP fixture committed hidden visibility but deliberately interrupted
    # physical withdrawal. The normal verification MUST refuse this state.
    if php bin/console symsvel:documents:projections:verify --locale=en --no-interaction; then
        echo 'Incomplete projection was accepted by maintenance.' >&2; exit 1
    fi
    # Prove the installed request gate honors the native exclusive lock.
    # This read-only probe runs with no concurrent writers in this fixture.
    php -r 'require "vendor/autoload.php"; (new \SymSvel\Tooling\Installation\TechnicalMaintenanceState())->withQuiescedRequests(dirname(getcwd()),true,static function ():void { $curl=curl_init("http://127.0.0.1:18766/api/health"); curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5]); curl_exec($curl); if (curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==503) throw new RuntimeException("HTTP gate accepted request under exclusive maintenance lock"); });'
    kill "$server_pid"
    wait "$server_pid" 2>/dev/null || true
    server_pid=''
    # Only the actual verified fixture volume and exact committed intent may
    # be selected. No destructive command runs before the server stops.
    readarray -t evidence < <(php -r '$e=json_decode(file_get_contents($argv[1]),true,32,JSON_THROW_ON_ERROR); if (!preg_match("/\\A[a-f0-9]{32}\\z/D",$e["id"]) || !preg_match("~\\Aimage-projections/[a-f0-9]{32}\\.[a-z]+\\z~D",$e["key"]) || !str_starts_with($e["key"],"image-projections/".$e["id"].".")) throw new RuntimeException("Invalid fixture evidence"); echo $e["id"].PHP_EOL.$e["key"].PHP_EOL;' "$workspace/.symsvel/qa-image-recovery.json")
    [[ "${#evidence[@]}" == 2 ]]
    id="${evidence[0]}"
    test "$(realpath "$workspace/storage/public/image-projections")" = "$workspace/storage/public/image-projections"
    [[ ! -e "$workspace/storage/public/${evidence[1]}" && ! -L "$workspace/storage/public/${evidence[1]}" ]]
    php bin/console symsvel:documents:recovery:status content-projection "$id" --locale=fr --no-interaction
    recovery=(symsvel:documents:recover acknowledge-missing-content-projection "$id" --writers-stopped --volume-confirmed --http-gate-confirmed --no-interaction)
    if php bin/console "${recovery[@]}" --locale=en; then
        echo 'Missing projection was acknowledged without explicit absence confirmation.' >&2; exit 1
    fi
    php bin/console "${recovery[@]}" --absence-confirmed --locale=fr
    # The other unwithdrawn ready attempts still block maintenance.
    if php bin/console symsvel:documents:projections:verify --locale=en --no-interaction; then
        echo 'Remaining withdrawal obligations were silently ignored.' >&2; exit 1
    fi
    # An explicit fresh-CAS editorial request can complete the remaining
    # ready withdrawals after the interrupted intent has been acknowledged.
    php -S 127.0.0.1:18766 -t public public/index.php >> "$workspace/http.log" 2>&1 &
    server_pid=$!
    for attempt in $(seq 1 30); do
        if curl --silent --fail --output /dev/null http://127.0.0.1:18766/api/health; then break; fi
        sleep 1
    done
    if ! php "$root/tests/Fixtures/Editorial/check.php" "$target" "$variant" recovery; then
        tail -n 120 "$workspace/http.log" >&2
        exit 1
    fi
fi
php bin/console symsvel:documents:projections:verify --locale=en --no-interaction
echo "Qualified real native editorial assembly: $variant"
