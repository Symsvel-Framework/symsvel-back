<?php

declare(strict_types=1);

namespace App\Setup;

use SymSvel\Tooling\Installation\SetupState;
use SymSvel\Tooling\Installation\ProductionRuntimePermissions;
use Symfony\Component\HttpFoundation\Request;
use SymSvel\Tooling\Process\PhpCliExecutableResolver;
use SymSvel\Tooling\Update\ProjectChannel;

/**
 * Bootstrap HTTP independent from Symfony's Kernel and services.
 * Composer autoload and CLI tooling are available after composer install.
 * This file is deleted on successful production setup; setup.json remains the lock.
 */
final class StandaloneSetup
{
    private const PATHS = ['/setup', '/setup/admin', '/prod_settings', '/prod_settings/admin'];

    public static function isSetupPath(string $path): bool
    {
        return in_array($path, self::PATHS, true);
    }

    public static function handle(string $backend, string $path): void
    {
        $production = str_starts_with($path, '/prod_settings');
        $workspace = dirname($backend);
        if (!self::isSetupPath($path)) {
            self::abort(404, 'Page introuvable.');
        }
        if (!$production && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            self::abort(403, 'Setup local : accès loopback uniquement.');
        }
        // Installation/migrations can exceed PHP-FPM's request execution limit.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            self::abort(405, 'Méthode non autorisée.');
        }
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        try {
            $state = new SetupState();
            if ($production && $state->read($workspace) === null) {
                self::qualifyProductionRuntime($backend);
                $state->initialize($workspace);
            }
            $status = $state->read($workspace);
            if (!in_array($status, [SetupState::PENDING, SetupState::RUNNING, SetupState::DATABASE_READY], true)) {
                self::abort(404, 'Setup indisponible ou déjà terminé.');
            }
            self::session($production);
            if ($method === 'POST' && !hash_equals((string) $_SESSION['symsvel_setup_csrf'], (string) ($_POST['_token'] ?? ''))) {
                self::abort(403, 'Requête de Setup invalide.');
            }
            if ($production && $method === 'POST') {
                self::qualifyProductionRuntime($backend);
            }
            // Recheck the CLI-qualified owner even when resuming interrupted migrations.
            if (!$production && ($writer = DocumentStorageSetup::qualifiedLocalWriterUid()) !== null) {
                DocumentStorageSetup::assertLocalWriter($backend, $writer);
            }
            $adminPage = str_ends_with($path, '/admin');
            if (!$adminPage) {
                if ($production && in_array($status, [SetupState::RUNNING, SetupState::DATABASE_READY], true)
                    && (new ProductionSetupConfig())->read($workspace) !== null) {
                    self::redirect('/prod_settings/admin');
                }
                if (!$production && $status === SetupState::DATABASE_READY) {
                    self::redirect('/setup/admin');
                }
                if (!$production && $status === SetupState::RUNNING) {
                    // Tooling accepts RUNNING and resumes incomplete migrations.
                    // Never ask for database credentials again after phase 1 saved them.
                    if ($method === 'POST') {
                        self::command($backend, ['symsvel:setup:database', '--no-interaction'], null, 'Migration recovery');
                        self::redirect('/setup/admin');
                    }
                    $csrf = self::esc((string) $_SESSION['symsvel_setup_csrf']);
                    self::page('Reprendre les migrations',
                        '<p>La préparation de la base a été interrompue. Les paramètres sont conservés.</p>'
                        .'<form method="post"><input type="hidden" name="_token" value="'.$csrf.'">'
                        .'<button type="submit">Reprendre les migrations sans effacer les données</button></form>');
                }
                if ($method === 'POST') {
                    try {
                        self::configure($backend, $workspace, $production, $status);
                    } catch (SetupFormError $error) {
                        self::configurationPage($backend, $production, $_POST, $error);
                    }
                }
                self::configurationPage($backend, $production);
                return;
            }
            if ($production && (new ProductionSetupConfig())->read($workspace) === null) {
                self::redirect('/prod_settings');
            }
            if (!$production && $status !== SetupState::DATABASE_READY) {
                self::redirect('/setup');
            }
            if ($method === 'POST') {
                try {
                    self::finish($backend, $workspace, $production, $status);
                } catch (SetupFormError $error) {
                    self::administratorPage($production, $status, $backend, $_POST, $error);
                }
            }
            self::administratorPage($production, $status, $backend);
        } catch (\Throwable $exception) {
            // Public setup must never disclose DATABASE_URL, passwords or command stderr.
            error_log('SymSvel native setup failed: '.get_class($exception));
            self::page('Installation interrompue', '<p role="alert">'.self::esc(self::safeMessage($exception)).'</p><p>Les données déjà créées sont conservées. Corrigez la cause puis reprenez le Setup.</p>', 503);
        }
    }

    /** Probe the actual HTTP identity; never grant permissions from a request. */
    private static function qualifyProductionRuntime(string $backend): void
    {
        // Independent stable Tooling installations retain their existing contract.
        if (!class_exists(ProductionRuntimePermissions::class)) {
            return;
        }
        try {
            (new ProductionRuntimePermissions())->qualify($backend);
        } catch (\Throwable $failure) {
            $locale = Request::createFromGlobals()->getPreferredLanguage(['en', 'fr']) ?? 'en';
            throw new \RuntimeException(ProductionRuntimePermissions::text($failure->getMessage(), $locale), 0, $failure);
        }
    }

    private static function session(bool $production): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_name('SYMSVEL_SETUP');
        session_set_cookie_params([
            'lifetime' => 0, 'path' => $production ? '/prod_settings' : '/setup',
            'secure' => $production, 'httponly' => true, 'samesite' => 'Strict',
        ]);
        if (!session_start()) {
            throw new \RuntimeException('Setup session unavailable.');
        }
        if (!isset($_SESSION['symsvel_setup_csrf'])) {
            $_SESSION['symsvel_setup_csrf'] = bin2hex(random_bytes(32));
        }
    }

    private static function configure(string $backend, string $workspace, bool $production, string $status): never
    {
        if ($status !== SetupState::PENDING) {
            throw new \RuntimeException('Configuration déjà commencée. Reprenez la phase 2.');
        }
        $value = static fn (string $key, string $default = ''): string => SetupForm::submitted($_POST, $key, $default);
        $name = trim($value('project_name'));
        $domain = trim($value('local_domain'));
        $metadata = new ProjectMetadata();
        SetupForm::check('project_name', ['project_name'], static fn () => $metadata->validate($name));
        SetupForm::check('local_domain', ['local_domain'], static fn () => $metadata->validateLocalDomain($domain));
        $submitted = [];
        foreach (['back', 'bo', 'app', 'front'] as $scope) {
            $submitted[$scope] = $value('origin_'.$scope);
        }
        $origins = (new ProjectUrlMapping())->normalize($submitted, $production);
        $repos = [];
        $deploymentPaths = [];
        $setupConfig = new ProductionSetupConfig();
        if ($production) {
            foreach (['bo', 'app', 'front'] as $scope) {
                $repos[$scope] = SetupForm::check('repository_invalid', ['repo_'.$scope],
                    static fn () => $setupConfig->normalizeRepository($value('repo_'.$scope)));
            }
            if ($repos['bo'] === '') {
                throw new SetupFormError('repository_required', ['repo_bo']);
            }
            $separate = $value('separate_interfaces', '0');
            if (!in_array($separate, ['0', '1'], true)) {
                throw new SetupFormError('invalid_value', ['separate_interfaces']);
            }
            $paths = [];
            if ($separate === '1') {
                foreach ($repos as $scope => $repository) {
                    if ($repository !== '') {
                        $paths[$scope] = $value('deploy_path_'.$scope);
                    }
                }
            }
            $deploymentPaths = $setupConfig->deploymentPaths($backend, $repos, $paths, $separate === '1');
        }
        $driver = $value('db_driver', 'postgresql');
        try {
            $databaseUrl = (new DatabaseConnectionConfig())->buildSelectedUrl(
                $driver, $value('db_host', '127.0.0.1'), $value('db_port', '5432'),
                $value('db_name'), $value('db_user'), $value('db_password'),
                $value('db_sqlite_path', 'var/app.sqlite'),
            );
        } catch (\RuntimeException $error) {
            throw new SetupFormError('db_connection', ['db_driver', 'db_host', 'db_port', 'db_user', 'db_password'], $error);
        }
        try {
            $storage = DocumentStorageSetup::prepare($backend, $value('storage_public_url'), $production);
        } catch (\InvalidArgumentException $error) {
            if ($error->getPrevious()?->getMessage() === 'documents.provision.invalid_public_url') {
                throw new SetupFormError('storage_url', ['storage_public_url'], $error);
            }
            throw $error;
        }
        if ($production) {
            self::prepareProductionChannel($backend);
            (new ProductionEnvironmentWriter())->write($backend, $databaseUrl, $domain, $origins, $name, $storage);
            $metadata->save($workspace, $name, $domain);
            $setupConfig->save($workspace, $repos, $deploymentPaths);
            (new SetupState())->transition($workspace, SetupState::PENDING, SetupState::RUNNING);
            self::redirect('/prod_settings/admin');
        }
        self::writeLocalEnvironment($backend, $databaseUrl, $domain, $origins, $name, $storage);
        $metadata->save($workspace, $name, $domain);
        // The established Tooling command owns database creation and migrations.
        self::command($backend, ['symsvel:setup:database', '--no-interaction'], null, 'Database preparation');
        self::redirect('/setup/admin');
    }

    /** Rebuild the private project channel from its committed Composer root constraint. */
    private static function prepareProductionChannel(string $backend): void
    {
        $channelFile = $backend.'/.symsvel/project.json';
        if (is_link($channelFile) || is_link(dirname($channelFile))) {
            throw new \RuntimeException('Symlinked project channel refused.');
        }
        if (is_file($channelFile)) {
            // Never replace a channel already established for this deployment.
            ProjectChannel::read($backend);
            return;
        }
        $manifest = json_decode((string) file_get_contents($backend.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $core = $manifest['require']['symsvel-framework/core'] ?? null;
        if (!is_string($core) || trim($core) === '') {
            throw new \RuntimeException('Core provenance missing from project Composer manifest.');
        }
        // The project root manifest is the authority; APP_ENV=prod does not
        // imply stable packages when Choralys is a --dev crash-test.
        $channel = str_starts_with(trim($core), 'dev-') ? ProjectChannel::DEV : ProjectChannel::STABLE;
        ProjectChannel::write($backend, $channel);
    }

    private static function writeLocalEnvironment(string $backend, string $databaseUrl, string $domain, array $origins, string $name, array $storage = []): void
    {
        DocumentStorageSetup::assertParameters($storage);
        $path = $backend.'/.env.local';
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new \RuntimeException('Invalid local configuration.');
        }
        $existing = is_file($path) ? (string) file_get_contents($path) : '';
        $lines = preg_split('/\r\n|\n|\r/', $existing) ?: [];
        $secret = null;
        foreach ($lines as $line) {
            if (preg_match('/^APP_SECRET="([a-f0-9]{64})"$/D', $line, $m)) {
                $secret = $m[1];
            }
        }
        $keys = ['APP_ENV', 'APP_DEBUG', 'APP_SECRET', 'DATABASE_URL', 'SYMSVEL_CORS_ALLOW_ORIGIN',
            'SYMSVEL_PROJECT_NAME_B64', 'SYMSVEL_BO_DOMAIN', 'SYMSVEL_BACK_ORIGIN', 'SYMSVEL_BO_ORIGIN', 'SYMSVEL_APP_ORIGIN', 'SYMSVEL_FRONT_ORIGIN'];
        $keys = array_merge($keys, array_keys($storage));
        $lines = array_values(array_filter($lines, static function (string $line) use ($keys): bool {
            foreach ($keys as $key) {
                if (preg_match('/^\s*'.preg_quote($key, '/').'\s*=/', $line) === 1) {
                    return false;
                }
            }
            return trim($line) !== '';
        }));
        $values = ['APP_ENV' => 'dev', 'APP_DEBUG' => '1',
            'APP_SECRET' => $secret ?? bin2hex(random_bytes(32)), 'DATABASE_URL' => $databaseUrl,
            'SYMSVEL_PROJECT_NAME_B64' => base64_encode(trim($name))]
            + (new ProjectUrlMapping())->environment($origins, $domain) + $storage;
        foreach ($values as $key => $value) {
            $lines[] = $key.'='.(array_key_exists($key, $storage)
                ? DocumentStorageSetup::encode($key, $value)
                : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
        $temp = tempnam($backend, '.env-setup-');
        if ($temp === false) {
            throw new \RuntimeException('Unable to prepare local configuration.');
        }
        try {
            // Local developer and HTTP server can have distinct OS identities.
            // Publish read-only access for other local users, never write/execute.
            if (dirname($temp) !== $backend || !chmod($temp, 0600)
                || file_put_contents($temp, implode("\n", $lines)."\n") === false
                || !chmod($temp, 0644) || !rename($temp, $path)) {
                throw new \RuntimeException('Unable to publish local configuration.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }

    private static function finish(string $backend, string $workspace, bool $production, string $status): never
    {
        $action = SetupForm::submitted($_POST, 'setup_action');
        if ($production) {
            if (!in_array($action, ['doctrine', 'dump', 'complete'], true)) {
                self::abort(400, 'Action invalide.');
            }
            if ($status === SetupState::RUNNING && $action === 'complete') {
                throw new \RuntimeException('Initialisation de la base encore nécessaire.');
            }
            // Validate user input before migrations, imports and account creation.
            $setupConfig = new ProductionSetupConfig();
            $repositories = $setupConfig->read($workspace) ?? [];
            $deploymentPaths = $setupConfig->readDeploymentPaths($workspace);
            $configured = array_filter($repositories, static fn (string $url): bool => $url !== '');
            $token = trim(SetupForm::submitted($_POST, 'github_token'));
            if ($configured !== [] && $token === '') {
                throw new SetupFormError('github_token', ['github_token']);
            }
            if ($configured !== [] && array_diff_key($configured, $deploymentPaths) !== []) {
                throw new \RuntimeException('Interface CD: confirmed deployment paths missing. Complete phase 1 with the current Setup before dispatching.');
            }
            $setupConfig->deploymentPaths($backend, $repositories, $deploymentPaths, true);
            if ($action === 'doctrine') {
                self::validateAdministrator();
            }
            if ($status === SetupState::RUNNING) {
                if ($action === 'doctrine') {
                    self::command($backend, ['symsvel:setup:database', '--no-interaction'], null, 'Migrations');
                } else {
                    $upload = $_FILES['dump_sql'] ?? null;
                    if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                        || !is_uploaded_file((string) ($upload['tmp_name'] ?? ''))
                        || strtolower((string) pathinfo((string) ($upload['name'] ?? ''), PATHINFO_EXTENSION)) !== 'sql') {
                        throw new SetupFormError('dump_sql', ['dump_sql']);
                    }
                    $databaseUrl = self::configuredDatabase($backend);
                    (new ProductionDumpImporter())->import($backend, $databaseUrl, (string) $upload['tmp_name']);
                    (new SetupState())->transition($workspace, SetupState::RUNNING, SetupState::DATABASE_READY);
                }
            }
            if ($action === 'doctrine') {
                self::provision($backend);
            }
            self::command($backend, ['symsvel:admins:bootstrap:verify', '--no-interaction'], null, 'Administrator verification');
            $cd = new ProductionBackendCdConfiguration();
            $backendMessage = $cd->configure($backend, $token);
            $interfaceMessages = $cd->configureInterfaces($backend, $repositories, $deploymentPaths, $token);
            $messages = [$backendMessage, ...$interfaceMessages, ...(new ProductionCdDispatcher())->dispatchRequired($repositories, $token)];
            (new SetupState())->transition($workspace, SetupState::DATABASE_READY, SetupState::COMPLETED);
            @unlink($workspace.'/.symsvel/setup-error.log');
            // Remove the native setup code only from this deployed production checkout.
            // The persistent completed state also prevents reopening after a future git pull.
            if (is_file(__FILE__) && !@unlink(__FILE__)) {
                $messages[] = 'Unable to remove Setup bootstrap: access is locked by setup.json; check permissions.';
            }
            $body = '<p>Backend initialisé. Le Setup est fermé sur ce serveur.</p><h2>Déploiement des interfaces</h2>';
            foreach ($messages as $message) {
                $body .= '<p>'.self::esc($message).'</p>';
            }
            $body .= '<p>Le déclenchement GitHub ne prouve pas encore la réussite de la publication.</p>';
            self::page('Installation production terminée', $body);
        }
        if (!in_array($action, ['provision', 'complete'], true)) {
            self::abort(400, 'Action invalide.');
        }
        SetupForm::check('setup.documents.writer_handoff', [],
            static fn () => DocumentStorageSetup::assertLocalWriter($backend, DocumentStorageSetup::localWriterUid()));
        if ($action === 'provision') {
            self::validateAdministrator();
            self::provision($backend);
        }
        self::command($backend, ['symsvel:setup:complete', '--no-interaction'], null, 'Setup finalization');
        self::page('Installation terminée', '<p>SymSvel est installé. Vous pouvez ouvrir le Back-office.</p>');
    }

    private static function configuredDatabase(string $backend): string
    {
        $env = (string) file_get_contents($backend.'/.env.local');
        if (preg_match('/^DATABASE_URL=(.+)$/m', $env, $match) !== 1) {
            throw new \RuntimeException('Missing DATABASE_URL.');
        }
        $url = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        if (!is_string($url)) {
            throw new \RuntimeException('Invalid DATABASE_URL.');
        }
        return $url;
    }

    private static function validateAdministrator(): void
    {
        $email = trim(SetupForm::submitted($_POST, 'admin_email'));
        $password = SetupForm::submitted($_POST, 'admin_password');
        if (!hash_equals($password, SetupForm::submitted($_POST, 'admin_password_confirmation'))) {
            throw new SetupFormError('password_confirmation', ['admin_password', 'admin_password_confirmation']);
        }
        (new PendingAdministrator())->validate($email, $password);
    }

    private static function provision(string $backend): void
    {
        $email = trim(SetupForm::submitted($_POST, 'admin_email'));
        $password = SetupForm::submitted($_POST, 'admin_password');
        $accepted = (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'fr');
        $language = strtolower(explode('-', explode(',', str_replace('_', '-', $accepted))[0])[0]);
        if (preg_match('/^[a-z]{2,4}$/D', $language) !== 1) {
            $language = 'fr';
        }
        self::command($backend, ['symsvel:languages:bootstrap:stdin', '--no-interaction'],
            json_encode(['language' => $language], JSON_THROW_ON_ERROR), 'Language initialization');
        self::command($backend, ['symsvel:admins:bootstrap:stdin', '--no-interaction'],
            json_encode(['email' => $email, 'password' => $password, 'language' => $language], JSON_THROW_ON_ERROR),
            'Administrator creation');
    }

    private static function command(string $backend, array $args, ?string $stdin, string $label): void
    {
        if (!class_exists(PhpCliExecutableResolver::class)) {
            throw new \RuntimeException('Tooling version incompatible with Setup. Update Tooling on the project channel.');
        }
        $php = PhpCliExecutableResolver::resolve();
        // Child commands can print more than a pipe buffer. A private temporary
        // output file avoids blocking FPM while we wait for their completion.
        $log = tempnam(sys_get_temp_dir(), 'symsvel-setup-command-');
        if ($log === false) {
            throw new \RuntimeException($label.': command output unavailable.');
        }
        try {
            $process = proc_open(array_merge([$php, 'bin/console'], $args),
                [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['redirect', 1]], $pipes, $backend);
            if (!is_resource($process)) {
                throw new \RuntimeException($label.': command unavailable.');
            }
            if ($stdin !== null) {
                fwrite($pipes[0], $stdin);
            }
            fclose($pipes[0]);
            $exit = proc_close($process);
            if ($exit !== 0) {
                self::recordCommandFailure($backend, $args, $exit, $log, $stdin);
                throw new \RuntimeException($label.' failed. Check the private .symsvel/setup-error.log, then resume Setup.');
            }
        } finally {
            @unlink($log);
        }
    }

    private static function recordCommandFailure(string $backend, array $args, int $exit, string $output, ?string $stdin): void
    {
        $directory = dirname($backend).'/.symsvel';
        $temporary = tempnam($directory, '.setup-error-');
        if ($temporary === false) {
            error_log('SymSvel: unable to create private setup diagnostic.');
            return;
        }
        try {
            if (dirname($temporary) !== $directory || !chmod($temporary, 0600)) {
                return;
            }
            $details = (string) file_get_contents($output, false, null, 0, 65536);
            // Do not retain output from commands receiving administrator credentials.
            if ($stdin !== null) {
                $details = '[Diagnostic omitted for credential-bearing command]';
            } else {
                // Remove connection URLs and entire lines containing sensitive fields.
                $details = preg_replace('~[a-z][a-z0-9+.-]*://[^\s]+~i', '[URL redacted]', $details) ?? '';
                $details = preg_replace('~^.*(?:password|passwd|secret|token|DATABASE_URL|authorization|credential|mot de passe).*$~im', '[Sensitive line redacted]', $details) ?? '';
            }
            $message = gmdate('c').' '.($args[0] ?? 'console').' exit='.$exit."\n".$details."\n";
            if (file_put_contents($temporary, $message) === false
                || !rename($temporary, $directory.'/setup-error.log')) {
                error_log('SymSvel: unable to publish private setup diagnostic.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function configurationPage(string $backend, bool $production, array $values = [], ?SetupFormError $error = null): void
    {
        $input = static fn (string $label, string $key, string $default, bool $required, string $type = 'text', string $extra = ''): string =>
            self::input($label, $key, $default, $required, $type, $extra, $values, $error);
        $csrf = self::esc((string) $_SESSION['symsvel_setup_csrf']);
        $scheme = $production ? 'https' : 'http';
        $domainPlaceholder = $production ? 'exemple.fr' : 'xt.localhost';
        $body = self::formNotice($error).'<p>Phase 1/2 : configurez votre projet et sa base de données.</p>'
            .'<form method="post" novalidate><input type="hidden" name="_token" value="'.$csrf.'">'
            .$input('Nom du projet', 'project_name', '', true)
            .$input('Domaine du projet (sans protocole)', 'local_domain', $domainPlaceholder, true);
        $body .= '<fieldset><legend>Origines HTTP réelles des composants</legend><p>Les URL définissent les CORS, pas les dossiers.</p>';
        $domain = strtolower(trim(SetupForm::displayValue($values, 'local_domain', $domainPlaceholder)));
        foreach (['back' => 'Back (API)', 'bo' => 'Back-office', 'app' => 'Application', 'front' => 'Front public'] as $scope => $label) {
            $key = 'origin_'.$scope;
            $suggested = $domain === '' ? '' : $scheme.'://'.($scope === 'front' ? 'www' : $scope).'.'.$domain;
            // Keep a submitted customization (including an explicitly empty
            // optional origin) but do not freeze an unchanged suggestion.
            $manual = array_key_exists($key, $values)
                && SetupForm::displayValue($values, $key, '') !== $suggested;
            $body .= $input($label, $key, $suggested, in_array($scope, ['back', 'bo'], true), 'url',
                ' data-origin-scope="'.$scope.'"'.($manual ? ' data-manual="1"' : ''));
        }
        $body .= '</fieldset>';
        if (DocumentStorageSetup::available()) {
            $body .= '<fieldset><legend>'.self::esc(DocumentStorageSetup::text('setup.documents.title')).'</legend>'
                .$input(DocumentStorageSetup::text('setup.documents.public_url'), 'storage_public_url', '', false, 'url')
                .'<p>'.self::esc(DocumentStorageSetup::text('setup.documents.help')).'</p>';
            if (!$production && ($uid = DocumentStorageSetup::qualifiedLocalWriterUid()) !== null) {
                $name = function_exists('posix_getpwuid') ? (posix_getpwuid($uid)['name'] ?? '') : '';
                $body .= '<p>'.self::esc(strtr(DocumentStorageSetup::text('setup.documents.writer_selected'), [
                    '%account%' => $name, '%uid%' => (string) $uid,
                ])).'</p>';
            }
            $body .= '</fieldset>';
        }
        $body .= '<fieldset><legend>Base de données</legend>'
            .'<label for="db_driver">SGBD</label><select id="db_driver" name="db_driver"'.self::errorAttributes('db_driver', $error).'>';
        $driver = SetupForm::displayValue($values, 'db_driver', 'postgresql');
        foreach (['postgresql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB', 'sqlite' => 'SQLite'] as $key => $label) {
            $body .= '<option value="'.$key.'"'.($driver === $key ? ' selected' : '').'>'.$label.'</option>';
        }
        $body .= '</select>'.self::fieldNotice('db_driver', $error)
            .'<div id="server_fields">'
            .$input('Hôte', 'db_host', '127.0.0.1', true)
            .$input('Port', 'db_port', '5432', true)
            .$input('Base', 'db_name', '', true)
            .$input('Utilisateur', 'db_user', '', true)
            .$input('Mot de passe BDD (facultatif)', 'db_password', '', false, 'password')
            .'</div><div id="sqlite_fields" hidden>'
            .$input('Fichier SQLite relatif au backend', 'db_sqlite_path', 'var/app.sqlite', false)
            .'</div></fieldset>';
        if ($production) {
            $body .= '<fieldset><legend>Dépôts GitHub du projet</legend>';
            $config = new ProductionSetupConfig();
            $suggested = $config->suggestions($backend);
            foreach (['bo' => 'Back-office', 'app' => 'Application', 'front' => 'Front public'] as $scope => $label) {
                $body .= $input($label, 'repo_'.$scope, (string) $suggested[$scope], $scope === 'bo', 'url');
            }
            $body .= '</fieldset><fieldset><legend>Publication des interfaces Svelte</legend>';
            $separate = SetupForm::displayValue($values, 'separate_interfaces', '0') === '1';
            $defaults = $config->suggestedDeploymentPaths($backend);
            $body .= '<label><input type="checkbox" id="separate_interfaces" name="separate_interfaces" value="1"'
                .($separate ? ' checked' : '').self::errorAttributes('separate_interfaces', $error).'> '
                .'Les interfaces Svelte sont hébergées sur un espace différent du backend</label>'
                .self::fieldNotice('separate_interfaces', $error)
                .'<p>Chaque répertoire doit être dédié aux fichiers statiques : le CD supprime les fichiers obsolètes. Vérifiez les chemins avant de continuer.</p>';
            foreach (['bo' => 'Back-office', 'app' => 'Application', 'front' => 'Front public'] as $scope => $label) {
                $active = trim(SetupForm::displayValue($values, 'repo_'.$scope, $suggested[$scope])) !== '';
                $body .= '<div data-deploy-scope="'.$scope.'"'.($active ? '' : ' hidden').'>'
                    .'<p data-default-path'.($separate ? ' hidden' : '').'>'.self::esc($label.' : '.$defaults[$scope]).'</p>'
                    .'<div data-custom-path'.($separate ? '' : ' hidden').'>'
                    .$input($label.' — chemin absolu de publication', 'deploy_path_'.$scope, $defaults[$scope], true, 'text',
                        $separate && $active ? '' : ' disabled')
                    .'</div></div>';
            }
            $body .= '</fieldset>';
        }
        $body .= '<button type="submit">Continuer</button></form>';
        $body .= '<script>(()=>{const d=document.getElementById("local_domain"),driver=document.getElementById("db_driver"),ports=document.getElementById("db_port");'
            .'const origins=document.querySelectorAll("[data-origin-scope]");'
            .'function suggested(i){const base=d.value.trim().toLowerCase(),scope=i.dataset.originScope;'
            .'return base?"'.$scheme.'://"+(scope==="front"?"www":scope)+"."+base:""}'
            .'origins.forEach(i=>i.addEventListener("input",()=>{'
            .'if(i.value===suggested(i)){delete i.dataset.manual}else{i.dataset.manual="1"}}));'
            .'function suggest(){origins.forEach(i=>{if(!i.dataset.manual)i.value=suggested(i)})}'
            .'d.addEventListener("input",suggest);d.addEventListener("change",suggest);suggest();'
            .'function db(resetPort){const sqlite=driver.value==="sqlite";document.getElementById("server_fields").hidden=sqlite;'
            .'document.getElementById("sqlite_fields").hidden=!sqlite;'
            .'document.querySelectorAll("#server_fields input").forEach(i=>i.disabled=sqlite);'
            .'document.querySelectorAll("#sqlite_fields input").forEach(i=>i.disabled=!sqlite);'
            .'if(resetPort)ports.value=driver.value==="postgresql"?"5432":"3306"}'
            .'driver.addEventListener("change",()=>db(true));db(false);'
            .'const separate=document.getElementById("separate_interfaces");if(separate){const rows=document.querySelectorAll("[data-deploy-scope]");'
            .'function deployment(){rows.forEach(row=>{const repo=document.getElementById("repo_"+row.dataset.deployScope),active=repo.value.trim()!=="";'
            .'row.hidden=!active;row.querySelector("[data-default-path]").hidden=separate.checked;'
            .'row.querySelector("[data-custom-path]").hidden=!separate.checked;row.querySelector("input").disabled=!active||!separate.checked})}'
            .'separate.addEventListener("change",deployment);rows.forEach(row=>document.getElementById("repo_"+row.dataset.deployScope).addEventListener("input",deployment));deployment()}'
            .'})();</script>';
        self::page('Installation SymSvel', $body, $error === null ? 200 : 422);
    }

    private static function administratorPage(bool $production, string $status, string $backend, array $values = [], ?SetupFormError $error = null): void
    {
        $csrf = self::esc((string) $_SESSION['symsvel_setup_csrf']);
        $action = SetupForm::displayValue($values, 'setup_action', $production ? 'doctrine' : 'provision');
        if (!$production && $error === null) {
            try {
                DocumentStorageSetup::assertLocalWriter($backend, DocumentStorageSetup::localWriterUid());
            } catch (\InvalidArgumentException $writerError) {
                $error = new SetupFormError('setup.documents.writer_handoff', [], $writerError);
            }
        }
        $primaryError = $action === 'complete' ? null : $error;
        $input = static fn (string $label, string $key, string $default, bool $required, string $type = 'text', string $extra = ''): string =>
            self::input($label, $key, $default, $required, $type, $extra, $values, $primaryError);
        $body = self::formNotice($error).'<p>Phase 2/2 : finalisation de l’installation.</p>';
        $body .= '<form method="post" novalidate enctype="multipart/form-data"><input type="hidden" name="_token" value="'.$csrf.'">';
        if ($production) {
            $body .= '<fieldset><legend>Initialisation BDD</legend>'
                .'<label><input type="radio" name="setup_action" value="doctrine"'.($action !== 'dump' ? ' checked' : '').'>Migrations Doctrine et premier administrateur</label>'
                .'<label><input type="radio" name="setup_action" value="dump"'.($action === 'dump' ? ' checked' : '').'>Importer un dump SQL avec administrateur existant</label>'
                .'</fieldset>';
        } else {
            $body .= '<input type="hidden" name="setup_action" value="provision">';
        }
        $body .= '<div id="admin_fields">'
            .$input('E-mail administrateur', 'admin_email', '', false, 'email')
            .$input('Mot de passe administrateur', 'admin_password', '', false, 'password', ' autocomplete="new-password" maxlength="1024" aria-describedby="setup-password-feedback"')
            .self::passwordFeedback()
            .$input('Confirmer le mot de passe', 'admin_password_confirmation', '', false, 'password', ' autocomplete="new-password" maxlength="1024"')
            .'</div>';
        if ($production) {
            $body .= '<div id="dump_fields" hidden><label for="dump_sql">Dump SQL texte</label><input id="dump_sql" type="file" name="dump_sql" accept=".sql" disabled'.self::errorAttributes('dump_sql', $primaryError).'>'.self::fieldNotice('dump_sql', $primaryError).'</div>'
                .'<fieldset><legend>CD GitHub</legend>'
                .$input('PAT temporaire Variables:write (Back et interfaces) et Actions:write (interfaces), non conservé', 'github_token', '', false, 'password')
                .'<p>Les variables CD du dépôt Back seront configurées automatiquement ; les CD deploy.yml des dépôts BO, App et Front seront déclenchées sur main. Sans PAT et sans interface configurée, configurez le CD Back manuellement.</p></fieldset>';
        }
        $body .= '<button type="submit">Finaliser</button></form>';
        if ($status === SetupState::DATABASE_READY) {
            $body .= '<form method="post" novalidate><input type="hidden" name="_token" value="'.$csrf.'">'
                .'<input type="hidden" name="setup_action" value="complete">';
            if ($production) {
                $body .= self::input('PAT Variables:write (Back et interfaces) et Actions:write (interfaces) pour reprendre', 'github_token', '', false, 'password', '', [], $action === 'complete' ? $error : null, 'complete_github_token');
            }
            $body .= '<button type="submit">Reprendre la finalisation sans réinitialiser la base</button></form>';
        }
        if ($production) {
            $body .= '<script>(()=>{const radios=document.querySelectorAll("input[name=setup_action]");'
                .'function show(){const dump=document.querySelector("input[name=setup_action]:checked").value==="dump";'
                .'document.getElementById("admin_fields").hidden=dump;document.getElementById("dump_fields").hidden=!dump;'
                .'document.querySelectorAll("#dump_fields input").forEach(i=>i.disabled=!dump);'
                .'document.querySelectorAll("#admin_fields input").forEach(i=>i.disabled=dump)}'
                .'radios.forEach(i=>i.addEventListener("change",show));show()})();</script>';
        }
        self::page('Initialisation du projet', $body, $values !== [] && $error !== null ? 422 : 200);
    }

    private static function passwordFeedback(): string
    {
        return <<<'HTML'
<div id="setup-password-feedback" class="password-feedback">
    <ul>
        <li data-rule="length"><span class="rule-mark" aria-label="Non satisfait">✕</span> 12 caractères minimum</li>
        <li data-rule="upper"><span class="rule-mark" aria-label="Non satisfait">✕</span> Une majuscule</li>
        <li data-rule="lower"><span class="rule-mark" aria-label="Non satisfait">✕</span> Une minuscule</li>
        <li data-rule="digit"><span class="rule-mark" aria-label="Non satisfait">✕</span> Un chiffre</li>
        <li data-rule="symbol"><span class="rule-mark" aria-label="Non satisfait">✕</span> Un caractère spécial</li>
    </ul>
    <p>Force du mot de passe : <strong id="setup-strength-label">Non renseigné</strong></p>
    <div id="setup-strength" class="password-strength" role="meter" aria-label="Force du mot de passe" aria-valuemin="0" aria-valuemax="4" aria-valuenow="0" aria-valuetext="Non renseigné"><span></span><span></span><span></span><span></span></div>
</div>
<script>(() => {
    const input = document.getElementById('admin_password');
    const feedback = document.getElementById('setup-password-feedback');
    const meter = document.getElementById('setup-strength');
    const labels = ['Non renseigné', 'Faible', 'Moyen', 'Bon', 'Fort'];
    function update() {
        const password = input.value;
        const length = Array.from(password).length;
        const rules = {length: length >= 12, upper: /\p{Lu}/u.test(password),
            lower: /\p{Ll}/u.test(password), digit: /\p{Nd}/u.test(password),
            symbol: /[\p{P}\p{S}]/u.test(password)};
        for (const row of feedback.querySelectorAll('[data-rule]')) {
            const met = rules[row.dataset.rule];
            row.classList.toggle('met', met);
            const mark = row.querySelector('.rule-mark');
            mark.textContent = met ? '✓' : '✕';
            mark.setAttribute('aria-label', met ? 'Satisfait' : 'Non satisfait');
        }
        const classes = [rules.upper, rules.lower, rules.digit, rules.symbol].filter(Boolean).length;
        const valid = rules.length && classes === 4 && new TextEncoder().encode(password).length <= 1024 && !password.includes('\0') && !/[\uD800-\uDFFF]/u.test(password);
        const score = password.length === 0 ? 0 : Math.max(1, Math.min(valid ? 4 : 3, Number(rules.length) + Number(length >= 16) + Number(classes >= 2) + Number(classes >= 3)));
        meter.dataset.score = String(score);
        meter.setAttribute('aria-valuenow', String(score));
        meter.setAttribute('aria-valuetext', labels[score]);
        document.getElementById('setup-strength-label').textContent = labels[score];
        Array.from(meter.children).forEach((segment, index) => segment.classList.toggle('filled', index < score));
    }
    input.addEventListener('input', update);
    window.addEventListener('pageshow', update);
    update();
})();</script>
HTML;
    }

    private static function formNotice(?SetupFormError $error): string
    {
        if ($error === null) {
            return '';
        }
        return '<div class="form-errors" role="alert"><strong>'.self::esc(SetupForm::text('summary')).'</strong>'
            .'<p>'.self::esc(SetupForm::text($error->messageKey)).'</p>'
            .'<p>'.self::esc(SetupForm::text('secrets_retry')).'</p></div>';
    }

    private static function errorAttributes(string $key, ?SetupFormError $error, ?string $id = null): string
    {
        return $error !== null && in_array($key, $error->fields, true)
            ? ' aria-invalid="true" aria-describedby="'.self::esc(($id ?? $key).'-error').'"'
            : '';
    }

    private static function fieldNotice(string $key, ?SetupFormError $error, ?string $id = null): string
    {
        return $error !== null && in_array($key, $error->fields, true)
            ? '<p class="field-error" id="'.self::esc(($id ?? $key).'-error').'">'.self::esc(SetupForm::text($error->messageKey)).'</p>'
            : '';
    }

    private static function input(string $label, string $key, string $value, bool $required,
        string $type = 'text', string $extra = '', array $values = [], ?SetupFormError $error = null, ?string $id = null): string
    {
        $id ??= $key;
        $value = SetupForm::displayValue($values, $key, $value, $type);
        $attributes = self::errorAttributes($key, $error, $id);
        if ($attributes !== '' && preg_match('/ aria-describedby="([^"]+)"/', $extra, $matches)) {
            $extra = str_replace($matches[0], '', $extra);
            $attributes = str_replace('aria-describedby="', 'aria-describedby="'.$matches[1].' ', $attributes);
        }
        return '<label for="'.self::esc($id).'">'.self::esc($label).'</label>'
            .'<input id="'.self::esc($id).'" name="'.self::esc($key).'" type="'.self::esc($type).'"'
            .' value="'.self::esc($value).'"'.($required ? ' required' : '').$extra.$attributes.'>'
            .self::fieldNotice($key, $error, $id);
    }

    private static function page(string $title, string $body, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.self::esc($title).'</title>'
            .'<style>body{font:16px system-ui;background:#f7f8fa;color:#1e2831;margin:0;padding:2rem}'
            .'main{max-width:46rem;margin:0 auto;background:#fff;border-radius:14px;padding:2rem;box-shadow:0 1px 10px #0001}'
            .'h1{margin-top:0}fieldset{border:1px solid #ccd5dc;border-radius:8px;margin:1.5rem 0;padding:1rem}'
            .'label{display:block;margin-top:1rem}input:not([type=radio]):not([type=checkbox]):not([type=file]),select{display:block;box-sizing:border-box;width:100%;padding:.65rem;margin-top:.3rem}'
            .'button{background:#225c99;color:white;border:0;border-radius:6px;padding:.8rem 1.3rem;cursor:pointer}'
            .'.password-feedback{font-size:.875rem;margin-top:.75rem}.password-feedback ul{list-style:none;padding:0;margin:.5rem 0}.password-feedback li{color:#b42318;margin:.3rem 0}.password-feedback li.met{color:#16734a}.rule-mark{display:inline-block;width:1.3em}.password-strength{display:flex;gap:.3rem}.password-strength span{height:.4rem;flex:1;background:#dbe2e7;border-radius:.2rem}.password-strength[data-score="1"] .filled{background:#b42318}.password-strength[data-score="2"] .filled{background:#a15c00}.password-strength[data-score="3"] .filled{background:#527c35}.password-strength[data-score="4"] .filled{background:#16734a}'
            .'.form-errors{border:1px solid #b42318;border-radius:8px;background:#fff2f0;padding:1rem;margin:1rem 0;color:#8f2018}.form-errors p{margin:.5rem 0 0}.field-error{font-size:.875rem;color:#b42318;margin:.35rem 0}[aria-invalid="true"]{border:2px solid #b42318;background:#fff7f6}'
            .'[hidden]{display:none!important}</style></head><body><main><h1>'.self::esc($title).'</h1>'.$body.'</main></body></html>';
        exit;
    }

    private static function safeMessage(\Throwable $exception): string
    {
        if ($exception instanceof \InvalidArgumentException) {
            return $exception->getMessage();
        }
        if ($exception instanceof \RuntimeException) {
            $message = $exception->getMessage();
            // Existing setup helpers use human-readable errors; avoid echoing DSNs or passwords.
            if (!preg_match('~(://|password|token|secret|postgresql://|mysql://)~i', $message)) {
                return $message;
            }
        }
        return 'Erreur de configuration ou de permissions. Consultez les journaux du serveur.';
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function redirect(string $url): never
    {
        header('Location: '.$url, true, 303);
        exit;
    }

    private static function abort(int $code, string $message): never
    {
        self::page('Setup SymSvel', '<p>'.self::esc($message).'</p>', $code);
    }
}
