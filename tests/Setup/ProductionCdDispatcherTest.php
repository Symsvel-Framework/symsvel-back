<?php

declare(strict_types=1);

namespace App\Tests\Setup;

use App\Setup\ProductionCdDispatcher;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ProductionCdDispatcherTest extends TestCase
{
    public function testCountsOnlyAcceptedDispatchesAndNeverClaimsPublication(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['http_code' => 204]),
            new MockResponse('', ['http_code' => 403]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        $result = (new ProductionCdDispatcher($client))->dispatch([
            'bo' => 'https://github.com/example/bo',
            'app' => 'https://github.com/example/app',
            'front' => 'https://github.com/example/front',
        ], 'test-token');

        self::assertSame(2, $result['accepted']);
        self::assertCount(3, $result['messages']);
        self::assertStringContainsString('publication not yet confirmed', $result['messages'][0]);
        self::assertStringContainsString('HTTP 403', $result['messages'][1]);
        self::assertSame(3, $client->getRequestsCount());
    }

    public function testAllConfiguredDispatchesCanBeAccepted(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 204]));
        $result = (new ProductionCdDispatcher($client))->dispatch([
            'bo' => 'https://github.com/example/bo',
            'app' => '',
            'front' => '',
        ], 'test-token');

        self::assertSame(1, $result['accepted']);
        self::assertSame(['BO: CD requested from GitHub (publication not yet confirmed).'], $result['messages']);
        self::assertSame(1, $client->getRequestsCount());
    }

    public function testRequiredDispatchPreservesSafePerInterfaceDiagnosticsOnFailure(): void
    {
        $client = new MockHttpClient([
            new MockResponse('private response body', ['http_code' => 401]),
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('', ['http_code' => 204]),
        ]);
        try {
            (new ProductionCdDispatcher($client))->dispatchRequired([
                'bo' => 'https://github.com/example/bo',
                'app' => 'https://github.com/example/app',
                'front' => 'https://github.com/example/front',
            ], 'private-pat');
            self::fail('A rejected dispatch must not complete Setup.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
            self::assertStringContainsString('Setup remains open for retry.', $message);
            self::assertStringContainsString('BO: GitHub rejected CD dispatch (HTTP 401).', $message);
            self::assertStringContainsString('APP: GitHub rejected CD dispatch (HTTP 404).', $message);
            self::assertStringContainsString('FRONT: CD requested from GitHub', $message);
            self::assertStringNotContainsString('private response body', $message);
            self::assertStringNotContainsString('private-pat', $message);
            self::assertDoesNotMatchRegularExpression('~(://|password|token|secret|postgresql://|mysql://)~i', $message);
        }
    }

    public function testRequiredDispatchReturnsMessagesWhenAllConfiguredAreAccepted(): void
    {
        $dispatcher = new ProductionCdDispatcher(new MockHttpClient(new MockResponse('', ['http_code' => 204])));
        self::assertSame(['BO: CD requested from GitHub (publication not yet confirmed).'], $dispatcher->dispatchRequired([
            'bo' => 'https://github.com/example/bo',
        ], 'test-token'));
        self::assertSame(['CD not triggered: configure and run your project workflows.'], $dispatcher->dispatchRequired([], ''));
    }

    public function testInvalidUrlAndMissingTokenNeverDispatch(): void
    {
        $client = new MockHttpClient();
        $dispatcher = new ProductionCdDispatcher($client);
        $invalid = $dispatcher->dispatch(['bo' => 'https://example.org/bo'], 'test-token');
        self::assertSame(0, $invalid['accepted']);
        self::assertStringContainsString('invalid repository URL', $invalid['messages'][0]);
        $missing = $dispatcher->dispatch(['bo' => 'https://github.com/example/bo'], '');
        self::assertSame(0, $missing['accepted']);
        $empty = $dispatcher->dispatch([], 'test-token');
        self::assertSame(0, $empty['accepted']);
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testTransportFailureIsNotAcceptedAndDoesNotExposeException(): void
    {
        $client = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('private transport details');
        });
        $result = (new ProductionCdDispatcher($client))->dispatch([
            'bo' => 'https://github.com/example/bo',
        ], 'test-token');

        self::assertSame(0, $result['accepted']);
        self::assertStringContainsString('CD unavailable', $result['messages'][0]);
        self::assertStringNotContainsString('private transport details', $result['messages'][0]);
    }
}
