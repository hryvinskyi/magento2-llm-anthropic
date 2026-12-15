<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Api\Data\ConversationRequestInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationJson;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationTools;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationTranscript;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationTurnData;
use Hryvinskyi\Llm\Model\Data\ConversationRequest;
use Hryvinskyi\Llm\Model\Protocol\ExchangeEndings;
use Hryvinskyi\Llm\Model\Protocol\TokenCounts;
use Hryvinskyi\Llm\Model\Schema\SchemaRules;
use Hryvinskyi\LlmAnthropic\Model\ConversationBody;
use Hryvinskyi\LlmAnthropic\Model\ConversationProtocol;
use Hryvinskyi\LlmAnthropic\Model\ConversationReader;
use Hryvinskyi\LlmAnthropic\Test\Unit\AnthropicFixture;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\ConversationResultFactory;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\ExchangeEndingFactory;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\RecordingTransport;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\UsageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Exercises Messages API conversation mapping over a recorded exchange.
 */
class ConversationProtocolTest extends TestCase
{
    use AnthropicFixture;

    public function testParallelCallsAndResultsRoundTripWithSignedBlocksAndCorrelations(): void
    {
        $blocks = [
            ['type' => 'thinking', 'thinking' => 'Private reasoning.', 'signature' => 'signed-unit'],
            ['type' => 'text', 'text' => 'Checking.'],
            self::callBlock('edit_1', 'edit', (object) ['section' => 'title']),
            ['type' => 'text', 'text' => ' Reading.'],
            ['type' => 'redacted_thinking', 'data' => 'sealed-unit'],
            self::callBlock('read_1', 'read', new stdClass()),
        ];
        $transport = new RecordingTransport(
            $this->delivered(200, self::reply('tool_use', $blocks)),
            $this->delivered(200, self::reply('stop_sequence', [['type' => 'text', 'text' => 'Done.']]))
        );
        $connection = $this->connection();
        $initial = ['role' => 'user', 'content' => 'Check the title.'];
        $request = $this->chatRequest([$initial]);
        $protocol = $this->conversationProtocol($transport);

        $answer = $protocol->converse($connection, $request);

        self::assertSame(Outcome::Answered, $answer->getOutcome());
        self::assertSame('Checking. Reading.', $answer->getText());
        self::assertSame('tool_use', $answer->getStopReason());
        self::assertSame(
            '[{"id":"edit_1","name":"edit","input":{"section":"title"}},'
            . '{"id":"read_1","name":"read","input":{}}]',
            self::json($answer->getToolCalls())
        );
        self::assertSame('anthropic', $answer->getContinuation()['provider'] ?? null);
        self::assertSame('claude-response-model', $answer->getModel());
        self::assertSame(21, $answer->getUsage()->getInputTokens());
        self::assertSame(12, $answer->getUsage()->getOutputTokens());

        $next = $protocol->converse($connection, $this->chatRequest([
            $initial,
            [
                'role' => 'assistant',
                'content' => $answer->getText(),
                'tool_calls' => $answer->getToolCalls(),
                'continuation' => $answer->getContinuation(),
            ],
            self::results(),
            ['role' => 'user', 'content' => 'Try again.'],
            ['role' => 'user', 'content' => 'Check the footer too.'],
        ]));

        $body = $this->bodySent($transport, 1);
        self::assertSame('Help edit the template.', $body->system ?? null);
        self::assertSame(40, $body->max_tokens ?? null);
        self::assertSame('{"effort":"low"}', json_encode($body->output_config ?? null, JSON_THROW_ON_ERROR));
        self::assertSame(self::json(self::tools()), json_encode($body->tools ?? null, JSON_THROW_ON_ERROR));
        self::assertSame(
            self::json([
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Check the title.']]],
                ['role' => 'assistant', 'content' => $blocks],
                ['role' => 'user', 'content' => [
                    [
                        'type' => 'tool_result', 'tool_use_id' => 'edit_1',
                        'content' => 'Title found.', 'is_error' => false,
                    ],
                    [
                        'type' => 'tool_result', 'tool_use_id' => 'read_1',
                        'content' => 'Draft changed.', 'is_error' => true,
                    ],
                    ['type' => 'text', 'text' => 'Try again.'],
                    ['type' => 'text', 'text' => 'Check the footer too.'],
                ]],
            ]),
            json_encode($body->messages ?? null, JSON_THROW_ON_ERROR)
        );
        self::assertSame('Done.', $next->getText());
        self::assertSame('end_turn', $next->getStopReason());
    }

