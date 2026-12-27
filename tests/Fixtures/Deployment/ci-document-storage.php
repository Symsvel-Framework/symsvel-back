<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Deployment;

use App\Setup\DocumentStorageSetup;

/**
 * Prepare only an isolated test volume and return GitHub Actions environment
 * entries. Never write the application's .env or touch its production storage.
 */
function documentStorageEnvironment(string $backend): string
{
    $storage = DocumentStorageSetup::prepare($backend, 'https://storage.ci.example.test/media', false);
    DocumentStorageSetup::assertParameters($storage);

    $lines = '';
    foreach ($storage as $key => $value) {
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new \RuntimeException('Unsafe CI environment value.');
        }
        $lines .= $key.'='.$value."\n";
    }

    return $lines;
}
