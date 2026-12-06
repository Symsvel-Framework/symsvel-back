<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class TestEnvironmentSecretTest extends TestCase
{
    public function testDevelopmentSkeletonDoesNotOverrideTheProjectSecret(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertFileDoesNotExist($root.'/.env.dev');
        $dotenv = new Dotenv();
        self::assertSame('', $dotenv->parse((string) file_get_contents($root.'/.env'))['APP_SECRET']);

        $directory = sys_get_temp_dir().'/symsvel-dotenv-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            foreach (['.env', '.env.test'] as $name) {
                self::assertTrue(copy($root.'/'.$name, $directory.'/'.$name));
            }
            $secret = bin2hex(random_bytes(32));
            foreach (['dev', 'prod', 'test'] as $environment) {
                file_put_contents($directory.'/.env.local', 'APP_ENV='.$environment."\nAPP_SECRET=".$secret."\n");
                // Fresh PHP process: the PHPUnit bootstrap has already loaded
                // the test secret in this process.
                $process = new \Symfony\Component\Process\Process([
                    PHP_BINARY, '-r',
                    'require $argv[1]; (new \Symfony\Component\Dotenv\Dotenv())->loadEnv($argv[2]); echo json_encode([$_SERVER["APP_ENV"], $_SERVER["APP_SECRET"]], JSON_THROW_ON_ERROR);',
                    $root.'/vendor/autoload.php', $directory.'/.env',
                ], null, [
                    'APP_ENV' => $environment,
                    'APP_SECRET' => false,
                    'SYMFONY_DOTENV_VARS' => false,
                ]);
                $process->mustRun();
                $expected = $environment === 'test'
                    ? $dotenv->parse((string) file_get_contents($root.'/.env.test'))['APP_SECRET']
                    : $secret;
                self::assertSame([$environment, $expected], json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR));
            }
        } finally {
            foreach (['.env', '.env.local', '.env.test'] as $name) {
                if (is_file($directory.'/'.$name)) unlink($directory.'/'.$name);
            }
            rmdir($directory);
        }
    }

    public function testVersionedTestFixtureSupportsCryptographicModules(): void
    {
        $path = dirname(__DIR__, 2).'/.env.test';
        $values = (new Dotenv())->parse((string) file_get_contents($path), $path);
        self::assertArrayHasKey('APP_SECRET', $values);
        self::assertGreaterThanOrEqual(32, strlen($values['APP_SECRET']));
    }
}
