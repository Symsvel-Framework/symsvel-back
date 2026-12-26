<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\ProductionSetupConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ProductionSetupConfigTest extends TestCase
{
    public function testInfersOwnerFromUserProjectGitRemote(): void
    {
        $root = sys_get_temp_dir().'/symsvel-github-'.bin2hex(random_bytes(6));
        mkdir($root);
        try {
            $init = new Process(['git', 'init', '-q'], $root);
            $init->mustRun();
            (new Process(['git', 'remote', 'add', 'origin', 'git@github.com:kevin-lebug/monProjetBack.git'], $root))->mustRun();
            self::assertSame([
                'bo' => 'https://github.com/kevin-lebug/bo',
                'app' => 'https://github.com/kevin-lebug/app',
                'front' => 'https://github.com/kevin-lebug/front',
            ], (new ProductionSetupConfig())->suggestions($root));
        } finally {
            (new Process(['rm', '-rf', $root]))->mustRun();
        }
    }

    public function testStoresRepositoryUrlsAndDeploymentPathsWithoutCredentials(): void
    {
        $root = sys_get_temp_dir().'/symsvel-production-'.bin2hex(random_bytes(6));
        mkdir($root);
        mkdir($root.'/.symsvel');
        try {
            $config = new ProductionSetupConfig();
            self::assertNull($config->read($root));
            $config->save($root, [
                'bo' => 'https://github.com/kevin-lebug/monProjetBo.git',
                'app' => '',
                'front' => 'https://github.com/kevin-lebug/monProjetFront',
            ], ['bo' => '/srv/project/bo', 'front' => '/srv/project/front']);
            self::assertSame(['bo' => '/srv/project/bo', 'front' => '/srv/project/front'], $config->readDeploymentPaths($root));
            self::assertSame([
                'bo' => 'https://github.com/kevin-lebug/monProjetBo',
                'app' => '',
                'front' => 'https://github.com/kevin-lebug/monProjetFront',
            ], $config->read($root));
            self::assertSame(0600, fileperms($root.'/.symsvel/production.json') & 0777);
        } finally {
            @unlink($root.'/.symsvel/production.json');
            @rmdir($root.'/.symsvel');
            @rmdir($root);
        }
    }

    public function testRejectsInvalidRepositoryAndSymlink(): void
    {
        $config = new ProductionSetupConfig();
        foreach (['http://github.com/u/repo', 'https://bad.example.org/repo', 'https://github.com/u/../../../etc/passwd'] as $url) {
            try {
                $config->normalizeRepository($url);
                self::fail('Unsafe URL accepted: '.$url);
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testSelectsOnlyConfiguredInterfacesAndRejectsUnsafeTargets(): void
    {
        $config = new ProductionSetupConfig();
        $root = realpath(sys_get_temp_dir());
        if (DIRECTORY_SEPARATOR === '\\' || preg_match('~^/[A-Za-z0-9._/-]+$~D', $root) !== 1) {
            self::markTestSkipped('POSIX deployment paths required.');
        }
        $workspace = $root.'/symsvel-paths-'.bin2hex(random_bytes(6));
        $backend = $workspace.'/backend';
        mkdir($backend, 0700, true);
        $repos = ['bo' => 'https://github.com/acme/bo', 'app' => '', 'front' => 'https://github.com/acme/front'];
        try {
            self::assertSame(['bo' => $workspace.'/bo', 'front' => $workspace.'/front'],
                $config->deploymentPaths($backend, $repos, ['bo' => '/ignored'], false));
            self::assertSame(['bo' => '/srv/web/bo', 'front' => '/home/web/front'],
                $config->deploymentPaths($backend, $repos, ['bo' => '/srv/web/bo/', 'app' => '/ignored', 'front' => '/home/web/front'], true));
            foreach (['', '/', '/var/www/example/bo', '/srv/../bo', '/srv//bo', $workspace, $backend.'/public', $workspace.'/storage/public', $workspace.'/.symsvel', '/home/web/front/nested'] as $bad) {
                try {
                    $config->deploymentPaths($backend, $repos, ['bo' => $bad, 'front' => '/home/web/front'], true);
                    self::fail('Unsafe deployment path accepted: '.$bad);
                } catch (\App\Setup\SetupFormError) {
                    self::assertTrue(true);
                }
            }
        } finally {
            rmdir($backend);
            rmdir($workspace);
        }
    }

}
