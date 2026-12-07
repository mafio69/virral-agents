<?php

declare(strict_types=1);

namespace App\Dto\Agent;

final readonly class ToolContext
{
    public const MODE_INTERACTIVE = 'interactive';
    public const MODE_HEADLESS = 'headless';

    public function __construct(
        public int $userId,
        public ?int $chatId = null,
        public string $mode = self::MODE_INTERACTIVE,
    ) {
    }
}
