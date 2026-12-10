<?php

declare(strict_types=1);

namespace App\Dto\AI;

final readonly class AiReply
{
    /**
     * @param list<string> $images
     * @param list<array{name: string, status: string}> $tools
     * @param array<string, mixed>|null $pendingApproval
     */
    public function __construct(
        public string $text,
        public array $images = [],
        public ?array $search = null,
        public ?array $webRequest = null,
        public string $kind = 'message',
        public ?array $usage = null,
        public ?array $traceExtra = null,
        public array $tools = [],
        public ?array $pendingApproval = null,
        public bool $tainted = false,
    ) {
    }
}
