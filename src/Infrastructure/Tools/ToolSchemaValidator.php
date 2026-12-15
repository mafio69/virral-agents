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

        return $this->validateObject($arguments, $schema);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function validateObject(array $data, array $schema): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $additionalProperties = $schema['additionalProperties'] ?? false;

        foreach ($data as $key => $value) {
            if (is_string($key) && $value === null && !in_array($key, $required, true)) {
                unset($data[$key]);
            }
        }

        foreach ($required as $key) {
            if (!is_string($key) || !array_key_exists($key, $data)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
        }

        $normalized = [];
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            if (!array_key_exists($key, $properties)) {
                if ($additionalProperties === false) {
                    throw new ValidationException(self::ERROR_MESSAGE);
                }
                $normalized[$key] = $value;
                continue;
            }
            $propSchema = $properties[$key];
            if (!is_array($propSchema)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            $normalized[$key] = $this->validateValue($value, $propSchema);
        }

        return $normalized;
    }

    /** @param array<string, mixed> $schema */
    private function validateValue(mixed $value, array $schema): mixed
    {
        $type = $schema['type'] ?? null;

        if ($type === 'string') {
            $this->validateString($value, $schema);
            return $value;
        }
        if ($type === 'integer') {
            return $this->validateInteger($value, $schema);
        }
        if ($type === 'boolean') {
            if (!is_bool($value)) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            return $value;
        }
        if ($type === 'array') {
            return $this->validateArray($value, $schema);
        }
        if ($type === 'object') {
            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                throw new ValidationException(self::ERROR_MESSAGE);
            }
            return $this->validateObject($value, $schema);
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
    private function validateInteger(mixed $value, array $schema): int
    {
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $value = (int) trim($value);
        } elseif (is_float($value) && is_finite($value) && floor($value) === $value) {
            $value = (int) $value;
        }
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

        return $value;
    }

    /**
     * @param array<string, mixed> $schema
     * @return list<mixed>
     */
    private function validateArray(mixed $value, array $schema): array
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
            $normalized = [];
            foreach ($value as $item) {
                $normalized[] = $this->validateValue($item, $schema['items']);
            }
            return $normalized;
        }

        return $value;
    }
}
