<?php

declare(strict_types=1);

use App\Maintenance\TechnicalMaintenance;

require dirname(__DIR__, 3).'/src/Maintenance/TechnicalMaintenance.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$workspace = sys_get_temp_dir().'/symsvel-maintenance-'.bin2hex(random_bytes(8));
$backend = $workspace.'/backend';
$state = $workspace.'/.symsvel';
$marker = $state.'/maintenance.json';
mkdir($backend, 0777, true);
mkdir($state, 0777, true);
try {
    check(!TechnicalMaintenance::active($workspace), 'Normal runtime must be open');
    file_put_contents($marker, '{broken marker');
    check(TechnicalMaintenance::active($workspace), 'Any existing marker must close runtime');
    unlink($marker);
    mkdir($marker);
    check(TechnicalMaintenance::active($workspace), 'Unexpected marker directory must close runtime');
    rmdir($marker);
    if (@symlink($state.'/missing', $marker)) {
        check(TechnicalMaintenance::active($workspace), 'Broken symlink must close runtime');
        unlink($marker);
    }

    $env = $backend.'/.env.local';
    file_put_contents($env, "SYMSVEL_BO_ORIGIN=\"https://bo.example.test\"\nSYMSVEL_APP_ORIGIN=\"https://app.example.test\"\nSYMSVEL_FRONT_ORIGIN=\"https://www.example.test\"\n");
    $server = ['REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://app.example.test'];
    $response = TechnicalMaintenance::response($backend, '/api/orders', $server);
    check($response['status'] === 503, 'Maintenance returns 503');
    check(json_decode($response['body'], true, 8, JSON_THROW_ON_ERROR) === ['maintenance' => true, 'maintenance_mode' => 'technical', 'error' => ['code' => 'maintenance']], 'Machine-readable maintenance contract');
    check($response['headers']['Cache-Control'] === 'no-store', 'Maintenance must not be cached');
    check($response['headers']['X-SymSvel-Maintenance'] === 'true', 'Maintenance header');
    check($response['headers']['X-SymSvel-Maintenance-Mode'] === 'technical', 'Technical maintenance mode');
    check($response['headers']['Access-Control-Expose-Headers'] === 'X-SymSvel-Maintenance, X-SymSvel-Maintenance-Mode', 'Browser can read both maintenance headers');
    check($response['headers']['Access-Control-Allow-Origin'] === $server['HTTP_ORIGIN'], 'Exact configured origin');
    check(!isset($response['headers']['Access-Control-Allow-Credentials']), 'Business APIs never permit credentials');
    foreach (['https://evil.example.test', 'https://app.example.test.evil.test', 'null', 'http://app.example.test'] as $origin) {
        $rejected = TechnicalMaintenance::response($backend, '/api/orders', ['HTTP_ORIGIN' => $origin]);
        check(!isset($rejected['headers']['Access-Control-Allow-Origin']), 'Foreign origin rejected');
    }

    $preflight = ['REQUEST_METHOD' => 'OPTIONS', 'HTTP_ORIGIN' => 'https://bo.example.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'PUT', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, Content-Type'];
    $response = TechnicalMaintenance::response($backend, '/apibo/settings/example', $preflight);
    check($response['status'] === 204 && $response['body'] === '', 'Preflight must allow browser to read subsequent 503');
    check(!isset($response['headers']['Access-Control-Allow-Credentials']), 'No credentials on Settings');
    $response = TechnicalMaintenance::response($backend, '/apibo/settings/example', array_replace($preflight, ['HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'X-Untrusted']));
    check($response['status'] === 503, 'Unsupported preflight headers rejected');
    foreach (['/apibo/auth/browser/refresh', '/apiopen/auth/browser/refresh'] as $path) {
        $response = TechnicalMaintenance::response($backend, $path, array_replace($preflight, [
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'Content-Type',
        ]));
        check($response['status'] === 204 && $response['headers']['Access-Control-Allow-Credentials'] === 'true', 'Browser auth preflight retains narrow cookie contract');
        $response = TechnicalMaintenance::response($backend, $path, $preflight);
        check($response['status'] === 503, 'Unsupported browser auth preflight rejected');
    }
    $response = TechnicalMaintenance::response($backend, '/prod_settings', $server);
    check($response['status'] === 503 && !isset($response['headers']['Access-Control-Allow-Origin']), 'Setup is also closed, without CORS');
    check(TechnicalMaintenance::response($backend, '/api/health', ['REQUEST_METHOD' => 'HEAD'])['body'] === '', 'HEAD has no body');

    file_put_contents($env, "SYMSVEL_BO_ORIGIN=\"https://bo.example.test\"\n", FILE_APPEND);
    check(TechnicalMaintenance::allowedOrigins($backend) === [], 'Duplicate origin fails closed');
    unlink($env);
    check(TechnicalMaintenance::allowedOrigins($backend) === [], 'Missing env denies CORS');
    check(!TechnicalMaintenance::active($workspace), 'Removing marker opens normal bootstrap');
    echo "Native technical maintenance contract passed.\n";
} finally {
    if (is_link($marker) || is_file($marker)) {
        unlink($marker);
    } elseif (is_dir($marker)) {
        rmdir($marker);
    }
    if (is_file($backend.'/.env.local')) {
        unlink($backend.'/.env.local');
    }
    rmdir($state);
    rmdir($backend);
    rmdir($workspace);
}
