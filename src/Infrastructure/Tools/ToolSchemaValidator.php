<?php

declare(strict_types=1);

namespace App\Infrastructure\Tools;

use App\Exception\ValidationException;

/**
 * Deterministic validator for a strict JSON Schema subset used by agent tools
 * (object, string, integer, boolean, array, enum, required, additionalProperties=false).
 */
final class ToolSchemaValidator
{
    private const ERROR_MESSAGE = 'Nieprawidłowe argumenty narzędzia.';

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public function validate(mixed $arguments, array $schema): array
    {
        if (!is_array($arguments)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if ($arguments !== [] && array_is_list($arguments)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }

        $this->validateObject($arguments, $schema);

        return $arguments;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schema
     */
    private function validateObject(array $data, array $schema): void
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $additionalProperties = $schema['additionalProperties'] ?? false;

        foreach ($required as $key) {
            if (!is_string($key) || !array_key_exists($key, $data)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
        }

        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            if (!array_key_exists($key, $properties)) {
                if ($additionalProperties === false) {
                    throw new ValidationException(self::ERROR_MESSAGE);
                }
                continue;
            }
            $propSchema = $properties[$key];
            if (!is_array($propSchema)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            $this->validateValue($value, $propSchema);
        }
    }

    /** @param array<string, mixed> $schema */
    private function validateValue(mixed $value, array $schema): void
    {
        $type = $schema['type'] ?? null;

        if ($type === 'string') {
            $this->validateString($value, $schema);
            return;
        }
        if ($type === 'integer') {
            $this->validateInteger($value, $schema);
            return;
        }
        if ($type === 'boolean') {
            if (!is_bool($value)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            return;
        }
        if ($type === 'array') {
            $this->validateArray($value, $schema);
            return;
        }
        if ($type === 'object') {
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            $this->validateObject($value, $schema);
            return;
        }

        throw new ValidationException(self::ERROR_MESSAGE);
    }

    /** @param array<string, mixed> $schema */
    private function validateString(mixed $value, array $schema): void
    {
        if (!is_string($value)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && is_int($schema['minLength']) && $length < $schema['minLength']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['maxLength']) && is_int($schema['maxLength']) && $length > $schema['maxLength']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
    }

    /** @param array<string, mixed> $schema */
    private function validateInteger(mixed $value, array $schema): void
    {
        if (!is_int($value)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['minimum']) && is_int($schema['minimum']) && $value < $schema['minimum']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['maximum']) && is_int($schema['maximum']) && $value > $schema['maximum']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
    }

    /** @param array<string, mixed> $schema */
    private function validateArray(mixed $value, array $schema): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        $count = count($value);
        if (isset($schema['minItems']) && is_int($schema['minItems']) && $count < $schema['minItems']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['maxItems']) && is_int($schema['maxItems']) && $count > $schema['maxItems']) {
            throw new ValidationException(self::ERROR_MESSAGE);
        }
        if (isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $item) {
                $this->validateValue($item, $schema['items']);
            }
        }
    }
}
