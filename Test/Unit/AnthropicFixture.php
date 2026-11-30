<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit;

use Hryvinskyi\Llm\Api\Data\Ability;
use Hryvinskyi\Llm\Api\Data\WritingRequestInterface;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpExchangeInterface;
use Hryvinskyi\Llm\Api\Protocol\TransportFailure;
use Hryvinskyi\Llm\Model\Data\Connection;
use Hryvinskyi\Llm\Model\Data\WritingRequest;
use Hryvinskyi\Llm\Model\Endpoint\EndpointRules;
use Hryvinskyi\Llm\Model\Protocol\ExchangeEndings;
use Hryvinskyi\Llm\Model\Protocol\TokenCounts;
use Hryvinskyi\Llm\Model\Provider\Provider;
use Hryvinskyi\Llm\Model\Schema\SchemaRules;
use Hryvinskyi\Llm\Model\Transport\HttpExchange;
use Hryvinskyi\LlmAnthropic\Model\AnswerReader;
use Hryvinskyi\LlmAnthropic\Model\MessagesBody;
use Hryvinskyi\LlmAnthropic\Model\MessagesProtocol;
use Hryvinskyi\LlmAnthropic\Model\ProviderProfiles;
use Hryvinskyi\LlmAnthropic\Model\SchemaMapping;
use Hryvinskyi\LlmAnthropic\Model\WireRequest;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\ExchangeEndingFactory;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\HttpRequestFactory;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\RecordingTransport;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\UsageFactory;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\WritingResultFactory;

/**
 * Builds the module's classes from their real collaborators and the core's own values, with a recording transport
 * in place of the network.
 *
 * Two connections: the hosted provider's (`https://api.anthropic.com/v1`, model `claude-haiku-5-5`, whose profile
 * asks for `low` effort and 1024 tokens of thinking headroom, as the module declares it) and a compatible
 * gateway's on this machine (headroom, no effort). Both carry key().
 */
trait AnthropicFixture
{
    /**
     * A credential no test may find anywhere but in the x-api-key header
     *
     * @return string
     */
    private static function key(): string
    {
        return 'sk-ant-unit-7c1f3a';
    }

    /**
     * The profiles as the module's di.xml declares them: numbers arrive as strings
     *
     * @return ProviderProfiles
     */
    private function profiles(): ProviderProfiles
    {
        return new ProviderProfiles([
            'anthropic' => ['effort' => 'low', 'thinking_headroom' => '1024'],
            'anthropic_compatible' => ['thinking_headroom' => '1024'],
        ]);
    }

    /**
     * The body builder
     *
     * @return MessagesBody
     */
    private function messagesBody(): MessagesBody
    {
        return new MessagesBody(new SchemaMapping(), $this->profiles());
    }

    /**
     * The request builder
     *
     * @return WireRequest
     */
    private function wireRequest(): WireRequest
    {
        return new WireRequest(new HttpRequestFactory());
    }

    /**
     * The adapter over a transport
     *
     * @param RecordingTransport $transport
     * @return MessagesProtocol
     */
    private function protocol(RecordingTransport $transport): MessagesProtocol
    {
        return new MessagesProtocol(
            $transport,
            $this->messagesBody(),
            $this->wireRequest(),
            new ExchangeEndings(new ExchangeEndingFactory()),
            new AnswerReader(new ExchangeEndingFactory(), new TokenCounts()),
            new WritingResultFactory(),
            new UsageFactory()
        );
    }

    /**
     * A connection to the hosted provider
     *
     * @param string $credential empty for key()
     * @param string $model
     * @return ConnectionInterface
     */
    private function connection(string $credential = '', string $model = 'claude-haiku-5-5'): ConnectionInterface
    {
        $provider = new Provider(
            new EndpointRules(),
            'anthropic',
            'Anthropic',
            'anthropic_messages',
            [Ability::Writing],
            'https://api.anthropic.com/v1',
            'claude-haiku-5-5',
            true,
            false
        );

        return new Connection(
            $provider,
            'https://api.anthropic.com/v1',
            $model,
            $credential !== '' ? $credential : self::key()
        );
    }

