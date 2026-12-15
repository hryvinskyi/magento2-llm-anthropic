<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\ConversationRequestInterface;
use Hryvinskyi\Llm\Api\Data\ConversationResultInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Api\Data\ProviderInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingInterface;
use Hryvinskyi\Llm\Api\Protocol\TokenCountsInterface;
use JsonException;
use stdClass;

/**
 * Reads a Messages API response and projects its assistant blocks into neutral content.
 *
 * @phpstan-import-type ConversationToolCall from ConversationRequestInterface
 * @phpstan-type Content array{text:string,calls:list<ConversationToolCall>,blocks:list<array<string,mixed>>}
 * @phpstan-type Reading (
 *     array{model:string,inputTokens:int,outputTokens:int,ending:ExchangeEndingInterface}
 *     |array{model:string,inputTokens:int,outputTokens:int,ending:null,stop:string,content:Content}
 * )
 */
class ConversationReader
{
    private const INPUT_COUNTS = ['input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens'];

    private const STOP_ENDINGS = [
        'refusal' => [Outcome::Refused, ProtocolReasonInterface::REFUSAL],
        'pause_turn' => [Outcome::Malformed, ProtocolReasonInterface::UNFINISHED],
        'model_context_window_exceeded' => [Outcome::Malformed, AnswerReader::REASON_CONTEXT_EXCEEDED],
    ];

    private const STOPS = [
        'end_turn' => ConversationResultInterface::STOP_END_TURN,
        'stop_sequence' => ConversationResultInterface::STOP_END_TURN,
        'tool_use' => ConversationResultInterface::STOP_TOOL_USE,
        'max_tokens' => ConversationResultInterface::STOP_MAX_TOKENS,
    ];

    /**
     * @param ExchangeEndingFactoryInterface $endings
     * @param TokenCountsInterface $tokens
     */
    public function __construct(
        private readonly ExchangeEndingFactoryInterface $endings,
        private readonly TokenCountsInterface $tokens
    ) {
    }

