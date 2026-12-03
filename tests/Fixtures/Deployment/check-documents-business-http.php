<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSessionRevoker;
use SymSvel\Module\Auth\Token\TokenSubject;
use Symfony\Component\Yaml\Yaml;

$backend = realpath($argv[1] ?? '');
if (getenv('GITHUB_ACTIONS') !== 'true' || $backend === false
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/src/Controller/DocumentsBusinessController.php')
    || !is_link($backend.'/vendor/symsvel-framework/module-documents')) {
    throw new RuntimeException('Disposable assembled Documents CI project required.');
}
require $backend.'/vendor/autoload.php';
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
$root = dirname($backend).'/storage';
$base = '/apibo/fixture-records/';
function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** Real HTTP, including multipart uploads and byte-exact binary responses. */
function http(string $path, ?string $token = null, string $method = 'GET', mixed $payload = null, array $extra = []): array
{
    $curl = curl_init('http://127.0.0.1:18766'.$path);
    $headers = ['Origin: https://bo.qualification.test', ...$extra];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    $received = [];
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        }]);
    if ($method === 'HEAD') {
        curl_setopt($curl, CURLOPT_NOBODY, true);
    }
    if ($payload !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $payload);
    }
    $body = curl_exec($curl);
    ensure(is_string($body), 'HTTP transport failed for '.$path);
    return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $received, 'body' => $body];
}
function status(array $response, int $expected, string $context): void
{
    ensure($response['status'] === $expected, $context.': HTTP '.$response['status'].' expected '.$expected);
}
function payload(array $response): array
{
    return json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
}
function upload(string $path, ?string $token, string $bytes, string $filename, string $claimedMime, string $language = 'en'): array
{
    return http($path, $token, 'POST', ['file' => new CURLStringFile($bytes, $filename, $claimedMime)], ['Accept-Language: '.$language]);
}
function snapshot($db, string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        if ($entry->isFile()) {
            $files[$entry->getPathname()] = hash_file('sha256', $entry->getPathname());
        }
    }
    ksort($files);
    return [$db->fetchAllAssociative('SELECT * FROM symsvel_documents ORDER BY id'),
        $db->fetchAllAssociative('SELECT * FROM symsvel_document_deletions ORDER BY id'),
        $db->fetchAllAssociative('SELECT * FROM fixture_document_records ORDER BY id'), $files];
}
function binary(array $response, string $bytes, string $type, string $disposition): void
{
    status($response, 200, 'Binary response');
    $headers = $response['headers'];
    ensure($response['body'] === $bytes, 'Binary payload differs.');
    ensure(($headers['content-type'] ?? null) === $type, 'Wrong MIME.');
    ensure(($headers['content-length'] ?? null) === (string) strlen($bytes), 'Wrong length.');
    ensure(str_starts_with($headers['content-disposition'] ?? '', $disposition.';'), 'Wrong disposition.');
    ensure(str_contains($headers['cache-control'] ?? '', 'no-store'), 'Cacheable private response.');
    ensure(($headers['x-content-type-options'] ?? null) === 'nosniff', 'Missing nosniff.');
    ensure(str_contains($headers['content-security-policy'] ?? '', 'sandbox'), 'Missing CSP sandbox.');
    ensure(($headers['cross-origin-resource-policy'] ?? null) === 'same-origin', 'Missing resource policy.');
    ensure(($headers['access-control-allow-origin'] ?? null) === 'https://bo.qualification.test', 'Native CORS missing.');
}

