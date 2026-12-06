<?php

declare(strict_types=1);

use App\Maintenance\TechnicalMaintenance;

require dirname(__DIR__, 3).'/src/Maintenance/TechnicalMaintenance.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === 'request') {
    $root = $argv[2];
    check(TechnicalMaintenance::admit($root), 'Initial request must be admitted');
    // Keep the simulated request alive until the parent creates its marker.
    file_put_contents($root.'/ready', '1');
    $deadline = microtime(true) + 15;
    while (!is_file($root.'/finish')) {
        clearstatcache();
        check(microtime(true) < $deadline, 'Parent did not finish test');
        usleep(20000);
    }
    check(TechnicalMaintenance::admit($root), 'Repeated runtime include must retain admitted request');
    register_shutdown_function(static function () use ($root): void {
        // Shutdown handlers are still part of the active request.
        file_put_contents($root.'/shutdown', '1');
        $deadline = microtime(true) + 15;
        while (!is_file($root.'/release')) {
            clearstatcache();
            check(microtime(true) < $deadline, 'Parent did not release shutdown');
            usleep(20000);
        }
    });
    exit(0);
}

$root = sys_get_temp_dir().'/symsvel-drain-'.bin2hex(random_bytes(8));
mkdir($root.'/.symsvel', 0777, true);
$marker = $root.'/.symsvel/maintenance.json';
$path = $root.'/.symsvel/maintenance-requests.lock';
$process = null;
$lock = null;
try {
    $process = proc_open([PHP_BINARY, __FILE__, 'request', $root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Start concurrent PHP request');
    fclose($pipes[0]);
    $waitFor = static function (string $file): void {
        $deadline = microtime(true) + 10;
        while (!is_file($file)) {
            clearstatcache();
            check(microtime(true) < $deadline, 'Timed out waiting for '.$file);
            usleep(20000);
        }
    };
    $waitFor($root.'/ready');
    file_put_contents($marker, '{"schema":1}');
    check(!TechnicalMaintenance::admit($root), 'New requests must be refused');
    $lock = fopen($path, 'c+b');
    check(is_resource($lock), 'Open stable request lock');
    check(!flock($lock, LOCK_EX | LOCK_NB), 'Delivery must wait for active request');
    file_put_contents($root.'/finish', '1');
    $waitFor($root.'/shutdown');
    check(!flock($lock, LOCK_EX | LOCK_NB), 'Delivery must also wait for shutdown handlers');
    file_put_contents($root.'/release', '1');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $process = null;
    check($exit === 0, 'Request failed: '.$out.' '.$err);
    check(flock($lock, LOCK_EX | LOCK_NB), 'Delivery can now acquire exclusive lock');
    check(!TechnicalMaintenance::admit($root), 'Marker keeps new requests closed during delivery');
    unlink($marker);
    check(!TechnicalMaintenance::admit($root), 'Exclusive lock prevents premature admission');
    flock($lock, LOCK_UN);
    fclose($lock);
    $lock = null;
    echo "Native request drain contract passed.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($process);
    }
    if (is_resource($lock)) {
        fclose($lock);
    }
    foreach (glob($root.'/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    foreach (glob($root.'/.symsvel/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($root.'/.symsvel');
    rmdir($root);
}
