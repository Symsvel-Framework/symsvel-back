<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;

final class TestEnvironmentSecretTest extends TestCase
{
    public function testVersionedTestFixtureSupportsCryptographicModules(): void
    {
        $path = dirname(__DIR__, 2).'/.env.test';
        $values = (new Dotenv())->parse((string) file_get_contents($path), $path);
        self::assertArrayHasKey('APP_SECRET', $values);
        self::assertGreaterThanOrEqual(32, strlen($values['APP_SECRET']));
    }
}
