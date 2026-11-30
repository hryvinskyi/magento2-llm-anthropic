<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

/**
 * Turns a schema of the core's supported subset into the schema the Messages API's output format is given, and
 * says whether that format can take it.
 *
 * - The schema is rebuilt node by node from the subset's keywords, never forwarded: `type`, `description` and
 *   `enum` are kept as they are, `items` and every member of `properties` are mapped the same way, `required` is
 *   kept as listed, and every object gets `properties`, `required` and `additionalProperties: false` written out,
 *   since the format refuses an object that is not closed. Closing an object the request left open only narrows
 *   what the model may write: whatever matches the mapped schema still matches the request's.
 * - The format takes optional properties, but at most MAX_OPTIONAL in one request, counted over every object of
 *   the schema. A schema with more is not bound: it is sent without an output format, spelled out in the
 *   instructions instead. The core checks the answer against the request's own schema either way, so neither
 *   path is trusted.
 * - The input is a schema the core's rules accepted; a value of a keyword that is not of the subset's shape is not
 *   part of the subset and is not sent.
 */
class SchemaMapping
{
    /**
     * The most properties left out of `required` that one request's output format accepts
     */
    public const MAX_OPTIONAL = 24;

    private const OBJECT = 'object';

    /**
     * The mapped schema, and whether the output format can take it
     *
     * @param array<mixed> $schema
     * @return array{schema: array<string, mixed>, bound: bool}
     */
    public function mapped(array $schema): array
    {
        $optional = 0;
        $mapped = $this->node($schema, $optional);

        return ['schema' => $mapped, 'bound' => $optional <= self::MAX_OPTIONAL];
    }

    /**
     * One node of the schema, mapped
     *
     * @param array<mixed> $node
     * @param int $optional raised by every property an object below leaves out of `required`
     * @return array<string, mixed>
     */
    private function node(array $node, int &$optional): array
    {
        $type = $node['type'] ?? null;
        $mapped = is_string($type) ? ['type' => $type] : [];
        $description = $node['description'] ?? null;
        if (is_string($description)) {
            $mapped['description'] = $description;
        }
        $enum = $node['enum'] ?? null;
        if (is_array($enum) && array_is_list($enum)) {
            $mapped['enum'] = $enum;
        }
        $items = $node['items'] ?? null;
        if (is_array($items)) {
            $mapped['items'] = $this->node($items, $optional);
        }
        if ($type !== self::OBJECT) {
            return $mapped;
        }

        return $mapped + $this->objectMembers($node, $optional);
    }

    /**
     * The members an object node is sent with
     *
     * @param array<mixed> $node
     * @param int $optional
     * @return array{properties: array<string, array<string, mixed>>|object, required: list<string>,
     *     additionalProperties: false}
     */
    private function objectMembers(array $node, int &$optional): array
    {
        $declared = $node['properties'] ?? [];
        $properties = [];
        foreach (is_array($declared) ? $declared : [] as $name => $child) {
            if (is_string($name) && is_array($child)) {
                $properties[$name] = $this->node($child, $optional);
            }
        }
        $listed = $node['required'] ?? [];
        $required = array_values(array_filter(
            is_array($listed) ? $listed : [],
            static fn (mixed $name): bool => is_string($name) && isset($properties[$name])
        ));
        $optional += count(array_diff(array_keys($properties), $required));

        return [
            'properties' => $properties === [] ? (object) [] : $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }
}
