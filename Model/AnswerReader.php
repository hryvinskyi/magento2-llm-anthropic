<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Api\Data\ProviderInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingInterface;
use Hryvinskyi\Llm\Api\Protocol\TokenCountsInterface;

/**
 * Reads a message answered with status 200:
 * `{"model": "…", "content": [{"type": "thinking", …}, {"type": "text", "text": "…"}], "stop_reason": "end_turn",
 * "usage": {"input_tokens": n, "cache_creation_input_tokens": n, "cache_read_input_tokens": n,
 * "output_tokens": n}}`.
 *
 * The body is decoded with a depth limit; what it holds is checked field by field, never cast. The stop reason is
 * read before the content, since a refused or cut-off answer may hold text that is not an answer. In this order:
 *
 * | what the body holds                                          | outcome · reason              |
 * |--------------------------------------------------------------|-------------------------------|
 * | `stop_reason` is `refusal`: a safety classifier declined     | refused · refusal             |
 * | `stop_reason` is `max_tokens`: cut off at the output cap     | malformed · cut_off           |
 * | `stop_reason` is `model_context_window_exceeded`             | malformed · context_exceeded  |
 * | `stop_reason` is `pause_turn`: a turn left unfinished        | malformed · unfinished        |
 * | the body is not a JSON object whose `content` is a list      | malformed · unreadable_body   |
 * | no `text` block holds a text other than white space          | malformed · no_text           |
 * | the text holds the connection's credential                   | malformed · echoed_credential |
 * | under a schema, the text is not a JSON object                | malformed · not_json          |
 * | otherwise                                                    | answered                      |
 *
 * - The text is every `text` block's text, in order; `thinking` and `redacted_thinking` blocks are not part of
 *   the answer and are skipped, as is any other block. Any other stop reason (`end_turn`, `stop_sequence`,
 *   `tool_use`, none) lets the text be read.
 * - Under a schema the text is only decoded (with a depth limit, big integers kept as strings): whether the data
 *   matches the schema is the core's check, made on every answer.
 * - A token count is kept as the core's token counts keep one (an integer the call journal can hold, else 0).
 *   The input is the sum of `input_tokens` and the two cache counts, which the service bills together, kept
 *   within what the journal holds; the output is `output_tokens`, thinking included. It is read from every 200
 *   body, so a call the service billed is counted even when its answer cannot be used.
 * - Every reason but `context_exceeded` is one protocols share (ProtocolReasonInterface).
 * - The model is the one the body names when it fits the core's model-name grammar and does not hold the
 *   connection's credential, else the one asked for: the name is printed in the admin and kept in the call
 *   journal, so nothing else is taken from the wire for a person to see, and a service that echoes the key
 *   cannot put it there. For the same reason an answer whose text holds the credential is never handed on.
 *
 * @phpstan-type Reading array{
 *     ending: ExchangeEndingInterface|null,
 *     text: string,
 *     data: array<string, mixed>|null,
 *     inputTokens: int,
 *     outputTokens: int,
 *     model: string
 * }
 */
class AnswerReader
{
    /**
     * `malformed`: the request and the answer together passed the model's context window
     */
    public const REASON_CONTEXT_EXCEEDED = 'context_exceeded';

    /**
     * Nesting the decoder accepts in a body: the answer itself is a text, three levels down
     */
    public const MAX_BODY_DEPTH = 32;

    /**
     * Nesting the decoder accepts in a schema-bound text: a schema nests at most six levels
     */
    public const MAX_TEXT_DEPTH = 16;

    /**
     * The stop reasons that end a writing without an answer; any other lets the text be read
     */
    private const STOP_ENDINGS = [
        'refusal' => [Outcome::Refused, ProtocolReasonInterface::REFUSAL],
        'max_tokens' => [Outcome::Malformed, ProtocolReasonInterface::CUT_OFF],
        'model_context_window_exceeded' => [Outcome::Malformed, self::REASON_CONTEXT_EXCEEDED],
        'pause_turn' => [Outcome::Malformed, ProtocolReasonInterface::UNFINISHED],
    ];

    /**
     * The usage fields that count the input; the service bills their sum
     */
    private const INPUT_COUNTS = ['input_tokens', 'cache_creation_input_tokens', 'cache_read_input_tokens'];

