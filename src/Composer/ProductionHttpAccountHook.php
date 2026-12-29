<?php

declare(strict_types=1);

namespace App\Composer;

use Composer\Script\Event;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use SymSvel\Tooling\Installation\ProductionHttpAccountSelection;
use SymSvel\Tooling\Installation\ProductionRuntimePermissions;

/** Native Composer IO adapter. The application runtime never calls this hook. */
#[Exclude]
final class ProductionHttpAccountHook
{
    public static function select(Event $event): void
    {
        $io = $event->getIO();
        if (!$io->isInteractive() || !defined('STDIN') || !stream_isatty(STDIN)
            || !class_exists(ProductionHttpAccountSelection::class)) {
            // --no-dev and previous stable Tooling remain supported, and
            // Composer --no-interaction takes precedence even on a real terminal.
            return;
        }

        try {
            (new ProductionHttpAccountSelection())->prepareInitial(
                dirname(__DIR__, 2),
                static fn (string $question) => $io->ask($question),
                static fn (string $line) => $io->writeError($line),
            );
        } catch (\Throwable $failure) {
            throw new \RuntimeException(ProductionRuntimePermissions::text($failure->getMessage()), 0, $failure);
        }
    }
}
