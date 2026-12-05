#!/usr/bin/env bash
# Disposable Linux fixture: real Composer hooks, Symfony cache:clear and Twig
# with separate non-root deployment and PHP writer identities.
set -euo pipefail

[[ "$(uname -s)" == Linux && "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
php="$(command -v php)"
writer=www-data
[[ "$(id -u "$writer")" != 0 && "$(id -u "$writer")" != "$(id -u)" ]]
command -v setfacl >/dev/null
command -v getfacl >/dev/null
sudo -n -u "$writer" -- true
workspace="$(mktemp -d /tmp/symsvel-runtime-XXXXXXXX)"
target="$workspace/backend"
cleanup() {
    # Only the mktemp fixture contains mixed-owner runtime files.
    sudo -n rm -rf -- "$workspace"
}
trap cleanup EXIT
chmod 0755 "$workspace"
mkdir "$target"
git -C "$root" archive HEAD | tar -x -C "$target"
# Use precisely the dependencies already resolved by the dev integration job.
# Dereference the CI path repository so the second account needs no access to
# the runner's checkout or home. No credentials or application data are copied.
cp "$root/composer.json" "$root/composer.lock" "$target/"
# Composer initializes configured path repositories even for run-script.
# Preserve the relative repository URL and its exact checked-out sources,
# without copying Git metadata, checkout credentials or resolving dependencies.
test -f "$root/.symtooling-ci/composer.json"
mkdir "$target/.symtooling-ci"
git -C "$root/.symtooling-ci" archive HEAD | tar -x -C "$target/.symtooling-ci"
cmp "$root/.symtooling-ci/composer.json" "$target/.symtooling-ci/composer.json"
rsync -aL "$root/vendor/" "$target/vendor/"
cd "$target"
export APP_ENV=prod APP_DEBUG=0 APP_SECRET=symsvel-runtime-fixture-only
export DATABASE_URL="sqlite:///$target/var/bootstrap.sqlite"
unset SYMSVEL_PRODUCTION_HTTP_USER
test ! -e var/cache
test ! -e var/log
"$php" -r 'require "vendor/autoload.php"; if (!class_exists(\SymSvel\Tooling\Installation\ProductionRuntimePermissions::class)) exit(1);'

# Execute the actual installation hook with native auto-scripts, not a mock.
SYMSVEL_PRODUCTION_HTTP_USER="$writer" composer run-script post-install-cmd --no-interaction
test -d var/cache/prod
test -d var/log
identity_before="$(stat -c '%d:%i:%u:%g' var/cache var/log)"
acl_before="$(getfacl -cp var/cache var/log)"
printf '%s\n' "$acl_before"
grep -q "^default:user:$writer:rwx$" <<<"$acl_before"
printf 'private fixture' > var/retained.sqlite
chmod 0600 var/retained.sqlite
sudo -n -u "$writer" -- test ! -w "$target/var/retained.sqlite"

# The same real Twig filesystem cache as the mail renderer, with a unique
# template name/source for each operation so it cannot reuse a compiled file.
cat > "$workspace/render.php" <<'PHP'
<?php
declare(strict_types=1);
$backend = $argv[1];
$label = $argv[2];
require $backend.'/vendor/autoload.php';
$permissions = new \SymSvel\Tooling\Installation\ProductionRuntimePermissions();
$permissions->qualify($backend);
$loader = new \Twig\Loader\ArrayLoader([$label => 'Runtime '.$label.' {{ value }}']);
$twig = new \Twig\Environment($loader, [
    'cache' => $backend.'/var/cache/prod/twig',
    'auto_reload' => true,
]);
if ($twig->render($label, ['value' => 'OK']) !== 'Runtime '.$label.' OK') {
    throw new \RuntimeException('Twig rendering failed.');
}
$line = $label."\n";
if (file_put_contents($backend.'/var/log/qualification.log', $line, FILE_APPEND) !== strlen($line)) {
    throw new \RuntimeException('Runtime log write failed.');
}
PHP
chmod 0644 "$workspace/render.php"

render_cli() {
    "$php" "$workspace/render.php" "$target" "$1"
}
render_http() {
    sudo -n -u "$writer" -- "$php" "$workspace/render.php" "$target" "$1"
}
assert_anchors() {
    test "$(stat -c '%d:%i:%u:%g' var/cache var/log)" = "$identity_before"
    test "$(getfacl -cp var/cache var/log)" = "$acl_before"
    test "$(cat var/retained.sqlite)" = 'private fixture'
    sudo -n -u "$writer" -- test ! -w "$target/var/retained.sqlite"
}
render_cli cli-install
render_http http-install
assert_anchors

# Repeat real Composer update hooks, then test the native production delivery
# cache-only invalidation and warmup under the writer's OS identity.
mkdir ../.symsvel
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
composer run-script post-update-cmd --no-interaction
render_http http-update
render_cli cli-update
assert_anchors

sudo -n -u "$writer" -- "$php" scripts/symsvel-module-precache.php --cache-only
test -z "$(find var/cache -mindepth 1 -maxdepth 1 -print -quit)"
sudo -n -u "$writer" -- env APP_ENV=prod APP_DEBUG=0 APP_SECRET="$APP_SECRET" DATABASE_URL="$DATABASE_URL" \
    "$php" bin/console cache:clear --env=prod --no-interaction
render_cli cli-after-http-warmup
render_http http-after-http-warmup
assert_anchors

# And back to the deployment identity. Never repair the ACLs between cycles.
"$php" scripts/symsvel-module-precache.php --cache-only
"$php" bin/console cache:clear --env=prod --no-interaction
render_http http-after-cli-warmup
assert_anchors
test "$(cat var/log/qualification.log)" = "$(printf '%s\n' cli-install http-install http-update cli-update cli-after-http-warmup http-after-http-warmup http-after-cli-warmup)"
echo 'Runtime roots, native cache cycles, cross-account Twig and log writes verified.'
