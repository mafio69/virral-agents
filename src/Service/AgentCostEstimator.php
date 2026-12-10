<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Estimates approximate USD cost from per-model prompt/completion token totals
 * using reference per-1M-token rates (informational estimate for the /agents resource bar).
 */
final readonly class AgentCostEstimator
{
    /**
     * Default reference USD prices per 1M tokens [input, output] matched by substring (most specific first).
     *
     * @var array<string, array{in: float, out: float}>
     */
    private const DEFAULT_RATES = [
        'gemini-4-hydrogen' => ['in' => 0.30, 'out' => 2.50],
        'gemini-2.5-pro' => ['in' => 1.25, 'out' => 10.00],
        'gemini-2.5-flash-lite' => ['in' => 0.10, 'out' => 0.40],
        'gemini-2.5-flash' => ['in' => 0.30, 'out' => 2.50],
        'gemini-flash' => ['in' => 0.30, 'out' => 2.50],
        'gemini-pro' => ['in' => 1.25, 'out' => 10.00],
        'claude-opus' => ['in' => 15.00, 'out' => 75.00],
        'claude-sonnet' => ['in' => 3.00, 'out' => 15.00],
        'claude-haiku' => ['in' => 0.80, 'out' => 4.00],
        'opus' => ['in' => 15.00, 'out' => 75.00],
        'sonnet' => ['in' => 3.00, 'out' => 15.00],
        'haiku' => ['in' => 0.80, 'out' => 4.00],
        'deepseek' => ['in' => 0.27, 'out' => 1.10],
    ];

    /** @param array<string, array{in: float, out: float}> $rates */
    public function __construct(private array $rates = self::DEFAULT_RATES)
    {
    }

    /**
     * @param list<array{model: string, prompt_tokens: int, completion_tokens: int}> $usageByModel
     */
    public function estimateUsd(array $usageByModel): float
    {
        $total = 0.0;
        foreach ($usageByModel as $row) {
            $rate = $this->resolveRate($row['model']);
            if ($rate === null) {
                continue;
            }
            $prompt = max(0, $row['prompt_tokens']);
            $completion = max(0, $row['completion_tokens']);
            $total += ($prompt / 1_000_000.0) * $rate['in'];
            $total += ($completion / 1_000_000.0) * $rate['out'];
        }

        return round($total, 4);
    }

    /**
     * @return array{in: float, out: float}|null
     */
    private function resolveRate(string $model): ?array
    {
        $normalized = strtolower(trim($model));
        if (str_contains($normalized, ':')) {
            $parts = explode(':', $normalized, 2);
            $normalized = $parts[1];
        }
        foreach ($this->rates as $fragment => $rate) {
            if (str_contains($normalized, strtolower($fragment))) {
                return $rate;
            }
        }

        return null;
    }
}
