<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Dto\Agent\ToolRisk;
use App\Exception\ValidationException;

final class ToolRegistry
{
    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** @var array<string, AgentToolInterface> */
    private array $tools = [];

    private readonly ToolSchemaValidator $validator;

    /** @param list<AgentToolInterface> $tools */
    public function __construct(array $tools = [], ?ToolSchemaValidator $validator = null)
    {
        $this->validator = $validator ?? new ToolSchemaValidator();
        foreach ($tools as $tool) {
            $this->register($tool);
        }
    }

    public function register(AgentToolInterface $tool): void
    {
        $name = $tool->name();
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new ValidationException('Nieprawidłowa nazwa narzędzia.');
        }
        if (isset($this->tools[$name])) {
            throw new ValidationException('Narzędzie o tej nazwie jest już zarejestrowane.');
        }
        $this->tools[$name] = $tool;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function get(string $name): AgentToolInterface
    {
        if (!isset($this->tools[$name])) {
            throw new ValidationException('Nieznane narzędzie.');
        }

        return $this->tools[$name];
    }

    /** @return list<AgentToolInterface> */
    public function all(): array
    {
        return array_values($this->tools);
    }

    public function isEmpty(): bool
    {
        return $this->tools === [];
    }

    /** Returns a filtered registry without mutating tools when untrusted data entered the run. */
    public function forContext(bool $tainted = false): self
    {
        if (!$tainted) {
            return new self(array_values($this->tools), $this->validator);
        }

        $allowed = [];
        foreach ($this->tools as $tool) {
            if (!$tool->risk()->isMutating()) {
                $allowed[] = $tool;
            }
        }

        return new self($allowed, $this->validator);
    }

    public function onlyRisk(ToolRisk ...$risks): self
    {
        $filtered = [];
        foreach ($this->tools as $tool) {
            if (in_array($tool->risk(), $risks, true)) {
                $filtered[] = $tool;
            }
        }

        return new self($filtered, $this->validator);
    }

    /** @return list<array{name: string, description: string, parameters: array<string, mixed>}> */
    public function definitions(): array
    {
        $result = [];
        foreach ($this->tools as $tool) {
            $result[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'parameters' => $tool->schema(),
            ];
        }

        return $result;
    }

    /**
     * OpenAI-compatible Chat Completions tool shape.
     *
     * @return list<array{type: string, function: array{name: string, description: string, parameters: array<string, mixed>}}>
     */
    public function compat(): array
    {
        return array_map(
            static fn (array $tool): array => ['type' => 'function', 'function' => $tool],
            $this->definitions(),
        );
    }

    /**
     * Anthropic Messages API tool shape.
     *
     * @return list<array{name: string, description: string, input_schema: array<string, mixed>}>
     */
    public function anthropic(): array
    {
        return array_map(
            static fn (array $tool): array => [
                'name' => $tool['name'],
                'description' => $tool['description'],
                'input_schema' => $tool['parameters'],
            ],
            $this->definitions(),
        );
    }

    /**
     * OpenAI Responses API tool shape.
     *
     * @return list<array{type: string, name: string, description: string, parameters: array<string, mixed>}>
     */
    public function responses(): array
    {
        return array_map(
            static fn (array $tool): array => ['type' => 'function', ...$tool],
            $this->definitions(),
        );
    }

    /**
     * Decodes optional JSON string arguments and validates them strictly against the tool schema.
     *
     * @return array<string, mixed>
     */
    public function validateArguments(string $name, mixed $arguments): array
    {
        $tool = $this->get($name);

        if (is_string($arguments)) {
            $trimmed = trim($arguments);
            if ($trimmed === '') {
                $arguments = [];
            } else {
                try {
                    $arguments = json_decode($trimmed, true, 8, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new ValidationException('Nieprawidłowy format JSON argumentów narzędzia.');
                }
            }
        }

        if ($arguments === null) {
            $arguments = [];
        }

        return $this->validator->validate($arguments, $tool->schema());
    }
}