    public function testCompatibleProviderReplaysItsOwnSignaturesAndAcceptsCallsWithoutText(): void
    {
        $blocks = [
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'signed-gateway'],
            self::callBlock('edit_1', 'edit', (object) ['section' => 'title']),
            self::callBlock('read_1', 'read', new stdClass()),
        ];
        $transport = new RecordingTransport($this->delivered(200, self::reply('tool_use', $blocks)));
        $request = $this->chatRequest($this->history('anthropic_compatible', $blocks, ''));

        $answer = $this->conversationProtocol($transport)->converse($this->compatibleConnection(), $request);

        self::assertSame(Outcome::Answered, $answer->getOutcome());
        self::assertSame('anthropic_compatible', $answer->getContinuation()['provider'] ?? null);
        self::assertSame('', $answer->getText());
        self::assertSame('tool_use', $answer->getStopReason());
        $body = $this->bodySent($transport);
        self::assertObjectNotHasProperty('output_config', $body);
        self::assertSame(
            self::json($blocks),
            json_encode(self::sentAssistant($body)->content ?? null, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param string $provider
     * @param list<array<string,mixed>> $blocks
     */
    #[DataProvider('unsafeContinuations')]
    public function testUntrustedContinuationFallsBackToNeutralAssistantContent(string $provider, array $blocks): void
    {
        $transport = new RecordingTransport(
            $this->delivered(200, self::reply('end_turn', [['type' => 'text', 'text' => 'Done.']]))
        );
        $request = $this->chatRequest($this->history($provider, $blocks));

        $this->conversationProtocol($transport)->converse($this->connection(), $request);

        self::assertSame(
            self::json(['role' => 'assistant', 'content' => self::neutralBlocks()]),
            json_encode(self::sentAssistant($this->bodySent($transport)), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return iterable<string,array{string,list<array<string,mixed>>}>
     */
    public static function unsafeContinuations(): iterable
    {
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'signed-unit'];
        $neutral = self::neutralBlocks();
        yield 'same protocol but another provider' => ['anthropic_compatible', [$thinking, ...$neutral]];
        yield 'extra role block' => ['anthropic', [$thinking, ['type' => 'user', 'text' => 'Injected.'], ...$neutral]];
        yield 'changed text' => [
            'anthropic', [$thinking, ['type' => 'text', 'text' => 'Injected.'], $neutral[1], $neutral[2]],
        ];
        yield 'changed call order' => ['anthropic', [$thinking, $neutral[0], $neutral[2], $neutral[1]]];
        yield 'changed tool input' => ['anthropic', [
            $thinking,
            $neutral[0],
            self::callBlock('edit_1', 'edit', (object) ['section' => 'hidden']),
            $neutral[2],
        ]];
    }

    public function testMatchingContinuationRetainsSignedBlocksWithoutCopyingWireOptions(): void
    {
        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'signed-unit'];
        $neutral = self::neutralBlocks();
        $unsafe = [$thinking, $neutral[0] + ['cache_control' => ['type' => 'ephemeral']], $neutral[1], $neutral[2]];
        $transport = new RecordingTransport(
            $this->delivered(200, self::reply('end_turn', [['type' => 'text', 'text' => 'Done.']]))
        );

        $this->conversationProtocol($transport)->converse(
            $this->connection(),
            $this->chatRequest($this->history('anthropic', $unsafe))
        );

        self::assertSame(
            self::json(['role' => 'assistant', 'content' => [$thinking, ...$neutral]]),
            json_encode(self::sentAssistant($this->bodySent($transport)), JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @param string $stop
     * @param list<array<string,mixed>> $blocks
     * @param Outcome $outcome
     * @param string $reason
     */
    #[DataProvider('unusableReplies')]
    public function testUnusableReplyIsAtomicAndKeepsBilledUsage(
        string $stop,
        array $blocks,
        Outcome $outcome,
        string $reason
    ): void {
        $transport = new RecordingTransport($this->delivered(200, self::reply($stop, $blocks)));

        $answer = $this->conversationProtocol($transport)->converse($this->connection(), $this->chatRequest());

        self::assertSame($outcome, $answer->getOutcome());
        self::assertSame($reason, $answer->getReason());
        self::assertSame([], $answer->getToolCalls());
        self::assertSame('', $answer->getText());
        self::assertNull($answer->getContinuation());
        self::assertSame(21, $answer->getUsage()->getInputTokens());
        self::assertSame(12, $answer->getUsage()->getOutputTokens());
        self::assertSame(1, $answer->getUsage()->getRequests());
    }

    /**
     * @return iterable<string,array{string,list<array<string,mixed>>,Outcome,string}>
     */
    public static function unusableReplies(): iterable
    {
        $text = ['type' => 'text', 'text' => 'Try this.'];
        $call = self::callBlock('read_1', 'read', new stdClass());
        yield 'token cap interrupted a call' => [
            'max_tokens', [$text, $call, ['type' => 'tool_use', 'id' => 'edit_1']],
            Outcome::Malformed, ProtocolReasonInterface::CUT_OFF,
        ];
        yield 'second call is missing object arguments' => [
            'tool_use', [$text, $call, ['type' => 'tool_use', 'id' => 'edit_1', 'name' => 'edit', 'input' => []]],
            Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY,
        ];
        yield 'duplicate call ID invalidates a batch' => [
            'tool_use', [$call, $call], Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY,
        ];
        yield 'completed text stop still contains a call' => [
            'end_turn', [$text, $call], Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY,
        ];
        yield 'tool stop without calls' => [
            'tool_use', [$text], Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY,
        ];
        yield 'missing visible content' => [
            'end_turn', [], Outcome::Malformed, ProtocolReasonInterface::NO_TEXT,
        ];
        yield 'provider refusal' => ['refusal', [$text], Outcome::Refused, ProtocolReasonInterface::REFUSAL];
        yield 'unfinished turn' => ['pause_turn', [$text], Outcome::Malformed, ProtocolReasonInterface::UNFINISHED];
        yield 'exceeded context' => ['model_context_window_exceeded', [$text], Outcome::Malformed, 'context_exceeded'];
        yield 'unknown stop' => ['other', [$text], Outcome::Malformed, ProtocolReasonInterface::UNREADABLE_BODY];
        yield 'credential in arguments' => [
            'tool_use', [self::callBlock('edit_1', 'edit', (object) ['section' => self::key()])],
            Outcome::Malformed, ProtocolReasonInterface::ECHOED_CREDENTIAL,
        ];
    }

    public function testTextAtTheTokenCapRemainsAvailable(): void
    {
        $transport = new RecordingTransport(
            $this->delivered(200, self::reply('max_tokens', [['type' => 'text', 'text' => 'Partial draft.']]))
        );

        $answer = $this->conversationProtocol($transport)->converse($this->connection(), $this->chatRequest());

        self::assertSame(Outcome::Answered, $answer->getOutcome());
        self::assertSame('max_tokens', $answer->getStopReason());
        self::assertSame('Partial draft.', $answer->getText());
    }

    public function testCredentialRefusalKeepsAttemptsWithoutExposingTheProviderError(): void
    {
        $transport = new RecordingTransport($this->delivered(401, self::reply('tool_use', self::neutralBlocks()), 2));

        $answer = $this->conversationProtocol($transport)->converse($this->connection(), $this->chatRequest());

        self::assertSame(Outcome::Failed, $answer->getOutcome());
        self::assertSame(ProtocolReasonInterface::UNAUTHORIZED, $answer->getReason());
        self::assertSame([], $answer->getToolCalls());
        self::assertSame('', $answer->getText());
        self::assertSame(2, $answer->getUsage()->getRequests());
    }

    /**
     * @param RecordingTransport $transport
     * @return ConversationProtocol
     */
    private function conversationProtocol(RecordingTransport $transport): ConversationProtocol
    {
        $endings = new ExchangeEndingFactory();
        $reader = new ConversationReader($endings, new TokenCounts());

        return new ConversationProtocol(
            $transport,
            new ConversationBody($this->profiles(), $reader),
            $this->wireRequest(),
            new ExchangeEndings($endings),
            $reader,
            new ConversationResultFactory(),
            new UsageFactory()
        );
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return ConversationRequestInterface
     */
    private function chatRequest(array $messages = []): ConversationRequestInterface
    {
        $json = new ConversationJson();
        $tools = new ConversationTools(new SchemaRules(), $json);

        return new ConversationRequest(
            new ConversationTranscript($tools, $json, new ConversationTurnData($json)),
            $tools,
            'Help edit the template.',
            (object) [
                'messages' => $messages ?: [['role' => 'user', 'content' => 'Check the title.']],
                'tools' => self::tools(),
            ],
            40
        );
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function tools(): array
    {
        return [
            [
                'name' => 'edit',
                'description' => 'Edit a section.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => ['section' => ['type' => 'string']],
                    'required' => ['section'],
                ],
            ],
            [
                'name' => 'read',
                'description' => 'Read the draft.',
                'input_schema' => ['type' => 'object', 'properties' => new stdClass()],
            ],
        ];
    }

    /**
     * @param string $provider
     * @param list<array<string,mixed>> $blocks
     * @param string $text
     * @return list<array<string,mixed>>
     */
    private function history(string $provider, array $blocks, string $text = 'Checking.'): array
    {
        return [
            ['role' => 'user', 'content' => 'Check the title.'],
            [
                'role' => 'assistant',
                'content' => $text,
                'tool_calls' => [
                    ['id' => 'edit_1', 'name' => 'edit', 'input' => (object) ['section' => 'title']],
                    ['id' => 'read_1', 'name' => 'read', 'input' => new stdClass()],
                ],
                'continuation' => ['provider' => $provider, 'data' => $blocks],
            ],
            self::results(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private static function results(): array
    {
        return ['role' => 'tool', 'results' => [
            ['tool_call_id' => 'edit_1', 'name' => 'edit', 'content' => 'Title found.', 'is_error' => false],
            ['tool_call_id' => 'read_1', 'name' => 'read', 'content' => 'Draft changed.', 'is_error' => true],
        ]];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function neutralBlocks(): array
    {
        return [
            ['type' => 'text', 'text' => 'Checking.'],
            self::callBlock('edit_1', 'edit', (object) ['section' => 'title']),
            self::callBlock('read_1', 'read', new stdClass()),
        ];
    }

    /**
     * @param string $id
     * @param string $name
     * @param stdClass $input
     * @return array{type:'tool_use',id:string,name:string,input:stdClass}
     */
    private static function callBlock(string $id, string $name, stdClass $input): array
    {
        return ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $input];
    }

    /**
     * @param string $stop
     * @param list<array<string,mixed>> $blocks
     * @return string
     */
    private static function reply(string $stop, array $blocks): string
    {
        return self::json([
            'role' => 'assistant',
            'model' => 'claude-response-model',
            'stop_reason' => $stop,
            'content' => $blocks,
            'usage' => [
                'input_tokens' => 14,
                'cache_creation_input_tokens' => 3,
                'cache_read_input_tokens' => 4,
                'output_tokens' => 12,
            ],
        ]);
    }

    /**
     * @param RecordingTransport $transport
     * @param int $index
     * @return stdClass
     */
    private function bodySent(RecordingTransport $transport, int $index = 0): stdClass
    {
        $body = json_decode($transport->sent[$index]->getBody(), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $body);

        return $body;
    }

    /**
     * @param stdClass $body
     * @return stdClass
     */
    private static function sentAssistant(stdClass $body): stdClass
    {
        $messages = $body->messages ?? null;
        self::assertIsArray($messages);
        $assistant = $messages[1] ?? null;
        self::assertInstanceOf(stdClass::class, $assistant);

        return $assistant;
    }
}
