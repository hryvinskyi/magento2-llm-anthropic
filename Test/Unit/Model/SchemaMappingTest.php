<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Model\Schema\SchemaRules;
use Hryvinskyi\LlmAnthropic\Model\SchemaMapping;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every keyword of the core's schema subset, mapped to what the output format takes, and whether the format takes
 * each schema. Every input is a schema the core's rules accept, and every mapped schema is one they accept too,
 * matched by an answer that matches the mapped schema.
 */
class SchemaMappingTest extends TestCase
{
    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $expected
     */
    #[DataProvider('keywords')]
    public function testEachKeywordIsMapped(array $schema, array $expected, bool $bound): void
    {
        (new SchemaRules())->assertSupported($schema);

        $mapped = (new SchemaMapping())->mapped($schema);

        self::assertSame(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($mapped['schema'], JSON_THROW_ON_ERROR)
        );
        self::assertSame($bound, $mapped['bound']);
        (new SchemaRules())->assertSupported(self::decoded($mapped['schema']));
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}>
     */
    public static function keywords(): array
    {
        $tag = ['type' => 'string', 'description' => 'A tag.'];
        $closedEmpty = ['type' => 'object', 'properties' => (object) [], 'required' => [],
            'additionalProperties' => false];

        return [
            'an object with nothing declared is closed' => [['type' => 'object'], $closedEmpty, true],
            'additionalProperties false is kept' => [
                ['type' => 'object', 'additionalProperties' => false],
                $closedEmpty,
                true,
            ],
            'a description' => [
                ['type' => 'object', 'description' => 'The answer.'],
                ['type' => 'object', 'description' => 'The answer.'] + $closedEmpty,
                true,
            ],
            'each scalar type' => [
                self::object([
                    's' => ['type' => 'string'],
                    'n' => ['type' => 'number'],
                    'i' => ['type' => 'integer'],
                    'b' => ['type' => 'boolean'],
                ]),
                self::closed([
                    's' => ['type' => 'string'],
                    'n' => ['type' => 'number'],
                    'i' => ['type' => 'integer'],
                    'b' => ['type' => 'boolean'],
                ]),
                true,
            ],
            'an enum of each scalar type' => [
                self::object([
                    's' => ['type' => 'string', 'enum' => ['a', 'b']],
                    'n' => ['type' => 'number', 'enum' => [0.5, 1]],
                    'i' => ['type' => 'integer', 'enum' => [1, 2, 3]],
                    'b' => ['type' => 'boolean', 'enum' => [true]],
                ]),
                self::closed([
                    's' => ['type' => 'string', 'enum' => ['a', 'b']],
                    'n' => ['type' => 'number', 'enum' => [0.5, 1]],
                    'i' => ['type' => 'integer', 'enum' => [1, 2, 3]],
                    'b' => ['type' => 'boolean', 'enum' => [true]],
                ]),
                true,
            ],
            'an array of scalars' => [
                self::object(['tags' => ['type' => 'array', 'items' => $tag]]),
                self::closed(['tags' => ['type' => 'array', 'items' => $tag]]),
                true,
            ],
            'a nested object, left open, is closed' => [
                self::object(['address' => self::object(['city' => ['type' => 'string']], false)]),
                self::closed(['address' => self::closed(['city' => ['type' => 'string']])]),
                true,
            ],
            'an array of objects' => [
                self::object(['lines' => ['type' => 'array', 'items' => self::object([
                    'sku' => ['type' => 'string'],
                    'qty' => ['type' => 'integer'],
                ])]]),
                self::closed(['lines' => ['type' => 'array', 'items' => self::closed([
                    'sku' => ['type' => 'string'],
                    'qty' => ['type' => 'integer'],
                ])]]),
                true,
            ],
            'an optional property is kept optional' => [
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'required' => ['a']],
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'required' => ['a'], 'additionalProperties' => false],
                true,
            ],
            'an optional property in an array of objects' => [
                self::object(['lines' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string'], 'note' => ['type' => 'string']],
                    'required' => ['sku'],
                ]]]),
                self::closed(['lines' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['sku' => ['type' => 'string'], 'note' => ['type' => 'string']],
                    'required' => ['sku'],
                    'additionalProperties' => false,
                ]]]),
                true,
            ],
            'required listed in another order' => [
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'required' => ['b', 'a']],
                ['type' => 'object', 'properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']],
                    'required' => ['b', 'a'], 'additionalProperties' => false],
                true,
            ],
            '24 optional properties are bound' => [
                self::optional(24),
                self::optional(24) + ['required' => [], 'additionalProperties' => false],
                true,
            ],
            '25 optional properties are not' => [
                self::optional(25),
                self::optional(25) + ['required' => [], 'additionalProperties' => false],
                false,
            ],
        ];
    }

    public function testOptionalPropertiesAreCountedAcrossEveryObject(): void
    {
        $nested = self::optional(12);
        $schema = [
            'type' => 'object',
            'properties' => [
                'first' => $nested,
                'second' => $nested,
                'third' => ['type' => 'array', 'items' => self::optional(1)],
            ],
            'required' => ['first', 'second', 'third'],
        ];
        (new SchemaRules())->assertSupported($schema);

        self::assertFalse((new SchemaMapping())->mapped($schema)['bound']);
        unset($schema['properties']['third']);
        $schema['required'] = ['first', 'second'];
        self::assertTrue((new SchemaMapping())->mapped($schema)['bound']);
    }

    public function testAnAnswerToTheMappedSchemaMatchesTheRequestsSchema(): void
    {
        $schema = self::object(['lines' => ['type' => 'array', 'items' => self::object([
            'sku' => ['type' => 'string'],
            'qty' => ['type' => 'integer', 'enum' => [1, 2]],
        ], false)]], false);
        $answer = ['lines' => [['sku' => 'A-1', 'qty' => 2], ['sku' => 'B-2', 'qty' => 1]]];
        $rules = new SchemaRules();

        $mapped = self::decoded((new SchemaMapping())->mapped($schema)['schema']);

        self::assertTrue($rules->matches($mapped, $answer));
        self::assertTrue($rules->matches($schema, $answer));
        self::assertFalse($rules->matches($mapped, ['lines' => [['sku' => 'A-1', 'qty' => 2, 'more' => true]]]));
    }

    /**
     * An object schema with every property required
     *
     * @param array<string, array<string, mixed>> $properties
     * @param bool $closed
     * @return array<string, mixed>
     */
    private static function object(array $properties, bool $closed = true): array
    {
        $schema = ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties)];
        if ($closed) {
            $schema['additionalProperties'] = false;
        }

        return $schema;
    }

    /**
     * An object as the mapping writes it: every property required, closed
     *
     * @param array<string, array<string, mixed>> $properties
     * @return array<string, mixed>
     */
    private static function closed(array $properties): array
    {
        return self::object($properties);
    }

    /**
     * An object of string properties none of which is required
     *
     * @param int $count
     * @return array{type: string, properties: array<string, array{type: string}>}
     */
    private static function optional(int $count): array
    {
        $properties = [];
        for ($index = 1; $index <= $count; $index++) {
            $properties['field_' . $index] = ['type' => 'string'];
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * A mapped schema as the service reads it: encoded, then decoded with objects as arrays
     *
     * @param array<string, mixed> $schema
     * @return array<mixed>
     */
    private static function decoded(array $schema): array
    {
        $decoded = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
