<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\WritingRequestInterface;
use Hryvinskyi\Llm\Api\Exception\InvalidDeclarationException;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;

/**
 * The JSON body of one message:
 * `{"model": …, "max_tokens": n, "system": instructions, "messages": [input], "output_config": …}`.
 *
 * - `model` is the connection's; a connection without a model sends none, and the endpoint answers with its own.
 * - The instructions are the `system` prompt and the input the one `user` message, so the input reaches the model
 *   as data apart from what it is told to do. An empty input cannot be a message: the instructions are then the
 *   one `user` message, and there is no `system`.
 * - `max_tokens` is the request's output cap plus the provider's thinking headroom (ProviderProfiles): the model
 *   counts its thinking and its answer against that one limit.
 * - No `thinking` setting is sent: some current models refuse to have thinking switched off, and every one takes
 *   the request without the field. The provider's effort, when its profile names one, is `output_config.effort`:
 *   the lower the effort, the less the model thinks.
 * - Without a schema there is no output format: the answer is free text.
 * - With a schema the output format can take (SchemaMapping), `output_config.format` is `json_schema` with the
 *   mapped schema. Otherwise there is no output format and the mapped schema is spelled out at the end of the
 *   instructions.
 * - The JSON is encoded with unescaped UTF-8 and slashes and fails rather than emit anything invalid. The
 *   credential is not part of the body.
 */
class MessagesBody
{
    /**
     * What follows the instructions when the output format cannot take the schema, before the schema
     */
    public const UNBOUND_SCHEMA_INSTRUCTIONS = "\n\nAnswer with one JSON object and nothing else: no prose and no "
        . "code fence. It must match this JSON Schema:\n";

    private const ROLE_USER = 'user';
    private const FORMAT_SCHEMA = 'json_schema';
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param SchemaMapping $schemas
     * @param ProviderProfiles $profiles
     */
    public function __construct(
        private readonly SchemaMapping $schemas,
        private readonly ProviderProfiles $profiles
    ) {
    }

    /**
     * The body that asks a connection's model for a request's answer
     *
     * @param ConnectionInterface $connection
     * @param WritingRequestInterface $request
     * @return string
     * @throws \JsonException when a text of the schema is not valid UTF-8
     * @throws InvalidDeclarationException when the provider's profile is invalid
     */
    public function of(ConnectionInterface $connection, WritingRequestInterface $request): string
    {
        $providerCode = $connection->getProvider()->getCode();
        $schema = $request->getSchema();
        $mapped = $schema === null ? null : $this->schemas->mapped($schema);
        $instructions = $request->getInstructions();
        if ($mapped !== null && !$mapped['bound']) {
            $instructions .= self::UNBOUND_SCHEMA_INSTRUCTIONS . json_encode($mapped['schema'], self::JSON_FLAGS);
        }

        $body = [];
        if ($connection->getModel() !== '') {
            $body['model'] = $connection->getModel();
        }
        $body['max_tokens'] = $request->getMaxOutputTokens() + $this->profiles->thinkingHeadroom($providerCode);
        $body += $this->prompt($instructions, $request->getInput());
        $outputConfig = $this->outputConfig(
            $this->profiles->effort($providerCode),
            $mapped !== null && $mapped['bound'] ? $mapped['schema'] : null
        );
        if ($outputConfig !== []) {
            $body['output_config'] = $outputConfig;
        }

        return json_encode($body, self::JSON_FLAGS);
    }

    /**
     * The instructions as the system prompt and the input as the one user message
     *
     * Without an input, the instructions alone are that message.
     *
     * @param string $instructions
     * @param string $input
     * @return array{system?: string, messages: list<array{role: string, content: string}>}
     */
    private function prompt(string $instructions, string $input): array
    {
        if ($input === '') {
            return ['messages' => [['role' => self::ROLE_USER, 'content' => $instructions]]];
        }

        return [
            'system' => $instructions,
            'messages' => [['role' => self::ROLE_USER, 'content' => $input]],
        ];
    }

    /**
     * The output configuration: the effort when one is named, the format when the schema is bound
     *
     * @param string $effort empty for none
     * @param array<string,mixed>|null $schema the mapped schema the output format takes
     * @return array<string, mixed>
     */
    private function outputConfig(string $effort, ?array $schema): array
    {
        $config = [];
        if ($effort !== '') {
            $config['effort'] = $effort;
        }
        if ($schema !== null) {
            $config['format'] = ['type' => self::FORMAT_SCHEMA, 'schema' => $schema];
        }

        return $config;
    }
}
