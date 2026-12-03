<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;

$backend = realpath($argv[1] ?? '');
$bo = realpath($argv[2] ?? '');
$action = $argv[3] ?? '';
if (getenv('GITHUB_ACTIONS') !== 'true' || $backend === false || $bo === false
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/src/Controller/DocumentsBusinessController.php')
    || !is_link($backend.'/vendor/symsvel-framework/module-documents')
    || !is_dir($bo.'/src/lib/modules/documents')) {
    throw new RuntimeException('Disposable Back and BO CI assemblies required.');
}
require $backend.'/vendor/autoload.php';
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$config = $bo.'/src/lib/modules/documents/browser-qualification-config.ts';
$root = dirname($backend).'/storage';
try {
    if ($action === 'prepare') {
        ensure(!file_exists($config), 'Browser fixture configuration already exists.');
        $issuer = new TokenIssuer(new DbalTokenStore($db), new TokenFactory());
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $actors = [];
        foreach (['owner' => 'dev', 'other' => 'other', 'denied' => 'denied'] as $name => $email) {
            $id = (int) $db->fetchOne('SELECT id FROM symsvel_admins WHERE email = ?', [$email.'@qualification.test']);
            ensure($id > 0, 'Fixture actor missing.');
            $pair = $issuer->issue(new TokenSubject('bo', $id), $now);
            // The test simulates only initial token delivery; every business
            // request and identity check uses the real native backend.
            $actors[$name] = ['id' => $id, 'access_token' => $pair->access->raw,
                'expires_at' => $now->modify('+5 minutes')->format(DATE_ATOM), 'token_type' => 'Bearer'];
        }
        foreach ([6 => 'owner', 7 => 'other', 8 => 'owner', 9 => 'denied'] as $id => $actor) {
            $db->insert('fixture_document_records', ['id' => $id, 'owner_id' => $actors[$actor]['id'], 'document_id' => null]);
        }
        $old = umask(0077);
        try {
            ensure(file_put_contents($config, 'export default '.json_encode($actors, JSON_THROW_ON_ERROR)." as const;\n") !== false, 'Cannot write isolated browser configuration.');
        } finally {
            umask($old);
        }
        echo "Native fixture identities and business records prepared; no secrets logged.\n";
    } elseif ($action === 'verify') {
        $row = $db->fetchAssociative('SELECT d.* FROM fixture_document_records r JOIN symsvel_documents d ON d.id = r.document_id WHERE r.id = 6');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', true);
        ensure(is_array($row) && is_string($bytes), 'Browser upload not persisted.');
        ensure($row['state'] === 'ready' && $row['visibility'] === 'private'
            && $row['mime_type'] === 'image/png' && $row['original_name'] === 'preuve été.png'
            && (int) $row['size'] === strlen($bytes) && $row['sha256'] === hash('sha256', $bytes)
            && str_starts_with($row['storage_key'], 'fixture-records/6/'), 'Browser upload metadata mismatch.');
        ensure(file_get_contents($root.'/private/'.$row['storage_key']) === $bytes, 'Browser bytes differ on disk.');
        ensure(!file_exists($root.'/public/'.$row['storage_key']), 'Browser private bytes leaked to public.');
        ensure((int) $db->fetchOne('SELECT COUNT(*) FROM fixture_document_records WHERE id IN (7,8,9) AND document_id IS NOT NULL') === 0, 'Rejected browser uploads changed business relations.');
        foreach ([7, 8, 9] as $id) {
            ensure(!is_dir($root.'/private/fixture-records/'.$id), 'Rejected browser upload created a storage directory.');
        }
        ensure((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_documents WHERE storage_key LIKE 'fixture-records/6/%'") === 1, 'Duplicate document after browser requests.');
        ensure((int) $db->fetchOne("SELECT COUNT(*) FROM symsvel_documents WHERE storage_key LIKE 'fixture-records/7/%' OR storage_key LIKE 'fixture-records/8/%' OR storage_key LIKE 'fixture-records/9/%'") === 0, 'Rejected browser upload left metadata.');
        ensure((string) $db->fetchOne("SELECT value FROM symsvel_settings WHERE setting_key = 'settings.maintenance'") === '0', 'Fixture left functional maintenance active.');
        echo "Browser upload and refusal persistence verified against native SQL and storage.\n";
    } else {
        throw new RuntimeException('Unknown fixture action.');
    }
} finally {
    $db->close();
}
