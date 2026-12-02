<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class BoBrowserCorsConfigurationTest extends TestCase
{
    public function testOnlyBrowserAuthPathsPermitCredentials(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/nelmio_cors.yaml');
        $cors = $config['nelmio_cors'];
        self::assertFalse($cors['defaults']['allow_credentials']);
        self::assertSame(['X-SymSvel-Maintenance', 'X-SymSvel-Maintenance-Mode'], $cors['defaults']['expose_headers']);
        self::assertSame(['Content-Type'], $cors['paths']['^/apibo/auth/browser(?:/|$)']['allow_headers']);
        self::assertTrue($cors['paths']['^/apibo/auth/browser(?:/|$)']['allow_credentials']);
        self::assertSame(['POST', 'OPTIONS'], $cors['paths']['^/apibo/auth/browser(?:/|$)']['allow_methods']);
        self::assertNull($cors['paths']['^/api(?:/|$)']);
        self::assertNull($cors['paths']['^/apibo(?:/|$)']);
        self::assertArrayHasKey('^/apiopen(?:/|$)', $cors['paths']);
        self::assertNull($cors['paths']['^/apiopen(?:/|$)']);
        self::assertSame(['Content-Type'], $cors['paths']['^/apiopen/auth/browser(?:/|$)']['allow_headers']);
        self::assertSame(['POST', 'OPTIONS'], $cors['paths']['^/apiopen/auth/browser(?:/|$)']['allow_methods']);
        self::assertSame(['^/apibo/auth/browser(?:/|$)', '^/apiopen/auth/browser(?:/|$)'], array_keys(array_filter($cors['paths'], static fn ($path) => ($path['allow_credentials'] ?? false) === true)));
        $paths = array_keys($cors['paths']);
        self::assertLessThan(array_search('^/apibo(?:/|$)', $paths, true), array_search('^/apibo/auth/browser(?:/|$)', $paths, true));
        self::assertLessThan(array_search('^/apiopen(?:/|$)', $paths, true), array_search('^/apiopen/auth/browser(?:/|$)', $paths, true));
    }
}
