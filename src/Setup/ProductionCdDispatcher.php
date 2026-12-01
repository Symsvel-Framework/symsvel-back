<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Trigger a project's already-configured GitHub Actions CD, never a framework CD. */
final class ProductionCdDispatcher
{
    public function __construct(private readonly ?HttpClientInterface $client = null)
    {
    }

    /**
     * Finalization requires every configured interface to be accepted.
     * Diagnostics contain only fixed messages, component names and HTTP status codes.
     *
     * @param array<string, string> $repositories
     * @return list<string>
     */
    public function dispatchRequired(array $repositories, string $token): array
    {
        $configured = array_filter($repositories, static fn (string $url): bool => $url !== '');
        $result = $this->dispatch($repositories, $token);
        if ($result['accepted'] !== count($configured)) {
            throw new \RuntimeException('GitHub CD dispatch failed. Setup remains open for retry. '.implode(' ', $result['messages']));
        }
        return $result['messages'];
    }

    /** @param array<string, string> $repositories
     *  @return array{messages: list<string>, accepted: int}
     */
    public function dispatch(array $repositories, string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            return ['messages' => ['CD not triggered: configure and run your project workflows.'], 'accepted' => 0];
        }
        $messages = [];
        $accepted = 0;
        $client = $this->client ?? HttpClient::create(['timeout' => 15]);
        foreach (['bo', 'app', 'front'] as $component) {
            $url = (string) ($repositories[$component] ?? '');
            if ($url === '') {
                continue;
            }
            if (!preg_match('~^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+)$~D', $url, $match)) {
                $messages[] = strtoupper($component).': invalid repository URL, CD not triggered.';
                continue;
            }
            try {
                $response = $client->request('POST', sprintf(
                    'https://api.github.com/repos/%s/%s/actions/workflows/deploy.yml/dispatches',
                    $match[1], $match[2],
                ), [
                    'headers' => [
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/vnd.github+json',
                        'X-GitHub-Api-Version' => '2022-11-28',
                    ],
                    'json' => ['ref' => 'main'],
                ]);
                if ($response->getStatusCode() === 204) {
                    ++$accepted;
                    $messages[] = strtoupper($component).': CD requested from GitHub (publication not yet confirmed).';
                } else {
                    $messages[] = strtoupper($component).': GitHub rejected CD dispatch (HTTP '.$response->getStatusCode().').';
                }
            } catch (\Throwable) {
                $messages[] = strtoupper($component).': CD unavailable. Check GitHub and the deploy.yml workflow.';
            }
        }
        return [
            'messages' => $messages === [] ? ['No interface repository configured: CD not triggered.'] : $messages,
            'accepted' => $accepted,
        ];
    }
}
