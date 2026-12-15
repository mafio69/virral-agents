<?php

declare(strict_types=1);

namespace App\Exception;

use RuntimeException;

final class AiConnectionException extends RuntimeException
{
    /** @param array<string, int|string|bool|null> $diagnostics */
    public function __construct(
        public readonly string $reason,
        public readonly array $diagnostics = [],
    ) {
        parent::__construct('AI provider connection failed');
    }
}
