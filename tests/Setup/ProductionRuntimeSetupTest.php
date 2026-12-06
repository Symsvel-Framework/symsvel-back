<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\StandaloneSetup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use SymSvel\Tooling\Installation\ProductionRuntimePermissions;

final class ProductionRuntimeSetupTest extends TestCase
{
    private string $root;
    private string $backend;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        if (!class_exists(ProductionRuntimePermissions::class)) {
            self::markTestSkipped('Requires the current Tooling runtime permission contract.');
        }
        $this->root = sys_get_temp_dir().'/symsvel-runtime-setup-'.bin2hex(random_bytes(8));
        $this->backend = $this->root.'/backend';
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir([$this->backend.'/scripts', $this->backend.'/vendor/composer', $this->backend.'/config/routes']);
        $source = dirname(__DIR__, 2);
        $this->filesystem->copy($source.'/scripts/symsvel-module-precache.php', $this->backend.'/scripts/symsvel-module-precache.php');
        $this->filesystem->dumpFile($this->backend.'/vendor/autoload.php', '<?php require '.var_export($source.'/vendor/autoload.php', true).';');
        $this->filesystem->dumpFile($this->backend.'/vendor/composer/installed.json', '{"packages":[]}');
    }

    protected function tearDown(): void
    {
        if (isset($this->filesystem, $this->root)) {
            $this->filesystem->remove($this->root);
        }
    }

    private function precache(array $arguments = [], array $environment = []): Process
    {
        $process = new Process([PHP_BINARY, $this->backend.'/scripts/symsvel-module-precache.php', ...$arguments], $this->backend,
            array_replace(['SYMSVEL_PRODUCTION_HTTP_USER' => false], $environment));
        $process->run();
        return $process;
    }

    public function testFreshClonePreparesRootsBeforeCacheCompilation(): void
    {
        $result = $this->precache();
        self::assertTrue($result->isSuccessful(), $result->getErrorOutput());
        foreach (['cache', 'log'] as $name) {
            self::assertDirectoryExists($this->backend.'/var/'.$name);
            self::assertSame([], iterator_to_array(new \FilesystemIterator($this->backend.'/var/'.$name)));
        }
        self::assertFileExists($this->backend.'/.symsvel/bundles.php');
    }

    public function testEstablishedRuntimeNeverReprovisionsAccounts(): void
    {
        $this->filesystem->dumpFile($this->root.'/.symsvel/setup.json', '{"schema":1,"status":"completed"}');
        $this->filesystem->dumpFile($this->backend.'/var/cache/prod/stale.php', 'stale');
        $this->filesystem->dumpFile($this->backend.'/var/log/prod.log', 'retained');
        $result = $this->precache([], ['SYMSVEL_PRODUCTION_HTTP_USER' => '!invalid']);
        self::assertTrue($result->isSuccessful(), $result->getErrorOutput());
        self::assertDirectoryExists($this->backend.'/var/cache');
        self::assertSame([], iterator_to_array(new \FilesystemIterator($this->backend.'/var/cache')));
        self::assertSame('retained', file_get_contents($this->backend.'/var/log/prod.log'));
    }

    public function testProductionMetadataAndCacheOnlyDoNotPrepareRoots(): void
    {
        foreach (['--production-metadata', '--cache-only'] as $mode) {
            $result = $this->precache([$mode], ['SYMSVEL_PRODUCTION_HTTP_USER' => '!invalid']);
            self::assertTrue($result->isSuccessful(), $result->getErrorOutput());
            self::assertDirectoryDoesNotExist($this->backend.'/var/cache');
            self::assertDirectoryDoesNotExist($this->backend.'/var/log');
        }
    }

    public function testHttpSetupProbeRejectsMissingRuntimeBeforePublishingSetupState(): void
    {
        $source = dirname(__DIR__, 2);
        $code = 'require '.var_export($source.'/vendor/autoload.php', true).';'
            .'$_SERVER["REQUEST_METHOD"]="GET"; $_SERVER["HTTP_ACCEPT_LANGUAGE"]="en";'
            .'register_shutdown_function(static function (): void { echo "\nSTATUS=".http_response_code(); });'
            .'\App\Setup\StandaloneSetup::handle($argv[1], "/prod_settings");';
        $process = new Process([PHP_BINARY, '-r', $code, $this->backend], $this->backend);
        $process->mustRun();
        self::assertStringContainsString('STATUS=503', $process->getOutput());
        self::assertStringContainsString(ProductionRuntimePermissions::text('runtime_permissions.probe_failed', 'en'), $process->getOutput());
        self::assertFileDoesNotExist($this->root.'/.symsvel/setup.json');
        self::assertDirectoryDoesNotExist($this->backend.'/var');
    }

    public function testSetupAdapterUsesNativeProbeAndTranslations(): void
    {
        $method = new \ReflectionMethod(StandaloneSetup::class, 'qualifyProductionRuntime');
        $this->filesystem->mkdir([$this->backend.'/var/cache', $this->backend.'/var/log']);
        $method->invoke(null, $this->backend);
        $this->filesystem->remove($this->backend.'/var/cache');
        $previous = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
        try {
            foreach (['fr', 'en', 'de'] as $locale) {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $locale;
                try {
                    $method->invoke(null, $this->backend);
                    self::fail('Missing cache must not pass Setup qualification.');
                } catch (\RuntimeException $error) {
                    self::assertSame(ProductionRuntimePermissions::text('runtime_permissions.probe_failed', $locale), $error->getMessage());
                }
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            } else {
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $previous;
            }
        }
    }
}
