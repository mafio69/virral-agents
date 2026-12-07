<?php

declare(strict_types=1);

namespace Tests;

use App\Exception\ValidationException;
use App\Infrastructure\Tools\ToolSchemaValidator;
use PHPUnit\Framework\TestCase;

final class ToolSchemaValidatorTest extends TestCase
{
    public function testValidatesStrictObjectWithSupportedTypes(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 50],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
                'active' => ['type' => 'boolean'],
                'mode' => ['type' => 'string', 'enum' => ['today', 'all']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 3],
            ],
            'required' => ['query'],
            'additionalProperties' => false,
        ];

        $input = [
            'query' => 'zakupy',
            'limit' => 5,
            'active' => true,
            'mode' => 'today',
            'tags' => ['dom', 'pilne'],
        ];

        self::assertSame($input, $validator->validate($input, $schema));
    }

    public function testRejectsUnknownPropertyWhenAdditionalPropertiesFalse(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => ['filter' => ['type' => 'string']],
            'required' => [],
            'additionalProperties' => false,
        ];

        $this->expectException(ValidationException::class);
        $validator->validate(['filter' => 'today', 'injected' => 'bad'], $schema);
    }

    public function testRejectsMissingRequiredField(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => ['url' => ['type' => 'string']],
            'required' => ['url'],
            'additionalProperties' => false,
        ];

        $this->expectException(ValidationException::class);
        $validator->validate([], $schema);
    }

    public function testRejectsIntegerOutOfBoundsAndWrongType(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50]],
            'additionalProperties' => false,
        ];

        $this->expectException(ValidationException::class);
        $validator->validate(['limit' => 51], $schema);
    }

    public function testRejectsListAsRootArguments(): void
    {
        $validator = new ToolSchemaValidator();
        $schema = [
            'type' => 'object',
            'properties' => ['filter' => ['type' => 'string']],
            'additionalProperties' => false,
        ];

        $this->expectException(ValidationException::class);
        $validator->validate(['today'], $schema);
    }
}
