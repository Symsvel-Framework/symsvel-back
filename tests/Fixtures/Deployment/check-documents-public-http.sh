#!/usr/bin/env bash
set -euo pipefail

example="$(dirname "$0")/../../../docs/examples/nginx-documents.conf.example"
root="$(mktemp -d)"
pid=''
cleanup() {
    if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
    rm -rf -- "$root"
}
trap cleanup EXIT
mkdir -p "$root/storage/public/pages" "$root/storage/private" "$root/storage/system" "$root/backend/public"
printf 'public fixture bytes' > "$root/storage/public/pages/hero.webp"
printf 'private fixture bytes' > "$root/storage/private/secret.txt"
printf 'internal fixture bytes' > "$root/storage/system/secret.txt"
printf 'unexpected script' > "$root/storage/public/pages/script.php"
printf 'unexpected HTML' > "$root/storage/public/pages/script.html"
printf 'hidden bytes' > "$root/storage/public/pages/.hidden.txt"
ln -s "$root/storage/private/secret.txt" "$root/storage/public/pages/link.txt"
ln -s "$root/storage/private" "$root/storage/public/private"
sed "s|/srv/symsvel/project/storage/public/|$root/storage/public/|g" "$example" > "$root/media.conf"
port=19876
cat > "$root/nginx.conf" <<CONFIG
pid $root/nginx.pid;
error_log $root/error.log;
worker_processes 1;
events { worker_connections 64; }
http {
    access_log off;
    client_body_temp_path $root/body;
    proxy_temp_path $root/proxy;
    fastcgi_temp_path $root/fastcgi;
    uwsgi_temp_path $root/uwsgi;
    scgi_temp_path $root/scgi;
    server {
        listen 127.0.0.1:$port;
        root $root/backend/public;
        include $root/media.conf;
        location ~ \.php\$ { return 418; }
        location / { return 404; }
    }
}
CONFIG
nginx -t -p "$root/" -c "$root/nginx.conf"
nginx -p "$root/" -c "$root/nginx.conf" -g 'daemon off;' > "$root/nginx.log" 2>&1 &
pid=$!
base="http://127.0.0.1:$port"
for _ in $(seq 1 50); do
    if curl --silent --fail "$base/media/pages/hero.webp" -o /dev/null; then break; fi
    kill -0 "$pid"
    sleep 0.1
done
curl --silent --show-error --fail -D "$root/headers" "$base/media/pages/hero.webp" -o "$root/body.out"
cmp "$root/body.out" "$root/storage/public/pages/hero.webp"
tr -d '\r' < "$root/headers" | grep -Eiq '^Content-Type: image/webp$'
grep -Fiq 'X-Content-Type-Options: nosniff' "$root/headers"
test "$(curl --silent --head -o /dev/null -w '%{http_code}' "$base/media/pages/hero.webp")" = 200
for path in /media /media/ /media/pages/ /media/pages/missing.pdf /media/pages/link.txt /media/private/secret.txt /media/system/secret.txt /storage/private/secret.txt /storage/system/secret.txt /media/../private/secret.txt /media/%2e%2e/private/secret.txt /media/pages/.hidden.txt /media/pages/script.php /media/pages/script.html; do
    status="$(curl --silent --show-error --path-as-is -o "$root/refused.out" -w '%{http_code}' "$base$path")"
    case "$status" in 403|404) ;; *) echo "Unexpected status $status: $path" >&2; exit 1 ;; esac
    if grep -Fq 'fixture bytes' "$root/refused.out"; then echo 'Storage bytes escaped' >&2; exit 1; fi
done
for method in POST PUT DELETE; do
    status="$(curl --silent --show-error -X "$method" -o /dev/null -w '%{http_code}' "$base/media/pages/hero.webp")"
    case "$status" in 403|405) ;; *) echo "Unexpected $method status: $status" >&2; exit 1 ;; esac
done
printf '%s\n' 'Public media HTTP contract verified.'
