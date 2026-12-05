<?php

declare(strict_types=1);

// Composer has already changed vendor/ when post-update-cmd runs.
// Refresh ownership and the bundle map before Symfony boots for cache:clear.
$backend = dirname(__DIR__);
require $backend.'/vendor/autoload.php';

if (!class_exists(\SymSvel\Tooling\Module\ComposerModuleInventoryWriter::class)) {
    // Tooling is optional in production installations.
    exit(0);
}

try {
    $mode = $argv[1] ?? '';
    if (!in_array($mode, ['', '--production-metadata', '--cache-only'], true)) {
        throw new \RuntimeException('Invalid precache operation.');
    }
    if ($mode !== '--cache-only') {
        $inventory = new \SymSvel\Tooling\Module\ComposerModuleSynchronizer();
        $inventory->prepare($backend);
        $modules = (new \SymSvel\Tooling\Module\ComposerModuleRegistry())->discover($backend);
        (new \SymSvel\Tooling\Module\ModuleBundleResolver())->resolve($modules);
        // A Composer "path" symlink does not apply its local Flex recipe. Repair
        // explicit, module-owned route imports before cache:clear loads them.
        // Older stable Tooling versions do not yet provide this synchronizer.
        if ($mode !== '--production-metadata' && class_exists(\SymSvel\Tooling\Module\ComposerModuleRouteSynchronizer::class)) {
            (new \SymSvel\Tooling\Module\ComposerModuleRouteSynchronizer())->sync($backend);
        }
        (new \SymSvel\Tooling\Module\ComposerModuleBundleMapWriter())->write($backend);
        (new \SymSvel\Tooling\Module\ComposerModuleInventoryWriter())->write($backend);
    }
    if ($mode === '--production-metadata') {
        echo "SymSvel: production Composer metadata refreshed.\n";
        exit(0);
    }
    // Symfony 8.1 can load compiled bundle instances before cache:clear boots,
    // especially with APP_DEBUG=0. Old classes may already have left vendor/.
    // Back's kernel uses the generated var/cache directory for every environment.
    // Discard stale descendants without booting Symfony. Keep the cache root:
    // its inheritable ACLs are the permission anchor for new environment trees.
    // Never touch persistent var data.
    $cache = $backend.'/var/cache';
    if (is_link($backend.'/var') || is_link($cache) || (file_exists($cache) && !is_dir($cache))) {
        throw new \RuntimeException('Unsafe Symfony cache directory: '.$cache);
    }
    // A fresh clone has no runtime roots or completed Setup state. The local
    // CLI already prepares these roots; incremental delivery must never grant
    // permissions again. The production account comes only from the terminal.
    $setup = dirname($backend).'/.symsvel/setup.json';
    $httpUser = getenv('SYMSVEL_PRODUCTION_HTTP_USER', true);
    if ($mode === '' && !file_exists($setup) && !is_link($setup)
        && class_exists(\SymSvel\Tooling\Installation\ProductionRuntimePermissions::class)
        && (!is_dir($cache) || !is_dir($backend.'/var/log') || ($httpUser !== false && $httpUser !== ''))) {
        try {
            (new \SymSvel\Tooling\Installation\ProductionRuntimePermissions())->prepare($backend, $httpUser === false ? null : $httpUser);
        } catch (\Throwable $failure) {
            throw new \RuntimeException(\SymSvel\Tooling\Installation\ProductionRuntimePermissions::text($failure->getMessage()), 0, $failure);
        }
    }
    if (is_dir($cache)) {
        $filesystem = new \Symfony\Component\Filesystem\Filesystem();
        foreach (new \FilesystemIterator($cache, \FilesystemIterator::SKIP_DOTS) as $entry) {
            $filesystem->remove($entry->getPathname());
        }
    }
    echo "SymSvel: Composer ownership refreshed before cache compilation.\n";
} catch (\Throwable $exception) {
    fwrite(STDERR, 'SymSvel precache synchronization failed: '.$exception->getMessage()."\n");
    exit(1);
}