try {
    // All fixture records and identities live only in the migrated SQLite
    // assembly. Native Admins/Auth/ACL verify the actual opaque tokens.
    $admin = $db->fetchAssociative('SELECT * FROM symsvel_admins WHERE email = ?', ['dev@qualification.test']);
    ensure(is_array($admin), 'Missing initial native admin.');
    $owner = (int) $admin['id'];
    $makeAdmin = static function (string $email, string $role) use ($db, $admin): int {
        $copy = $admin;
        unset($copy['id']);
        $copy['email'] = $email;
        $copy['role_code'] = $role;
        $db->insert('symsvel_admins', $copy);
        return (int) $db->lastInsertId();
    };
    $other = $makeAdmin('other@qualification.test', 'ROLE_SUPER_ADMIN');
    $db->insert('symsvel_roles', ['code' => 'ROLE_FIXTURE_DENIED', 'label' => 'Fixture denied', 'is_system' => 0]);
    $denied = $makeAdmin('denied@qualification.test', 'ROLE_FIXTURE_DENIED');
    $store = new DbalTokenStore($db);
    $issuer = new TokenIssuer($store, new TokenFactory());
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $issue = static fn (int $id, string $context = 'bo'): string =>
        $issuer->issue(new TokenSubject($context, $id), $now)->access->raw;
    $token = $issue($owner);
    $otherToken = $issue($other);
    $deniedToken = $issue($denied);
    $appToken = $issue($owner, 'app');
    $db->executeStatement('CREATE TABLE fixture_document_records (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL, document_id VARCHAR(32) NULL)');
    foreach ([1 => $owner, 2 => $owner, 3 => $other, 4 => $denied, 5 => $owner] as $id => $actor) {
        $db->insert('fixture_document_records', ['id' => $id, 'owner_id' => $actor, 'document_id' => null]);
    }

    $text = "Private document qualification.\n";
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0yQAAAAASUVORK5CYII=', true);
    ensure(is_string($png), 'Invalid fixture PNG.');
    $before = snapshot($db, $root);
    status(upload($base.'1/attachment', null, $text, 'secret.txt', 'text/plain'), 401, 'Anonymous upload');
    status(upload($base.'1/attachment', $appToken, $text, 'secret.txt', 'text/plain'), 401, 'Wrong context');
    status(upload($base.'1/attachment', $otherToken, $text, 'secret.txt', 'text/plain'), 404, 'Other actor upload');
    status(upload($base.'4/attachment', $deniedToken, $text, 'secret.txt', 'text/plain'), 403, 'Native ACL denial');
    $fr = upload($base.'1/attachment', $token, '<html><body>Forbidden</body></html>', 'fake.png', 'image/png', 'fr');
    status($fr, 400, 'Detected MIME rejected');
    $en = upload($base.'1/attachment', $token, '<html><body>Forbidden</body></html>', 'fake.png', 'image/png', 'de');
    status($en, 400, 'English fallback');
    $catalogue = $backend.'/vendor/symsvel-framework/module-documents/back/src/translations/documents.';
    $key = 'documents.upload.disallowed_type';
    ensure(payload($fr)['error']['message'] === Yaml::parseFile($catalogue.'fr.yaml')[$key], 'French MIME diagnostic mismatch.');
    ensure(payload($en)['error']['message'] === Yaml::parseFile($catalogue.'en.yaml')[$key], 'English fallback mismatch.');
    status(upload($base.'1/attachment', $token, str_repeat('A', 4097), 'large.txt', 'text/plain'), 400, 'Oversize rejected');
    ensure(snapshot($db, $root) === $before, 'Rejected uploads modified persistence or bytes.');

    $uploaded = upload($base.'1/attachment', $token, $text, 'preuve été.txt', 'image/png');
    status($uploaded, 201, 'Actual multipart text upload');
    $document = payload($uploaded)['data'];
    ensure($document['mime'] === 'text/plain' && $document['size'] === strlen($text)
        && $document['sha256'] === hash('sha256', $text), 'MIME or metadata incorrect.');
    $id = $document['id'];
    $stored = $db->fetchAssociative('SELECT * FROM symsvel_documents WHERE id = ?', [$id]);
    ensure(is_array($stored) && $stored['visibility'] === 'private'
        && str_starts_with($stored['storage_key'], 'fixture-records/1/')
        && str_ends_with($stored['storage_key'], '.txt'), 'Wrong storage namespace or extension.');
    $path = $root.'/private/'.$stored['storage_key'];
    ensure(file_get_contents($path) === $text, 'Stored bytes differ.');
    ensure(!file_exists($root.'/public/'.$stored['storage_key']), 'Private bytes published publicly.');

    $image = upload($base.'2/attachment', $token, $png, 'image.png', 'image/png');
    status($image, 201, 'Actual PNG upload');
    $read = $base.'1/attachment/download';
    $preview = $base.'2/attachment/preview';
    $imageRead = $base.'2/attachment/download';
    $good = snapshot($db, $root);
    status(http($read), 401, 'Anonymous download');
    status(http($read, str_repeat('x', 43)), 401, 'Unknown token');
    status(http($read, $appToken), 401, 'App token on BO download');
    status(http($read, $otherToken), 404, 'Cross-owner download');
    status(http($base.'4/attachment/download', $deniedToken), 403, 'Native ACL download denial');
    status(http($base.'999/attachment/download', $token), 404, 'Unknown business object');
    status(http('/apibo/documents/'.$id, $token), 404, 'No generic ID endpoint');
    status(http('/media/'.$stored['storage_key']), 404, 'No public private-file route');
    status(upload($base.'1/attachment', $token, $text, 'replace.txt', 'text/plain'), 409, 'Replacement not authorized by fixture');
    $response = http($read, $token);
    binary($response, $text, 'application/octet-stream', 'attachment');
    ensure(str_contains($response['headers']['content-disposition'], "filename*="), 'UTF-8 filename missing.');
    binary(http($imageRead, $token), $png, 'application/octet-stream', 'attachment');
    binary(http($preview, $token), $png, 'image/png', 'inline');
    status(http($base.'1/attachment/preview', $token), 415, 'Unsupported preview');
    binary(http($read, $token, 'GET', null, ['Range: bytes=0-2']), $text, 'application/octet-stream', 'attachment');
    $head = http($read, $token, 'HEAD');
    status($head, 200, 'HEAD');
    ensure($head['body'] === '', 'HEAD returned bytes.');
    ensure(snapshot($db, $root) === $good, 'Read or rejected replacement modified document state.');

    // A linked document whose bytes are missing, whose recorded size differs
    // or whose state is pending must fail closed before returning binary headers.
    $db->update('symsvel_documents', ['state' => 'pending'], ['id' => $id]);
    status(http($read, $token), 404, 'Pending document hidden');
    $db->update('symsvel_documents', ['state' => 'ready'], ['id' => $id]);
    rename($path, $path.'.fixture-held');
    try {
        status(http($read, $token), 404, 'Missing bytes hidden');
    } finally {
        rename($path.'.fixture-held', $path);
    }
    file_put_contents($path, 'short');
    try {
        status(http($read, $token), 404, 'Truncated bytes hidden');
    } finally {
        file_put_contents($path, $text);
    }
    binary(http($read, $token), $text, 'application/octet-stream', 'attachment');
    ensure(snapshot($db, $root) === $good, 'Failure scenarios altered independent document state.');

    // Functional maintenance blocks the business route, not native recovery
    // Settings. No private binary response may bypass it.
    $toggle = '/apibo/settings/settings.maintenance';
    status(http($toggle, $token, 'PUT', '{"value":true}', ['Content-Type: application/json']), 200, 'Enable maintenance');
    try {
        $blocked = http($read, $token);
        status($blocked, 503, 'Functional maintenance');
        ensure(payload($blocked)['maintenance_mode'] === 'functional', 'Wrong maintenance mode.');
        status(upload($base.'5/attachment', $token, $text, 'blocked.txt', 'text/plain'), 503, 'Maintenance upload');
    } finally {
        status(http($toggle, $token, 'PUT', '{"value":false}', ['Content-Type: application/json']), 200, 'Disable maintenance');
    }
    binary(http($read, $token), $text, 'application/octet-stream', 'attachment');
    (new TokenSessionRevoker($store))->revokeAll(new TokenSubject('bo', $owner), $now);
    status(http($read, $token), 401, 'Revoked session');
    ensure(snapshot($db, $root) === $good, 'Maintenance or revocation modified documents.');
    echo "Real multipart, native ACL and object isolation, MIME/size policy, private binary/preview, CORS, maintenance and revoked-session qualification passed.\n";
} finally {
    $db->close();
}