    /**
     * A connection to a compatible gateway on this machine
     *
     * @param string $model
     * @return ConnectionInterface
     */
    private function compatibleConnection(string $model = 'gateway-model'): ConnectionInterface
    {
        $provider = new Provider(
            new EndpointRules(),
            'anthropic_compatible',
            'Anthropic-compatible endpoint',
            'anthropic_messages',
            [Ability::Writing],
            '',
            '',
            true,
            true
        );

        return new Connection($provider, 'http://127.0.0.1:8080/v1', $model, self::key());
    }

    /**
     * A writing request
     *
     * @param array<string, mixed>|null $schema
     * @param string $input
     * @param int $maxOutputTokens
     * @return WritingRequestInterface
     */
    private function request(
        ?array $schema = null,
        string $input = 'The parcel arrived late and the box was crushed.',
        int $maxOutputTokens = 300
    ): WritingRequestInterface {
        return new WritingRequest(
            new SchemaRules(),
            'Summarise the customer message in one sentence.',
            $input,
            $schema,
            $maxOutputTokens
        );
    }

    /**
     * A schema every property of which is required
     *
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string', 'description' => 'One sentence.'],
                'mood' => ['type' => 'string', 'enum' => ['calm', 'angry']],
            ],
            'required' => ['summary', 'mood'],
            'additionalProperties' => false,
        ];
    }

    /**
     * A schema with an optional property, which the output format takes
     *
     * @return array<string, mixed>
     */
    private static function optionalSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'note' => ['type' => 'string'],
            ],
            'required' => ['summary'],
        ];
    }

    /**
     * A schema with more optional properties than one request's output format takes
     *
     * @return array<string, mixed>
     */
    private static function overOptionalSchema(): array
    {
        $properties = [];
        for ($index = 1; $index <= 25; $index++) {
            $properties['field_' . $index] = ['type' => 'string'];
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    /**
     * The body the hosted provider is sent for request(), up to its output configuration
     *
     * @return string
     */
    private static function hostedBodyStart(): string
    {
        return '{"model":"claude-haiku-5-5","max_tokens":1324,'
            . '"system":"Summarise the customer message in one sentence.",'
            . '"messages":[{"role":"user","content":"The parcel arrived late and the box was crushed."}],'
            . '"output_config":{"effort":"low"';
    }

    /**
     * A message as the service answers it
     *
     * @param mixed $text the text block's text; null for no text block
     * @param string $stopReason
     * @param array<string, mixed>|null $usage
     * @param string $model
     * @return string
     */
    private static function message(
        mixed $text,
        string $stopReason = 'end_turn',
        ?array $usage = ['input_tokens' => 41, 'output_tokens' => 12],
        string $model = 'claude-haiku-5-5'
    ): string {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-unit']];
        if ($text !== null) {
            $content[] = ['type' => 'text', 'text' => $text];
        }
        $answer = [
            'id' => 'msg_unit',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => null,
        ];
        if ($usage !== null) {
            $answer['usage'] = $usage;
        }

        return self::json($answer);
    }

    /**
     * An exchange the transport received in full
     *
     * @param int $status
     * @param string $body
     * @param int $attempts
     * @return HttpExchangeInterface
     */
    private function delivered(int $status, string $body, int $attempts = 1): HttpExchangeInterface
    {
        return new HttpExchange($status, $body, ['content-type' => 'application/json'], $attempts, 'status ' . $status);
    }

    /**
     * An exchange the transport could not complete
     *
     * @param TransportFailure $failure
     * @param int $attempts
     * @return HttpExchangeInterface
     */
    private function failed(TransportFailure $failure, int $attempts = 1): HttpExchangeInterface
    {
        return new HttpExchange(0, '', [], $attempts, $failure->value, $failure);
    }

    /**
     * A JSON document
     *
     * @param array<mixed> $value
     * @return string
     */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
