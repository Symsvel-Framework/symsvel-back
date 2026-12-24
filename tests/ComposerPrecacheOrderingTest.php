<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class ComposerPrecacheOrderingTest extends TestCase
{
    public function testOwnershipInventoryIsRefreshedBeforeSymfonyCacheClear(): void
    {
        $root = dirname(__DIR__);
        $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (['post-install-cmd', 'post-update-cmd'] as $hook) {
            $scripts = $composer['scripts'][$hook];
            self::assertSame('App\\Composer\\ProductionHttpAccountHook::select', $scripts[0]);
            self::assertSame('@php scripts/symsvel-module-precache.php', $scripts[1]);
            self::assertSame('@auto-scripts', $scripts[2]);
            self::assertContains('@php scripts/symsvel-module-sync.php', $scripts);
        }
        self::assertFileExists($root.'/scripts/symsvel-module-precache.php');
        $precache = (string) file_get_contents($root.'/scripts/symsvel-module-precache.php');
        self::assertStringContainsString('ComposerModuleRouteSynchronizer', $precache);
        self::assertLessThan(
            strpos($precache, 'ComposerModuleBundleMapWriter'),
            strpos($precache, 'ComposerModuleRouteSynchronizer'),
            'Local routes must be checked before Symfony cache compilation and bundle publication.',
        );
    }

    public function testPrecacheRemovesStaleCompiledBundlesWithoutBootingSymfony(): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir().'/symsvel-precache-'.bin2hex(random_bytes(8));
        try {
            $this->prepareIsolatedPrecache($root, $filesystem);
            $stale = $root.'/var/cache/test/App_KernelTestContainer.bundles.php';
            $filesystem->dumpFile($stale, '<?php throw new \RuntimeException("stale bundle cache must not be loaded");');
            $filesystem->dumpFile($root.'/var/cache/prod/old-container.php', '<?php // old service container');
            $filesystem->dumpFile($root.'/var/cache/.stale', 'hidden stale cache');
            $cache = $root.'/var/cache';
            $before = stat($cache);
            self::assertIsArray($before);
            $filesystem->dumpFile($root.'/var/data.sqlite', 'retained database');
            $filesystem->dumpFile($root.'/var/log/test.log', 'retained log');
            $process = new Process([PHP_BINARY, $root.'/scripts/symsvel-module-precache.php'], $root, ['APP_ENV' => 'test', 'APP_DEBUG' => '0']);
            $process->mustRun();
            self::assertDirectoryExists($cache);
            self::assertSame([], iterator_to_array(new \FilesystemIterator($cache, \FilesystemIterator::SKIP_DOTS)));
            self::assertFileDoesNotExist($stale);
            clearstatcache(true, $cache);
            $after = stat($cache);
            self::assertIsArray($after);
            foreach (['dev', 'ino', 'uid', 'gid', 'mode'] as $attribute) {
                self::assertSame($before[$attribute], $after[$attribute], 'Cache root metadata: '.$attribute);
            }
            self::assertSame('retained database', file_get_contents($root.'/var/data.sqlite'));
            self::assertSame('retained log', file_get_contents($root.'/var/log/test.log'));
            self::assertFileExists($root.'/.symsvel/bundles.php');
            self::assertSame([], require $root.'/.symsvel/bundles.php');
            // Repeated cleanup preserves the same empty root.
            $process->mustRun();
            self::assertDirectoryExists($cache);
            self::assertSame([], iterator_to_array(new \FilesystemIterator($cache, \FilesystemIterator::SKIP_DOTS)));
            // Cache-only invalidation never provisions a missing root.
            $filesystem->remove($cache);
            (new Process([PHP_BINARY, $root.'/scripts/symsvel-module-precache.php', '--cache-only'], $root))->mustRun();
            self::assertDirectoryDoesNotExist($cache);
        } finally {
            $filesystem->remove($root);
        }
    }

    public function testPrecacheRefusesRedirectedCacheWithoutDeletingExternalData(): void
    {
        $filesystem = new Filesystem();
        $root = sys_get_temp_dir().'/symsvel-precache-'.bin2hex(random_bytes(8));
        $outside = $root.'-outside';
        try {
            $this->prepareIsolatedPrecache($root, $filesystem);
            $filesystem->dumpFile($outside.'/sentinel', 'do not delete');
            if (!@symlink($outside, $root.'/var/cache')) {
                self::markTestSkipped('Directory symlinks are unavailable.');
            }
            $process = new Process([PHP_BINARY, $root.'/scripts/symsvel-module-precache.php'], $root);
            $process->run();
            self::assertSame(1, $process->getExitCode());
            self::assertStringContainsString('Unsafe Symfony cache directory', $process->getErrorOutput());
            self::assertSame('do not delete', file_get_contents($outside.'/sentinel'));
            self::assertTrue(is_link($root.'/var/cache'));
        } finally {
            $filesystem->remove([$root, $outside]);
        }
    }

    private function prepareIsolatedPrecache(string $root, Filesystem $filesystem): void
    {
        $filesystem->mkdir([$root.'/scripts', $root.'/vendor/composer', $root.'/config/routes', $root.'/var']);
        $source = dirname(__DIR__);
        $filesystem->copy($source.'/scripts/symsvel-module-precache.php', $root.'/scripts/symsvel-module-precache.php');
        $filesystem->dumpFile($root.'/vendor/autoload.php', '<?php require '.var_export($source.'/vendor/autoload.php', true).';');
        // Real Tooling reads a minimal, isolated Composer inventory; no actual
        // project package, database, cache or runtime directory is modified.
        $filesystem->dumpFile($root.'/vendor/composer/installed.json', '{"packages":[]}');
    }

}
