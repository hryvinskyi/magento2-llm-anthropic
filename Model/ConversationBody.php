<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\ConversationRequestInterface;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use JsonException;
use stdClass;

/**
 * Builds a Messages API conversation using the effective output ceiling.
 *
 * @phpstan-import-type ConversationMessage from ConversationRequestInterface
 * @phpstan-import-type ConversationToolResult from ConversationRequestInterface
 * @phpstan-import-type ConversationContinuation from ConversationRequestInterface
 */
class ConversationBody
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private const WIRE_ROLES = ['user' => 'user', 'assistant' => 'assistant', 'tool' => 'user'];

    /**
     * @param ProviderProfiles $profiles
     * @param ConversationReader $reader
     */
    public function __construct(
        private readonly ProviderProfiles $profiles,
        private readonly ConversationReader $reader
    ) {
    }

    /**
     * Encode the provider's request.
     *
     * @param ConnectionInterface $connection
     * @param ConversationRequestInterface $request
     * @return string
     * @throws JsonException
     */
    public function of(ConnectionInterface $connection, ConversationRequestInterface $request): string
    {
        $provider = $connection->getProvider()->getCode();
        $messages = [];
        foreach ($request->getMessages() as $message) {
            $role = self::WIRE_ROLES[$message['role']];
            $blocks = $this->blocks($message, $provider);
            $last = array_key_last($messages);
            if ($last !== null && $messages[$last]['role'] === $role) {
                $messages[$last]['content'] = [...$messages[$last]['content'], ...$blocks];
                continue;
            }
            $messages[] = ['role' => $role, 'content' => $blocks];
        }

        $body = [
            'max_tokens' => $request->getMaxOutputTokens(),
            'system' => $request->getSystem(),
            'messages' => $messages,
        ];
        if ($connection->getModel() !== '') {
            $body['model'] = $connection->getModel();
        }
        $tools = $request->getTools();
        if ($tools !== []) {
            $body['tools'] = $tools;
        }
        $effort = $this->profiles->effort($provider);
        if ($effort !== '') {
            $body['output_config'] = ['effort' => $effort];
        }

        return json_encode($body, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
    }

    /**
     * Scope the projected blocks to the provider when they fit the continuation budget.
     *
     * @param string $provider
     * @param list<array<string,mixed>> $blocks
     * @return ConversationContinuation|null
     */
    public function continuation(string $provider, array $blocks): ?array
    {
        $continuation = ['provider' => $provider, 'data' => $blocks];
        $encoded = json_encode($continuation, self::JSON_FLAGS, ConversationRequestInterface::MAX_JSON_DEPTH);

        return $encoded !== false && strlen($encoded) <= ConversationRequestInterface::MAX_CONTINUATION_BYTES
            ? $continuation
            : null;
    }

    /**
     * Build message content from neutral fields and matching continuation.
     *
     * @param ConversationMessage $message
     * @param string $provider
     * @return list<array<string,mixed>>
     */
    private function blocks(array $message, string $provider): array
    {
        if ($message['role'] === 'tool') {
            return array_map($this->toolResult(...), $message['results']);
        }

        $text = $message['content'];
        $calls = $message['tool_calls'] ?? [];
        $continuation = $message['continuation'] ?? null;
        if ($continuation !== null && $continuation['provider'] === $provider) {
            $replay = $this->reader->project($continuation['data']);
            if ($replay !== null && $replay['text'] === $text && $this->sameJson($replay['calls'], $calls)) {
                return $replay['blocks'];
            }
        }

        $blocks = $text === '' ? [] : [['type' => 'text', 'text' => $text]];
        foreach ($calls as $call) {
            $blocks[] = ['type' => 'tool_use'] + $call;
        }

        return $blocks;
    }

    /**
     * Correlate a tool result with its call.
     *
     * @param ConversationToolResult $result
     * @return array{type:'tool_result',tool_use_id:string,content:string,is_error:bool}
     */
    private function toolResult(array $result): array
    {
        return [
            'type' => 'tool_result',
            'tool_use_id' => $result['tool_call_id'],
            'content' => $result['content'],
            'is_error' => $result['is_error'],
        ];
    }

    /**
     * Compare JSON values by type and contents. Object key order carries no meaning.
     *
     * @param mixed $left
     * @param mixed $right
     * @return bool
     */
    private function sameJson(mixed $left, mixed $right): bool
    {
        if ($left instanceof stdClass && $right instanceof stdClass) {
            return $this->sameJson(get_object_vars($left), get_object_vars($right));
        }
        if (!is_array($left) || !is_array($right)) {
            return $left === $right;
        }
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right) || !$this->sameJson($value, $right[$key])) {
                return false;
            }
        }

        return true;
    }
}
