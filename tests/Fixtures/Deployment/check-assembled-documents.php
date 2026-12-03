<?php

declare(strict_types=1);

use App\Kernel;
use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Documents\DocumentService;
use SymSvel\Module\Documents\DocumentVisibility;
use SymSvel\Module\Documents\UploadPolicy;
use SymSvel\Tooling\Installation\TechnicalMaintenanceState;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

$backend = realpath($argv[1] ?? '');
if ($backend === false || !is_link($backend.'/vendor/symsvel-framework/module-documents')
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !is_file($backend.'/var/qualification.sqlite')) {
    throw new RuntimeException('Isolated migrated Documents fixture required.');
}
require $backend.'/vendor/autoload.php';
(new Dotenv())->bootEnv($backend.'/.env');
$workspace = dirname($backend);
if (($_ENV['STORAGE_ROOT'] ?? $_SERVER['STORAGE_ROOT'] ?? null) !== $workspace.'/storage'
    || !is_dir($workspace.'/storage')) {
    throw new RuntimeException('Documents fixture: runtime Dotenv did not load the expected absolute storage root.');
}
$marker = $workspace.'/.symsvel/maintenance.json';
$deployOwner = $argv[2] ?? '';
if (getenv('GITHUB_ACTIONS') !== 'true' || $deployOwner !== 'www-data') {
    throw new RuntimeException('Distinct isolated CI deployment identity required.');
}
$kernel = new Kernel('prod', false);
$kernel->boot();

function ensure(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function console(string $backend, array $arguments, int $expected = 0): string
{
    $process = new Process([PHP_BINARY, 'bin/console', ...$arguments, '--env=prod', '--no-interaction'], $backend);
    $process->setTimeout(45);
    $process->run();
    ensure($process->getExitCode() === $expected, 'Unexpected CLI result: '.$process->getOutput().$process->getErrorOutput());
    return $process->getOutput().$process->getErrorOutput();
}

/** @return array<string,array{int,int,int,int}> */
function lockManifest(string $workspace): array
{
    $result = [];
    foreach (['maintenance-state.lock', 'maintenance-requests.lock'] as $name) {
        $path = $workspace.'/.symsvel/'.$name;
        clearstatcache(true, $path);
        $stat = stat($path);
        ensure(is_array($stat), 'Native lock missing.');
        $result[$name] = [$stat['ino'], $stat['uid'], $stat['gid'], $stat['mode']];
    }
    return $result;
}

/** Execute only fixture-specific PHP snippets under the distinct account. */
function deploymentProcess(string $owner, string $code, string ...$arguments): Process
{
    return new Process(['sudo', '-n', '-u', $owner, '--', PHP_BINARY, '-r', $code, ...$arguments], sys_get_temp_dir(), null, null, 25);
}

/** @return array{int,array} */
function health(): array
{
    $curl = curl_init('http://127.0.0.1:18766/api/health');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $body = curl_exec($curl);
    ensure(is_string($body), 'Health transport failed.');
    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), json_decode($body, true, 32, JSON_THROW_ON_ERROR)];
}

