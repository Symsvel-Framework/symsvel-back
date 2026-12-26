<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\ProductionBackendCdConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProductionBackendCdConfigurationTest extends TestCase
{
    private const VALUES = [
        'DEPLOY_PATH' => '/srv/project/backend',
        'HEALTH_URL' => 'https://api.project.example/api/health',
        'RUNTIME_USER' => 'www-data',
    ];

    public function testDerivesCanonicalPathAndHealthUrlWithoutAcceptingRoot(): void
    {
        $service = new ProductionBackendCdConfiguration();
        $path = realpath(sys_get_temp_dir());
        if (DIRECTORY_SEPARATOR === '\\' || preg_match('~^/[A-Za-z0-9._/-]+$~D', $path) !== 1) {
            self::markTestSkipped('Production deployment uses POSIX canonical paths.');
        }
        self::assertSame([
            'DEPLOY_PATH' => $path,
            'HEALTH_URL' => 'https://api.project.example:8443/api/health',
            'RUNTIME_USER' => 'www-data',
        ], $service->values($path, 'https://api.project.example:8443', 'www-data'));
        foreach ([['http://api.project.example', 'www-data'], ['https://api.project.example', 'root'], ['https://api.project.example/path', 'www-data']] as [$origin, $user]) {
            try {
                $service->values($path, $origin, $user);
                self::fail('Unsafe deployment configuration accepted.');
            } catch (\RuntimeException) {
                self::assertTrue(true);
            }
        }
        self::assertSame('Backend CD not configured automatically: configure the repository variables manually.', $service->configure('/missing', ''));
    }

    public function testOriginIsBoundToGitHubRepository(): void
    {
        $service = new ProductionBackendCdConfiguration();
        foreach (['https://github.com/acme/back.git', 'git@github.com:acme/back.git', 'ssh://git@github.com/acme/back'] as $remote) {
            self::assertSame(['acme', 'back'], $service->repositoryFromOrigin($remote));
        }
        foreach (['https://evil.example/acme/back', 'https://github.com/acme/..', 'https://user:pass@github.com/acme/back', 'https://github.com/acme/back?x=1'] as $remote) {
            try {
                $service->repositoryFromOrigin($remote);
                self::fail('Unsafe remote accepted.');
            } catch (\RuntimeException $error) {
                self::assertStringNotContainsString($remote, $error->getMessage());
            }
        }
    }

    public function testCreatesOnlyMissingVariablesAndNeverDispatchesBackend(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];
            if ($method === 'GET') {
                return str_ends_with($url, '/DEPLOY_PATH')
                    ? new MockResponse(json_encode(['value' => self::VALUES['DEPLOY_PATH']], JSON_THROW_ON_ERROR), ['http_code' => 200])
                    : new MockResponse('', ['http_code' => 404]);
            }
            return new MockResponse('', ['http_code' => 201]);
        });
        (new ProductionBackendCdConfiguration($client))->publish(['acme', 'back'], self::VALUES, 'temporary-pat');
        self::assertSame(['GET', 'GET', 'GET', 'POST', 'POST'], array_column($requests, 0));
        self::assertSame('https://api.github.com/repos/acme/back/actions/variables/DEPLOY_PATH', $requests[0][1]);
        self::assertSame('https://api.github.com/repos/acme/back/actions/variables', $requests[3][1]);
        self::assertSame(['name' => 'HEALTH_URL', 'value' => self::VALUES['HEALTH_URL']], json_decode($requests[3][2]['body'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['name' => 'RUNTIME_USER', 'value' => self::VALUES['RUNTIME_USER']], json_decode($requests[4][2]['body'], true, 512, JSON_THROW_ON_ERROR));
    }

    public function testExistingVariablesAreIdempotentAndConflictCannotWrite(): void
    {
        $client = new MockHttpClient(array_map(static fn (string $value): MockResponse => new MockResponse(json_encode(['value' => $value], JSON_THROW_ON_ERROR), ['http_code' => 200]), array_values(self::VALUES)));
        (new ProductionBackendCdConfiguration($client))->publish(['acme', 'back'], self::VALUES, 'temporary-pat');
        self::assertSame(3, $client->getRequestsCount());

        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('{"value":"https://other.example/api/health"}', ['http_code' => 200]),
        ]);
        try {
            (new ProductionBackendCdConfiguration($client))->publish(['acme', 'back'], self::VALUES, 'temporary-pat');
            self::fail('Existing deployment target overwritten.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('existing variable HEALTH_URL differs', $error->getMessage());
            self::assertSame(2, $client->getRequestsCount());
        }
    }

    public function testApiRejectionNeverLeaksCredentialsOrApiBody(): void
    {
        $client = new MockHttpClient(new MockResponse('private response body', ['http_code' => 403]));
        try {
            (new ProductionBackendCdConfiguration($client))->publish(['acme', 'back'], self::VALUES, 'private-pat');
            self::fail('Rejected variables accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('HTTP 403', $error->getMessage());
            self::assertStringNotContainsString('private-pat', $error->getMessage());
            self::assertStringNotContainsString('private response body', $error->getMessage());
        }
    }

    public function testInterfaceVariablesArePublishedBeforeDispatchAndDoNotOverwrite(): void
    {
        $values = ['PUBLIC_API_URL' => 'https://api.project.test', 'DEPLOY_PATH' => '/srv/project/bo'];
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];
            return new MockResponse('', ['http_code' => $method === 'GET' ? 404 : 201]);
        });
        (new ProductionBackendCdConfiguration($client))->publish(['acme', 'bo'], $values, 'temporary-pat');
        self::assertSame(['GET', 'GET', 'POST', 'POST'], array_column($requests, 0));
        self::assertSame('https://api.github.com/repos/acme/bo/actions/variables/PUBLIC_API_URL', $requests[0][1]);
        self::assertSame(['name' => 'DEPLOY_PATH', 'value' => $values['DEPLOY_PATH']], json_decode($requests[3][2]['body'], true, 512, JSON_THROW_ON_ERROR));

        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('{"value":"/srv/other/bo"}', ['http_code' => 200]),
        ]);
        try {
            (new ProductionBackendCdConfiguration($client))->publish(['acme', 'bo'], $values, 'temporary-pat');
            self::fail('Existing interface target overwritten.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('existing variable DEPLOY_PATH differs', $error->getMessage());
            self::assertSame(2, $client->getRequestsCount());
        }
    }

}
