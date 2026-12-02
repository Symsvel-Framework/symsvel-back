<?php

declare(strict_types=1);

// Install without booting Symfony: APP_SECRET and DATABASE_URL are not ready yet.
$backend = dirname(__DIR__);
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
// The technical deployment gate must run before Setup and Composer, including
// when a previous delivery has been interrupted.
require_once $backend.'/src/Maintenance/TechnicalMaintenance.php';
$workspace = dirname($backend);
if (!\App\Maintenance\TechnicalMaintenance::admitted() && \App\Maintenance\TechnicalMaintenance::active($workspace)) {
    \App\Maintenance\TechnicalMaintenance::respond($backend, is_string($path) ? $path : '/', $_SERVER);
}

// An installed project must acquire its request lock before any Composer
// loading, including the closed Setup routes. Fresh Setup still owns its
// existing initialization protocol.
$stateFile = $workspace.'/.symsvel/setup.json';
$state = is_file($stateFile) && !is_link($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
$completed = is_array($state) && ($state['status'] ?? null) === 'completed';
if ($completed && !\App\Maintenance\TechnicalMaintenance::admit($workspace)) {
    \App\Maintenance\TechnicalMaintenance::respond($backend, is_string($path) ? $path : '/', $_SERVER);
}

if (in_array($path, ['/setup', '/setup/admin', '/prod_settings', '/prod_settings/admin'], true)) {
    $installer = $backend.'/src/Setup/StandaloneSetup.php';
    if (!is_file($installer) || is_link($installer)) {
        http_response_code(404);
        exit;
    }
    require_once $backend.'/vendor/autoload.php';
    require_once $installer;
    \App\Setup\StandaloneSetup::handle($backend, $path);
    exit;
}

// Never expose the default dev environment before the first setup.
if (!is_file($backend.'/.env.local') || is_link($backend.'/.env.local')
    || !$completed) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo 'Installation SymSvel non initialisée. Ouvrez /prod_settings.';
    exit;
}

require_once $backend.'/vendor/autoload_runtime.php';

return static function (array $context) {
    return new \App\Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);
};