$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $backend.'/var/qualification.sqlite']);
try {
    $control = $workspace.'/.symsvel';
    $locks = lockManifest($workspace);
    ensure(!is_writable($control) && !is_writable($control.'/maintenance-state.lock')
        && !is_writable($control.'/maintenance-requests.lock'), 'Runtime has unexpected write access to delivery state.');
    ensure(fileowner($control) !== fileowner($workspace.'/storage')
        && $locks['maintenance-state.lock'][1] === fileowner($control)
        && $locks['maintenance-requests.lock'][1] === fileowner($control), 'Distinct lock ownership not established.');
    $service = $kernel->getContainer()->get('symsvel.fixture.document_service');
    ensure($service instanceof DocumentService, 'Native DocumentService is not available in the real kernel.');
    $create = static function (DocumentVisibility $visibility) use ($service) {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'Example text.');
        rewind($source);
        try {
            return $service->store($source, 'notes.txt', $visibility, new UploadPolicy(1024, ['text/plain' => 'txt']));
        } finally {
            fclose($source);
        }
    };
    $keep = $create(DocumentVisibility::PUBLIC);
    ensure($service->publicUrl($keep->id) === 'http://127.0.0.1:18766/media/'.$keep->storageKey, 'Native default media URL mismatch.');
    $pending = $create(DocumentVisibility::PRIVATE);
    $db->update('symsvel_documents', ['state' => 'pending'], ['id' => $pending->id]);
    $status = ['symsvel:documents:recovery:status'];
    $recover = ['symsvel:documents:recover', 'recover-creation', $pending->id];
    $confirm = ['--writers-stopped', '--volume-confirmed', '--http-gate-confirmed'];
    ensure(str_contains(console($backend, [...$status, 'creation', '--locale=fr']), $pending->id), 'Pending ID missing.');
    ensure(str_contains(console($backend, [...$status, 'creation', $pending->id, '--locale=fr']), 'Taille et SHA-256 vérifiés.'), 'FR inspection failed.');
    ensure(str_contains(console($backend, [...$recover, '--locale=fr'], 1), 'Confirmez la qualification du verrou HTTP natif'), 'Missing HTTP gate confirmation refusal.');
    ensure($service->find($pending->id) === null, 'Refusal changed pending record.');

    // Deployment's exact pending file is visible by traversal only; no
    // grant to read its contents or to write the deployment directory.
    $pendingRelease = $backend.'/.git/symsvel-deploy.pending';
    $revision = str_repeat('a', 40)."\n";
    deploymentProcess($deployOwner, 'umask(0077); if (file_put_contents($argv[1], $argv[2]) !== strlen($argv[2])) exit(1);', $pendingRelease, $revision)->mustRun();
    try {
        clearstatcache(true, $pendingRelease);
        ensure(is_file($pendingRelease) && !is_readable($pendingRelease), 'Pending release permissions not isolated.');
        ensure(str_contains(console($backend, [...$recover, ...$confirm, '--locale=fr'], 1), 'Une livraison du backend est active ou interrompue'), 'Pending delivery was not refused in FR.');
        ensure($service->find($pending->id) === null, 'Pending delivery refusal changed metadata.');
    } finally {
        deploymentProcess($deployOwner, 'if (!unlink($argv[1])) exit(1);', $pendingRelease)->mustRun();
    }

    // A real process with the deployment identity holds the exact transition
    // inode. The Symfony Console must refuse without changing SQL or bytes.
    $release = $workspace.'/.fixture-release-transition';
    $hold = deploymentProcess($deployOwner, '
        $lock = fopen($argv[1], "rb");
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(2);
        echo "locked\n"; fflush(STDOUT);
        $deadline = hrtime(true) + 20_000_000_000;
        while (!file_exists($argv[2])) {
            if (hrtime(true) >= $deadline) exit(3);
            usleep(20000);
            clearstatcache(true, $argv[2]);
        }
        fclose($lock);
    ', $control.'/maintenance-state.lock', $release);
    $hold->start();
    try {
        $ready = $hold->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'locked'));
        ensure($ready, 'Distinct deployment process did not acquire the transition lock.');
        ensure(str_contains(console($backend, [...$recover, ...$confirm, '--locale=de'], 1), 'A native maintenance transition is already running.'), 'Concurrent transition was not refused with EN fallback.');
        ensure($service->find($pending->id) === null, 'Concurrent transition refusal changed metadata.');
        ensure(health()[0] === 200, 'Transition-only lock unexpectedly blocked HTTP.');
    } finally {
        touch($release);
        $hold->wait();
        unlink($release);
    }
    ensure($hold->isSuccessful(), 'Distinct deployment lock holder failed.');
    ensure(lockManifest($workspace) === $locks, 'Native lock changed during refusals.');

    // Check the actual front controller while holding the same native locks
    // used by recovery. No persistent delivery marker is borrowed or created.
    ensure(health()[0] === 200, 'Back is not ready before recovery exclusion.');
    (new TechnicalMaintenanceState())->withQuiescedRequests($workspace, true, static function () use ($marker): void {
        [$code, $body] = health();
        ensure($code === 503 && ($body['maintenance_mode'] ?? null) === 'technical', 'HTTP gate did not exclude new requests.');
        ensure(!file_exists($marker), 'Offline exclusion created a CD marker.');
    }, 0);
    ensure(health()[0] === 200, 'HTTP not restored after lock release.');

    ensure(str_contains(console($backend, [...$recover, ...$confirm, '--locale=de']), 'The requested document recovery operation completed.'), 'Recovery English fallback failed.');
    ensure($service->find($pending->id) !== null, 'Real Console did not recover pending document.');
    ensure($service->find($keep->id) !== null, 'Independent document missing.');
    ensure(file_get_contents($workspace.'/storage/public/'.$keep->storageKey) === 'Example text.', 'Independent public bytes altered.');
    ensure(!file_exists($marker), 'Recovery created persistent CD marker.');
    ensure(health()[0] === 200, 'HTTP not restored after recovery.');
    ensure(lockManifest($workspace) === $locks, 'Recovery changed lock identity or permissions.');
    ensure(!is_writable($control), 'Recovery changed control directory permissions.');
    echo "Real Back kernel, Documents services, native migrations, FR/EN recovery commands and distinct-identity HTTP exclusion qualified.\n";
} finally {
    $db->close();
    $kernel->shutdown();
}
