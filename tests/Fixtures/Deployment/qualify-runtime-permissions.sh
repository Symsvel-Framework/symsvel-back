#!/usr/bin/env bash
# Disposable Linux production / macOS development fixture: real Composer
# hooks, Symfony cache:clear and Twig under two non-root OS identities.
set -euo pipefail

[[ "$(id -u)" != 0 && "$GITHUB_ACTIONS" == true ]]
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
php="$(command -v php)"
case "$(uname -s):$#:${1:-}" in
    Linux:0:|Linux:1:--interactive-production)
        writer=www-data
        environment=prod
        command -v setfacl >/dev/null
        command -v getfacl >/dev/null
        ;;
    Darwin:1:--local-macos)
        writer=_www
        environment=dev
        test -f "$root/.symcli-ci/src/RuntimePermissions.php"
        test -f "$root/.symcli-ci/vendor/autoload.php"
        ;;
    *) echo 'Unsupported runtime qualification profile.' >&2; exit 1 ;;
esac
[[ "$(id -u "$writer")" != 0 && "$(id -u "$writer")" != "$(id -u)" ]]
sudo -n -u "$writer" -- true
workspace="$(mktemp -d /tmp/symsvel-runtime-XXXXXXXX)"
workspace="$(cd "$workspace" && pwd -P)"
target="$workspace/backend"
cleanup() {
    # Only the mktemp fixture contains mixed-owner runtime files.
    sudo -n rm -rf -- "$workspace"
}
trap cleanup EXIT
chmod 0755 "$workspace"
mkdir "$target"
git -C "$root" archive HEAD | tar -x -C "$target"
# Use precisely the dependencies already installed by the calling CI job.
# Dereference the CI path repository so the second account needs no access to
# the runner's checkout or home. No credentials or application data are copied.
cp "$root/composer.json" "$root/composer.lock" "$target/"
# Composer initializes configured path repositories even for run-script.
# Preserve the exact dev checkout only if the manifest uses that repository.
# Stable qualification uses the installed tagged package from composer.lock.
if "$php" -r '$manifest = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); foreach ($manifest["repositories"] ?? [] as $repository) { if (is_array($repository) && ($repository["type"] ?? null) === "path" && ($repository["url"] ?? null) === "./.symtooling-ci") { exit(0); } } exit(1);' "$root/composer.json"; then
    test -f "$root/.symtooling-ci/composer.json"
    mkdir "$target/.symtooling-ci"
    git -C "$root/.symtooling-ci" archive HEAD | tar -x -C "$target/.symtooling-ci"
    cmp "$root/.symtooling-ci/composer.json" "$target/.symtooling-ci/composer.json"
fi
rsync -aL "$root/vendor/" "$target/vendor/"
cd "$target"
export APP_ENV="$environment" APP_DEBUG=0 APP_SECRET=symsvel-runtime-fixture-only
export DATABASE_URL="sqlite:///$target/var/bootstrap.sqlite"
unset SYMSVEL_PRODUCTION_HTTP_USER
test ! -e var/cache
test ! -e var/log
"$php" -r 'require "vendor/autoload.php"; if (!class_exists(\SymSvel\Tooling\Installation\ProductionRuntimePermissions::class)) exit(1);'

# Production delegates the initial grant to Tooling; local installation
# prepares ACL anchors through the actual CLI class BEFORE Composer hooks.
# No production account override is used on macOS.
if [[ "$environment" == dev ]]; then
    "$php" -r 'require $argv[1]."/src/RuntimePermissions.php"; echo \SymSvelCli\RuntimePermissions::prepare($argv[2], $argv[3]), PHP_EOL;' \
        "$root/.symcli-ci" "$target" "$writer"
fi

root_identity() {
    if [[ "$environment" == prod ]]; then
        stat -c '%d:%i:%u:%g' var/cache var/log
    else
        stat -f '%d:%i:%u:%g' var/cache var/log
    fi
}
root_acl() {
    if [[ "$environment" == prod ]]; then
        getfacl -cp var/cache var/log
    else
        # Exclude ordinary ls metadata (size and timestamps change naturally).
        for path in var/cache var/log; do
            printf '%s\n' "$path"
            /bin/ls -led "$path" | sed -n '/^[[:space:]]*[0-9][0-9]*: /p'
        done
    fi
}
if [[ "$environment" == dev ]]; then
    # Capture the ACLs BEFORE Composer so destruction on the first hook fails.
    identity_before="$(root_identity)"
    acl_before="$(root_acl)"
    composer run-script post-install-cmd --no-interaction
    test "$(root_identity)" = "$identity_before"
    test "$(root_acl)" = "$acl_before"
