"""Exercise the actual local Setup HTTP flow against the isolated candidate backend."""

import http.cookiejar
import json
import re
import sqlite3
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

workspace = Path(sys.argv[1]).resolve()
variant = sys.argv[2]
if not (workspace / ".editorial-fixture").is_file() or variant not in ("bo-only", "all"):
    raise RuntimeError("Isolated editorial fixture required")

origin = "http://127.0.0.1:18766"
opener = urllib.request.build_opener(
    urllib.request.ProxyHandler({}),
    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
)


def request(path, fields=None, expected=200, timeout=300):
    url = origin + path
    data = None if fields is None else urllib.parse.urlencode(fields).encode()
    req = urllib.request.Request(url, data=data, headers={"Accept-Language": "en"})
    try:
        with opener.open(req, timeout=timeout) as response:
            status = response.status
            final_url = response.geturl()
            page = response.read().decode("utf-8")
    except urllib.error.HTTPError as error:
        status = error.code
        final_url = error.geturl()
        page = ""
    if status != expected:
        raise RuntimeError(f"{path}: HTTP {status}, expected {expected}")
    return final_url, page


def state(expected):
    data = json.loads((workspace / ".symsvel/setup.json").read_text())
    if data != {"schema": 1, "status": expected}:
        raise RuntimeError(f"Unexpected Setup state: expected {expected}")


def csrf(page):
    match = re.search(r'name="_token" value="([a-f0-9]{64})"', page)
    if not match:
        raise RuntimeError("Setup CSRF field missing")
    return match.group(1)


state("pending")
for attempt in range(30):
    try:
        _, page = request("/setup", timeout=3)
        break
    except (OSError, urllib.error.URLError):
        time.sleep(1)
else:
    raise RuntimeError("Local Setup did not become available")
request("/api/health", expected=503)
request("/setup", {"_token": "invalid"}, expected=403)
state("pending")
admin_url, admin_page = request("/setup", {
    "_token": csrf(page),
    "project_name": "SymSvel Editorial QA",
    "local_domain": "qualification.localhost",
    "db_driver": "sqlite",
    "db_sqlite_path": "var/qualification.sqlite",
    "origin_back": origin,
    "origin_bo": "https://bo.qualification.test",
    "origin_app": "https://app.qualification.test" if variant == "all" else "",
    "origin_front": "https://front.qualification.test" if variant == "all" else "",
    "storage_public_url": "",
})
if admin_url != origin + "/setup/admin":
    raise RuntimeError("Database phase did not advance to administrator")
state("database_ready")
# The native sync must import actual installed module source dictionaries.
inventory = json.loads((workspace / "backend/.symsvel/translation-sources.json").read_text())
expected_texts = {
    (row["scope"], row["module"] + "." + row["key"], row["language"], row["value"])
    for row in inventory["entries"] if row["value"].strip()
}
expected_scopes = {"bo", "app", "front"} if variant == "all" else {"bo"}
if not expected_texts or {row[0] for row in expected_texts} != expected_scopes:
    raise RuntimeError("Missing or unexpected native translation scopes")
with sqlite3.connect(workspace / "backend/var/qualification.sqlite") as db:
    stored_texts = set(db.execute(
        "SELECT scope, translation_key, language, text_value FROM symsvel_translations"
    ))
if not expected_texts <= stored_texts:
    raise RuntimeError("Actual Setup translation synchronization is incomplete")
request("/api/health", expected=503)
password = "Qualification-Only-2026!"
request("/setup/admin", {
    "_token": csrf(admin_page),
    "setup_action": "provision",
    "admin_email": "dev@qualification.test",
    "admin_password": password,
    "admin_password_confirmation": password,
})
state("completed")
for path in ("backend/.env.local", "backend/var/qualification.sqlite"):
    if not (workspace / path).is_file():
        raise RuntimeError(f"Missing Setup artifact: {path}")
for space in ("public", "private", "system"):
    if not (workspace / "storage" / space).is_dir():
        raise RuntimeError(f"Missing native storage space: {space}")
request("/setup", expected=404)
request("/setup/admin", expected=404)
_, health = request("/api/health")
json.loads(health)
print(f"Real local HTTP Setup completed: {variant}")
