<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\SetupForm;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

final class SetupFormValidationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/symsvel-form-'.bin2hex(random_bytes(8));
        // Model the runtime anchors created by the native Composer precache hook.
        mkdir($this->root.'/backend/var/cache', 0700, true);
        mkdir($this->root.'/backend/var/log', 0700);
        mkdir($this->root.'/.symsvel', 0700);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function submit(string $path, string $status, array $values, string $locale = 'fr'): string
    {
        $state = json_encode(['schema' => 1, 'status' => $status], JSON_THROW_ON_ERROR);
        file_put_contents($this->root.'/.symsvel/setup.json', $state);
        if (str_starts_with($path, '/prod_settings')) {
            file_put_contents($this->root.'/.symsvel/production.json', json_encode([
                'schema' => 1, 'repositories' => ['bo' => 'https://github.com/example/bo', 'app' => '', 'front' => ''],
                'deployment_paths' => ['bo' => '/srv/qualification/bo'],
            ], JSON_THROW_ON_ERROR));
            if ($status === 'pending') {
                unlink($this->root.'/.symsvel/production.json');
            }
        }
        $script = <<<'PHP'
require $argv[1];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $argv[5];
session_save_path(dirname($argv[2]));
session_start();
$_SESSION['symsvel_setup_csrf'] = 'test-token';
$_POST = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
$_POST['_token'] = 'test-token';
register_shutdown_function(static function (): void { echo '<!-- status:'.http_response_code().' -->'; });
\App\Setup\StandaloneSetup::handle($argv[2], $argv[3]);
PHP;
        $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php',
            $this->root.'/backend', $path, json_encode($values, JSON_THROW_ON_ERROR), $locale]);
        $process->mustRun();
        self::assertSame($state, file_get_contents($this->root.'/.symsvel/setup.json'));
        self::assertFileDoesNotExist($this->root.'/backend/.env.local');
        self::assertDirectoryDoesNotExist($this->root.'/storage');
        foreach (['cache', 'log'] as $name) {
            self::assertSame([], iterator_to_array(new \FilesystemIterator($this->root.'/backend/var/'.$name)));
        }
        $body = $process->getOutput();
        self::assertStringContainsString('<!-- status:422 -->', $body);
        self::assertStringContainsString('class="form-errors" role="alert"', $body);
        return $body;
    }

    private function assertInvalidField(string $field, string $body): void
    {
        self::assertMatchesRegularExpression('/<(?:input|select) id="'.preg_quote($field, '/').'"[^>]*aria-invalid="true"/', $body);
        self::assertStringContainsString('id="'.$field.'-error"', $body);
    }

    public function testBothConfigurationRoutesPreserveCustomOriginsAndPortWithoutReflectingPassword(): void
    {
        foreach (['/setup', '/prod_settings'] as $path) {
            $values = [
                'project_name' => 'Demo & CT', 'local_domain' => 'example.test',
                'origin_back' => 'https://api.example.test', 'origin_bo' => 'https://bo.example.test',
                'origin_app' => '', 'origin_front' => 'https://www.example.test/path',
                'db_driver' => 'mysql', 'db_host' => 'db.example.test', 'db_port' => '3307',
                'db_name' => 'sample', 'db_user' => 'developer', 'db_password' => 'TEST-DB-PASSWORD-SECRET',
                'repo_bo' => 'https://github.com/example/bo', 'repo_app' => '', 'repo_front' => '',
            ];
            $body = $this->submit($path, 'pending', $values);
            $this->assertInvalidField('origin_front', $body);
            self::assertStringContainsString('value="Demo &amp; CT"', $body);
            self::assertStringContainsString('value="https://www.example.test/path"', $body);
            self::assertStringContainsString('value="3307"', $body);
            self::assertStringContainsString('value="mysql" selected', $body);
            self::assertStringContainsString('data-origin-scope="app" data-manual="1"', $body);
            $scheme = $path === '/setup' ? 'http' : 'https';
            $values['origin_bo'] = $scheme.'://bo.example.test';
            $retry = $this->submit($path, 'pending', $values);
            self::assertStringContainsString('data-origin-scope="bo"', $retry);
            self::assertStringNotContainsString('data-origin-scope="bo" data-manual="1"', $retry);
            self::assertStringContainsString('data-origin-scope="back" data-manual="1"', $retry);
            self::assertStringContainsString('data-origin-scope="front" data-manual="1"', $retry);
            self::assertStringContainsString('db(false)', $body);
            self::assertStringNotContainsString('TEST-DB-PASSWORD-SECRET', $body);
            self::assertStringNotContainsString('Installation interrompue', $body);
        }
    }

    public function testInvalidDatabasePortAndProductionRepositoryAreMarkedPrecisely(): void
    {
        $values = [
            'project_name' => 'Demo', 'local_domain' => 'example.test', 'origin_back' => 'https://api.example.test',
            'origin_bo' => 'https://bo.example.test', 'db_driver' => 'mysql', 'db_host' => 'localhost',
            'db_port' => '70000', 'db_name' => 'sample', 'db_user' => 'developer',
        ];
        $this->assertInvalidField('db_port', $this->submit('/setup', 'pending', $values, 'en'));
        $values['repo_bo'] = 'https://github.com/example/bo';
        $values['repo_front'] = 'https://example.test/not-github';
        $this->assertInvalidField('repo_front', $this->submit('/prod_settings', 'pending', $values));
    }

    public function testBothAdministratorRoutesRejectMismatchedPasswordsBeforeAnyMutation(): void
    {
        foreach (['/setup/admin' => 'database_ready', '/prod_settings/admin' => 'running'] as $path => $status) {
            $body = $this->submit($path, $status, [
                'setup_action' => $path === '/setup/admin' ? 'provision' : 'doctrine',
                'admin_email' => 'developer@example.test', 'admin_password' => 'TEST-ADMIN-SECRET-1!',
                'admin_password_confirmation' => 'TEST-ADMIN-SECRET-2!', 'github_token' => 'TEST-PAT-SECRET',
            ]);
            $this->assertInvalidField('admin_password', $body);
            $this->assertInvalidField('admin_password_confirmation', $body);
            self::assertStringContainsString('value="developer@example.test"', $body);
            foreach (['TEST-ADMIN-SECRET-1!', 'TEST-ADMIN-SECRET-2!', 'TEST-PAT-SECRET'] as $secret) {
                self::assertStringNotContainsString($secret, $body);
            }
        }
    }

    public function testProductionDumpAndResumeKeepTheirOwnErrorTarget(): void
    {
        $body = $this->submit('/prod_settings/admin', 'running', [
            'setup_action' => 'dump', 'github_token' => 'TEST-PAT-SECRET',
        ]);
        $this->assertInvalidField('dump_sql', $body);
        self::assertStringContainsString('value="dump" checked', $body);
        self::assertStringNotContainsString('TEST-PAT-SECRET', $body);
        $body = $this->submit('/prod_settings/admin', 'database_ready', ['setup_action' => 'complete']);
        $this->assertInvalidField('complete_github_token', $body);
    }

    public function testNewNativeDictionariesHaveParityAndEnglishFallback(): void
    {
        $directory = dirname(__DIR__, 2).'/translations';
        $en = Yaml::parseFile($directory.'/setup_form.en.yaml');
        $fr = Yaml::parseFile($directory.'/setup_form.fr.yaml');
        self::assertSame(array_keys($en), array_keys($fr));
        foreach ($en as $key => $message) {
            $short = substr($key, strlen('setup.form.'));
            self::assertNotSame('', trim($message));
            self::assertNotSame('', trim($fr[$key]));
            self::assertSame($message, SetupForm::text($short, 'de'));
            self::assertSame($fr[$key], SetupForm::text($short, 'fr'));
        }
    }
}