    /**
     * Read usage before validating the answer so billed failures retain their token counts.
     *
     * @param string $body
     * @param string $askedModel
     * @param string $credential
     * @return Reading
     */
    public function read(string $body, string $askedModel, #[\SensitiveParameter] string $credential): array
    {
        $fields = $this->decode($body);
        $usage = $fields['usage'] ?? null;
        $usage = $usage instanceof stdClass ? get_object_vars($usage) : [];
        $reading = [
            'model' => $this->model($fields['model'] ?? null, $askedModel, $credential),
            'inputTokens' => $this->tokens->sum(array_map(
                static fn (string $field): mixed => $usage[$field] ?? null,
                self::INPUT_COUNTS
            )),
            'outputTokens' => $this->tokens->read($usage['output_tokens'] ?? null),
        ];

        $stop = $fields['stop_reason'] ?? null;
        if (is_string($stop) && isset(self::STOP_ENDINGS[$stop])) {
            return $reading + ['ending' => $this->endings->create(...self::STOP_ENDINGS[$stop])];
        }
        if (!is_string($stop) || !isset(self::STOPS[$stop]) || ($fields['role'] ?? 'assistant') !== 'assistant') {
            return $reading + ['ending' => $this->malformed(ProtocolReasonInterface::UNREADABLE_BODY)];
        }
        $stop = self::STOPS[$stop];
        $content = $this->project($fields['content'] ?? null);
        if ($content === null) {
            $reason = $stop === ConversationResultInterface::STOP_MAX_TOKENS
                ? ProtocolReasonInterface::CUT_OFF
                : ProtocolReasonInterface::UNREADABLE_BODY;

            return $reading + ['ending' => $this->malformed($reason)];
        }
        $ending = $this->ending($stop, $content);
        if ($ending !== null) {
            return $reading + ['ending' => $ending];
        }
        if ($credential !== '' && $this->echoedCredential($content, $credential)) {
            return $reading + ['ending' => $this->malformed(ProtocolReasonInterface::ECHOED_CREDENTIAL)];
        }

        return $reading + ['ending' => null, 'stop' => $stop, 'content' => $content];
    }

    /**
     * Project an entire assistant turn, retaining block order and only fields the Messages API can replay.
     *
     * @param mixed $content
     * @return Content|null
     */
    public function project(mixed $content): ?array
    {
        if (!is_array($content) || !array_is_list($content)) {
            return null;
        }

        $read = ['text' => '', 'calls' => [], 'blocks' => []];
        $readers = [
            'text' => $this->textBlock(...),
            'tool_use' => $this->toolBlock(...),
            'thinking' => $this->thinkingBlock(...),
            'redacted_thinking' => $this->redactedBlock(...),
        ];
        foreach ($content as $entry) {
            $fields = $entry instanceof stdClass ? get_object_vars($entry) : $entry;
            $type = is_array($fields) ? ($fields['type'] ?? null) : null;
            if (!is_array($fields) || !is_string($type) || !isset($readers[$type])) {
                return null;
            }
            $block = $readers[$type]($fields);
            if ($block === null) {
                return null;
            }
            $read['text'] .= $block['text'] ?? '';
            if (isset($block['call'])) {
                $read['calls'][] = $block['call'];
            }
            $read['blocks'][] = $block['wire'];
        }

        return $read;
    }

    /**
     * Read a visible text block.
     *
     * @param array<mixed> $fields
     * @return array{wire:array{type:'text',text:string},text:string}|null
     */
    private function textBlock(array $fields): ?array
    {
        $text = $fields['text'] ?? null;

        return is_string($text) ? ['wire' => ['type' => 'text', 'text' => $text], 'text' => $text] : null;
    }

    /**
     * Read an object-valued tool call.
     *
     * @param array<mixed> $fields
     * @return array{wire:array{type:'tool_use',id:string,name:string,input:stdClass},call:ConversationToolCall}|null
     */
    private function toolBlock(array $fields): ?array
    {
        $id = $fields['id'] ?? null;
        $name = $fields['name'] ?? null;
        $input = $fields['input'] ?? null;
        if (!is_string($id) || !is_string($name) || !$input instanceof stdClass) {
            return null;
        }
        $call = ['id' => $id, 'name' => $name, 'input' => $input];

        return ['wire' => ['type' => 'tool_use'] + $call, 'call' => $call];
    }

    /**
     * Retain signed thinking for continuation.
     *
     * @param array<mixed> $fields
     * @return array{wire:array{type:'thinking',thinking:string,signature:string}}|null
     */
    private function thinkingBlock(array $fields): ?array
    {
        $thinking = $fields['thinking'] ?? null;
        $signature = $fields['signature'] ?? null;
        if (!is_string($thinking) || !is_string($signature) || $signature === '') {
            return null;
        }

        return ['wire' => ['type' => 'thinking', 'thinking' => $thinking, 'signature' => $signature]];
    }

    /**
     * Retain opaque redacted thinking for continuation.
     *
     * @param array<mixed> $fields
     * @return array{wire:array{type:'redacted_thinking',data:string}}|null
     */
    private function redactedBlock(array $fields): ?array
    {
        $data = $fields['data'] ?? null;

        return is_string($data) && $data !== '' ? ['wire' => ['type' => 'redacted_thinking', 'data' => $data]] : null;
    }

    /**
     * Identify an incomplete or inconsistent assistant turn.
     *
     * @param string $stop
     * @param Content $content
     * @return ExchangeEndingInterface|null
     */
    private function ending(string $stop, array $content): ?ExchangeEndingInterface
    {
        $hasCalls = $content['calls'] !== [];
        $hasText = trim($content['text']) !== '';
        if ($stop === ConversationResultInterface::STOP_MAX_TOKENS && ($hasCalls || !$hasText)) {
            return $this->malformed(ProtocolReasonInterface::CUT_OFF);
        }
        if (($stop === ConversationResultInterface::STOP_TOOL_USE) !== $hasCalls) {
            return $this->malformed(ProtocolReasonInterface::UNREADABLE_BODY);
        }
        if (!$hasCalls && !$hasText) {
            return $this->malformed(ProtocolReasonInterface::NO_TEXT);
        }

        return null;
    }

    /**
     * End an exchange with an unusable answer.
     *
     * @param string $reason
     * @return ExchangeEndingInterface
     */
    private function malformed(string $reason): ExchangeEndingInterface
    {
        return $this->endings->create(Outcome::Malformed, $reason);
    }

    /**
     * Read the top-level fields of a JSON message.
     *
     * @param string $body
     * @return array<mixed>
     */
    private function decode(string $body): array
    {
        try {
            $decoded = json_decode(
                $body,
                false,
                AnswerReader::MAX_BODY_DEPTH,
                JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING
            );
        } catch (JsonException) {
            return [];
        }

        return $decoded instanceof stdClass ? get_object_vars($decoded) : [];
    }

    /**
     * Use the reported model when its name is safe to show.
     *
     * @param mixed $value
     * @param string $askedModel
     * @param string $credential
     * @return string
     */
    private function model(mixed $value, string $askedModel, #[\SensitiveParameter] string $credential): string
    {
        if (!is_string($value) || preg_match(ProviderInterface::MODEL_PATTERN, $value) !== 1
            || ($credential !== '' && str_contains($value, $credential))
        ) {
            return $askedModel;
        }

        return $value;
    }

    /**
     * Identify credential echoes in visible text, calls or continuation blocks.
     *
     * @param Content $content
     * @param string $credential
     * @return bool
     */
    private function echoedCredential(array $content, #[\SensitiveParameter] string $credential): bool
    {
        if (str_contains($content['text'], $credential)) {
            return true;
        }
        foreach ($content['blocks'] as $block) {
            unset($block['type']);
            if ($this->containsCredential(array_values($block), $credential)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inspect decoded strings and keys, including nested tool arguments.
     *
     * @param mixed $value
     * @param string $credential
     * @return bool
     */
    private function containsCredential(mixed $value, #[\SensitiveParameter] string $credential): bool
    {
        if (is_string($value)) {
            return str_contains($value, $credential);
        }
        $members = $value instanceof stdClass ? get_object_vars($value) : $value;
        if (!is_array($members)) {
            return false;
        }
        foreach ($members as $key => $member) {
            if ((is_string($key) && str_contains($key, $credential))
                || $this->containsCredential($member, $credential)
            ) {
                return true;
            }
        }

        return false;
    }
}