    private const TEXT_BLOCK = 'text';
    private const JSON_WHITESPACE = " \t\n\r";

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
     * What a body says: how it ends the writing (null when answered), the text and data, the tokens and the model
     *
     * @param string $body
     * @param bool $schemaBound whether the request had a schema
     * @param string $askedModel
     * @param string $credential the connection's, which neither the text nor an echoed model may hold
     * @return Reading
     */
    public function read(
        string $body,
        bool $schemaBound,
        string $askedModel,
        #[\SensitiveParameter] string $credential
    ): array {
        $fields = $this->fields($this->decoded($body, self::MAX_BODY_DEPTH, false));
        $usage = $this->fields($fields['usage'] ?? null);
        $reading = [
            'ending' => null,
            'text' => '',
            'data' => null,
            'inputTokens' => $this->inputTokens($usage),
            'outputTokens' => $this->tokens->read($usage['output_tokens'] ?? null),
            'model' => $this->model($fields['model'] ?? null, $askedModel, $credential),
        ];

        $stop = $fields['stop_reason'] ?? null;
        if (is_string($stop) && isset(self::STOP_ENDINGS[$stop])) {
            return ['ending' => $this->ending(...self::STOP_ENDINGS[$stop])] + $reading;
        }
        $content = $fields['content'] ?? null;
        if (!is_array($content)) {
            return ['ending' => $this->ending(Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY)] + $reading;
        }

        return $this->answer($this->text($content), $schemaBound, $credential, $reading);
    }

    /**
     * The reading completed with the answer's text, or with how it ends the writing
     *
     * @param string $text
     * @param bool $schemaBound
     * @param string $credential
     * @param Reading $reading
     * @return Reading
     */
    private function answer(
        string $text,
        bool $schemaBound,
        #[\SensitiveParameter] string $credential,
        array $reading
    ): array {
        if (trim($text) === '') {
            return ['ending' => $this->ending(Outcome::Malformed, ProtocolReasonInterface::NO_TEXT)] + $reading;
        }
        if ($credential !== '' && str_contains($text, $credential)) {
            $ending = $this->ending(Outcome::Malformed, ProtocolReasonInterface::ECHOED_CREDENTIAL);

            return ['ending' => $ending] + $reading;
        }
        if (!$schemaBound) {
            return ['text' => $text] + $reading;
        }
        $data = $this->jsonObject($text);
        if ($data === null) {
            return ['ending' => $this->ending(Outcome::Malformed, ProtocolReasonInterface::NOT_JSON)] + $reading;
        }

        return ['text' => $text, 'data' => $data] + $reading;
    }

    /**
     * The text of every text block of the content, in order
     *
     * @param array<mixed> $content
     * @return string
     */
    private function text(array $content): string
    {
        $text = '';
        foreach ($content as $block) {
            $said = $this->fields($block);
            $blockText = $said['text'] ?? null;
            if (($said['type'] ?? null) === self::TEXT_BLOCK && is_string($blockText)) {
                $text .= $blockText;
            }
        }

        return $text;
    }

    /**
     * A text decoded as a JSON object, its members by name; null when it is anything else
     *
     * @param string $text
     * @return array<string, mixed>|null
     */
    private function jsonObject(string $text): ?array
    {
        if (!str_starts_with(ltrim($text, self::JSON_WHITESPACE), '{')) {
            return null;
        }
        $decoded = $this->decoded($text, self::MAX_TEXT_DEPTH, true);
        if (!is_array($decoded)) {
            return null;
        }

        return array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
    }

    /**
     * The model a body names when it may be shown, else the one asked for
     *
     * @param mixed $echoed
     * @param string $askedModel
     * @param string $credential
     * @return string
     */
    private function model(mixed $echoed, string $askedModel, #[\SensitiveParameter] string $credential): string
    {
        if (!is_string($echoed) || preg_match(ProviderInterface::MODEL_PATTERN, $echoed) !== 1) {
            return $askedModel;
        }

        return $credential !== '' && str_contains($echoed, $credential) ? $askedModel : $echoed;
    }

    /**
     * The input tokens: the sum of the counts the service bills as input, within what the call journal holds
     *
     * @param array<mixed> $usage
     * @return int
     */
    private function inputTokens(array $usage): int
    {
        return $this->tokens->sum(array_map(
            static fn (string $field): mixed => $usage[$field] ?? null,
            self::INPUT_COUNTS
        ));
    }

    /**
     * A JSON text decoded; null when it is not JSON within the depth limit
     *
     * @param string $json
     * @param positive-int $depth
     * @param bool $associative objects as arrays rather than as objects
     * @return mixed
     */
    private function decoded(string $json, int $depth, bool $associative): mixed
    {
        try {
            return json_decode($json, $associative, $depth, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * The fields of a JSON object by name; none for anything else
     *
     * @param mixed $value
     * @return array<mixed>
     */
    private function fields(mixed $value): array
    {
        return $value instanceof \stdClass ? get_object_vars($value) : [];
    }

    /**
     * How the body ends the writing
     *
     * @param Outcome $outcome
     * @param string $reason
     * @return ExchangeEndingInterface
     */
    private function ending(Outcome $outcome, string $reason): ExchangeEndingInterface
    {
        return $this->endings->create($outcome, $reason);
    }
}
