<?php

declare(strict_types=1);

namespace App\Dto\Agent;

/** Provider-agnostic tool execution result returned back to the model. */
final readonly class ToolResult
{
    public const STATUS_OK = 'ok';
    public const STATUS_DENIED = 'denied';
    public const STATUS_ERROR = 'error';
    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public function __construct(
        public string $callId,
        public string $name,
        public mixed $output,
        public bool $isUntrusted = false,
        public string $status = self::STATUS_OK,
    ) {
    }

    public function outputJson(): string
    {
        return (string) json_encode(
            ['status' => $this->status, 'data' => $this->output],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
