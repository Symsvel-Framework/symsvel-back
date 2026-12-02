<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;
use SymSvel\Tooling\Installation\TechnicalMaintenanceState;
use Symfony\Component\Process\Process;

$backend = realpath($argv[1] ?? '');
if ($backend === false || !is_link($backend.'/vendor/symsvel-framework/module-settings')
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/var/qualification.sqlite')) {
    throw new RuntimeException('Isolated migrated maintenance fixture required.');
}
require $backend.'/vendor/autoload.php';
$workspace = dirname($backend);
$marker = $workspace.'/.symsvel/maintenance.json';
$revision = str_repeat('a', 40);
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

/** @return array{status:int,headers:array<string,string>,body:array} */
function request(string $path, string $method = 'GET', ?array $payload = null, ?string $token = null): array
{
    $headers = ['Accept: application/json', 'Origin: https://bo.qualification.test'];
    if ($payload !== null) $headers[] = 'Content-Type: application/json';
    if ($token !== null) $headers[] = 'Authorization: Bearer '.$token;
    $curl = curl_init('http://127.0.0.1:18766'.$path);
    $received = [];
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $received[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        },
    ]);
    if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    ensure(is_string($body), $path.' transport failed');
    try {
        $json = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException($path.' returned non-JSON, status '.$status);
    }
    ensure(is_array($json), $path.' unexpected response type');
    return ['status' => $status, 'headers' => $received, 'body' => $json];
}

function contract(array $response, int $status, bool $maintenance, ?string $mode): void
{
    ensure($response['status'] === $status, 'Unexpected HTTP status '.$response['status'].' expected '.$status.'; code: '.($response['body']['error']['code'] ?? 'none'));
    ensure(array_key_first($response['body']) === 'maintenance' && $response['body']['maintenance'] === $maintenance, 'Incorrect JSON maintenance field');
    $headers = $response['headers'];
    ensure(($headers['x-symsvel-maintenance'] ?? null) === ($maintenance ? 'true' : 'false'), 'Missing maintenance header');
    ensure(($headers['x-symsvel-maintenance-mode'] ?? null) === $mode, 'Incorrect maintenance mode header');
    ensure(str_contains($headers['cache-control'] ?? '', 'no-store'), 'Missing no-store');
    ensure(($headers['access-control-allow-origin'] ?? null) === 'https://bo.qualification.test', 'CORS origin missing');
    $exposed = strtolower($headers['access-control-expose-headers'] ?? '');
    ensure(str_contains($exposed, 'x-symsvel-maintenance') && str_contains($exposed, 'x-symsvel-maintenance-mode'), 'Missing CORS exposure');
}

try {
    $health = request('/api/health');
    contract($health, 200, false, null);
    ensure($health['body']['data']['status'] === 'ok', 'Kernel health missing');
    ensure(is_file($workspace.'/.symsvel/maintenance-requests.lock'), 'Real HTTP must initialize lock');
    ensure((string) $db->fetchOne("SELECT value FROM symsvel_settings WHERE setting_key = 'settings.maintenance'") === '0', 'Synchronized default must be off');

    // Real native admin and Auth store; issue a fixture token, not a bypass
    // or a claim that the interactive password/2FA flow was tested.
    $id = (int) $db->fetchOne('SELECT id FROM symsvel_admins WHERE email = ?', ['dev@qualification.test']);
    ensure($id > 0, 'Initial administrator missing');
    $token = (new TokenIssuer(new DbalTokenStore($db), new TokenFactory()))
        ->issue(new TokenSubject('bo', $id), new DateTimeImmutable('now', new DateTimeZone('UTC')))->access->raw;
    $toggle = '/apibo/settings/settings.maintenance';
    contract(request($toggle, 'PUT', ['value' => true]), 401, false, null);
    contract(request($toggle, 'PUT', ['value' => true], $token), 200, true, 'functional');
    contract(request('/api/health'), 200, true, 'functional');
    contract(request('/apibo/auth/me', 'GET', null, $token), 200, true, 'functional');
    contract(request('/apibo/settings', 'GET', null, $token), 200, true, 'functional');
    contract(request('/apibo/settings'), 401, true, 'functional');
    contract(request($toggle, 'PUT', ['value' => false]), 401, true, 'functional');
    $blocked = request('/apiopen/project');
    contract($blocked, 503, true, 'functional');
    ensure($blocked['body']['error']['code'] === 'maintenance', 'Incorrect blocked error');
    contract(request('/apibo/settings/mails.sender_email', 'PUT', ['value' => 'blocked@qualification.test'], $token), 503, true, 'functional');

    $state = new TechnicalMaintenanceState();
    $state->deliver($workspace, $revision, function () use ($backend, $revision, $token, $toggle, $marker): bool {
        contract(request('/api/health'), 503, true, 'technical');
        contract(request($toggle, 'PUT', ['value' => false], $token), 503, true, 'technical');
        (new Process([PHP_BINARY, 'bin/console', 'symsvel:production:verify', '--env=prod', '--no-interaction', '--revision='.$revision], $backend))->mustRun();
        ensure(is_file($marker), 'CLI verification must not clear marker');
        return true;
    });
    ensure(!is_file($marker), 'Verified technical delivery must release only its own marker');
    contract(request('/api/health'), 200, true, 'functional');
    ensure((string) $db->fetchOne("SELECT value FROM symsvel_settings WHERE setting_key = 'settings.maintenance'") === '1', 'Technical release cleared functional state');
    contract(request($toggle, 'PUT', ['value' => false], $token), 200, false, null);
    contract(request('/apiopen/project'), 200, false, null);
    $state->deliver($workspace, $revision, function () use ($backend, $revision): bool {
        contract(request('/api/health'), 503, true, 'technical');
        (new Process([PHP_BINARY, 'bin/console', 'symsvel:production:verify', '--env=prod', '--no-interaction', '--revision='.$revision], $backend))->mustRun();
        return true;
    });
    contract(request('/api/health'), 200, false, null);
    echo "Real HTTP, BO ACL recovery, independent states and prod readiness passed.\n";
} finally {
    $db->close();
}