else
    if [[ "${1:-}" == --interactive-production ]]; then
        # The real Composer Event IO is exercised on a PTY. Cancellation must
        # leave the fresh anchors untouched; --no-interaction must not ask even
        # on a TTY. Reset only the disposable fixture's unshared roots before the
        # successful split-account installation.
        python3 "$root/tests/Fixtures/Deployment/qualify-composer-http-account.py" cancel "$writer"
        test ! -e var/cache
        test ! -e var/log
        python3 "$root/tests/Fixtures/Deployment/qualify-composer-http-account.py" unattended "$writer"
        test -d var/cache
        test -d var/log
        ! getfacl -cp var/cache var/log | grep -q "^default:user:$writer:"
        rm -rf -- var/cache var/log
        python3 "$root/tests/Fixtures/Deployment/qualify-composer-http-account.py" manual "$writer"
    else
        SYMSVEL_PRODUCTION_HTTP_USER="$writer" composer run-script post-install-cmd --no-interaction
    fi
    identity_before="$(root_identity)"
    acl_before="$(root_acl)"
fi
test -d "var/cache/$environment"
test -d var/log
printf '%s\n' "$acl_before"
if [[ "$environment" == prod ]]; then
    grep -q "^default:user:$writer:rwx$" <<<"$acl_before"
else
    grep -q 'directory_inherit' <<<"$acl_before"
    grep -q 'file_inherit' <<<"$acl_before"
    grep -q "user:$writer " <<<"$acl_before"
fi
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
$environment = $argv[3];
require $backend.'/vendor/autoload.php';
$permissions = new \SymSvel\Tooling\Installation\ProductionRuntimePermissions();
$permissions->qualify($backend);
$loader = new \Twig\Loader\ArrayLoader([$label => 'Runtime '.$label.' {{ value }}']);
$twig = new \Twig\Environment($loader, [
    'cache' => $backend.'/var/cache/'.$environment.'/twig',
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
    "$php" "$workspace/render.php" "$target" "$1" "$environment"
}
render_http() {
    sudo -n -u "$writer" -- "$php" "$workspace/render.php" "$target" "$1" "$environment"
}
assert_anchors() {
    test "$(root_identity)" = "$identity_before"
    test "$(root_acl)" = "$acl_before"
    test "$(cat var/retained.sqlite)" = 'private fixture'
    sudo -n -u "$writer" -- test ! -w "$target/var/retained.sqlite"
}
render_cli cli-install
render_http http-install
assert_anchors

# Repeat real Composer update hooks, then exercise the shared cache-only
# invalidation and warmup under the second OS identity.
mkdir ../.symsvel
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
composer run-script post-update-cmd --no-interaction
render_http http-update
render_cli cli-update
assert_anchors

sudo -n -u "$writer" -- "$php" scripts/symsvel-module-precache.php --cache-only
"$php" -r 'exit((new \FilesystemIterator("var/cache", \FilesystemIterator::SKIP_DOTS))->valid() ? 1 : 0);'
sudo -n -u "$writer" -- env APP_ENV="$environment" APP_DEBUG=0 APP_SECRET="$APP_SECRET" DATABASE_URL="$DATABASE_URL" \
    "$php" bin/console cache:clear --env="$environment" --no-interaction
render_cli cli-after-http-warmup
render_http http-after-http-warmup
assert_anchors

# And back to the deployment identity. Never repair the ACLs between cycles.
"$php" scripts/symsvel-module-precache.php --cache-only
"$php" bin/console cache:clear --env="$environment" --no-interaction
render_http http-after-cli-warmup
assert_anchors
test "$(cat var/log/qualification.log)" = "$(printf '%s\n' cli-install http-install http-update cli-update cli-after-http-warmup http-after-http-warmup http-after-cli-warmup)"
echo 'Runtime roots, native cache cycles, cross-account Twig and log writes verified.'
