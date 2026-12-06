<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A correctable input error with a fixed translation key and affected field names. */
#[Exclude]
final class SetupFormError extends \InvalidArgumentException
{
    /** @param list<string> $fields */
    public function __construct(
        public readonly string $messageKey,
        public readonly array $fields,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($messageKey, 0, $previous);
    }
}
