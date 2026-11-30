<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultInterface;
use Hryvinskyi\Llm\Api\Exception\InvalidRequestException;
use Hryvinskyi\Llm\Api\Protocol\HttpMethod;
use Hryvinskyi\Llm\Api\Protocol\TransportFailure;
use Hryvinskyi\LlmAnthropic\Model\AnswerReader;
use Hryvinskyi\LlmAnthropic\Test\Unit\AnthropicFixture;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\RecordingTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The adapter against a recording transport: what it sends for each kind of request, and how every exchange ends a
 * writing — always as an outcome with a reason code, never with the credential anywhere but the x-api-key header
 */
class MessagesProtocolTest extends TestCase
{
    use AnthropicFixture;

    public function testAFreeTextWritingIsSentAndAnswered(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('The parcel came late, crushed.')));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertCount(1, $transport->sent);
        $sent = $transport->sent[0];
        self::assertSame(HttpMethod::Post, $sent->getMethod());
        self::assertSame('https://api.anthropic.com/v1', $sent->getConnection()->getEndpoint());
        self::assertSame('/messages', $sent->getPath());
        self::assertSame(120, $sent->getTotalSeconds());
        self::assertSame([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'anthropic-version' => '2026-10-21',
            'x-api-key' => self::key(),
        ], $sent->getHeaders());
        self::assertSame(self::hostedBodyStart() . '}}', $sent->getBody());
        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('', $result->getReason());
        self::assertSame('The parcel came late, crushed.', $result->getText());
        self::assertNull($result->getData());
        self::assertSame(41, $result->getUsage()->getInputTokens());
        self::assertSame(12, $result->getUsage()->getOutputTokens());
        self::assertSame(1, $result->getUsage()->getRequests());
        self::assertSame('anthropic', $result->getProvider());
        self::assertSame('claude-haiku-5-5', $result->getModel());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    public function testASchemaBoundWritingIsSentWithTheOutputFormatAndItsTextDecoded(): void
    {
        $text = '{"summary":"A late, crushed parcel.","mood":"angry"}';
        $transport = new RecordingTransport($this->delivered(200, self::message($text), 2));

        $result = $this->protocol($transport)->write($this->connection(), $this->request(self::schema()));

        self::assertSame(
            self::hostedBodyStart() . ','
            . '"format":{"type":"json_schema","schema":{'
            . '"type":"object","properties":{'
            . '"summary":{"type":"string","description":"One sentence."},'
            . '"mood":{"type":"string","enum":["calm","angry"]}},'
            . '"required":["summary","mood"],"additionalProperties":false}}}}',
            $transport->sent[0]->getBody()
        );
        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame($text, $result->getText());
        self::assertSame(['summary' => 'A late, crushed parcel.', 'mood' => 'angry'], $result->getData());
        self::assertSame(2, $result->getUsage()->getRequests(), 'Every attempt of the transport is a request.');
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    public function testASchemaSpelledOutInTheInstructionsIsAnsweredTheSameWay(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message(" \n{\"field_1\":\"Late.\"}")));

        $result = $this->protocol($transport)->write($this->connection(), $this->request(self::overOptionalSchema()));

        self::assertStringNotContainsString('"format"', $transport->sent[0]->getBody());
        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame(['field_1' => 'Late.'], $result->getData());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    public function testDataIsOnlyDecodedTheCoreChecksItAgainstTheSchema(): void
    {
        $transport = new RecordingTransport($this->delivered(
            200,
            self::message('{"unexpected":12345678901234567890123,"7":true}')
        ));

        $result = $this->protocol($transport)->write($this->connection(), $this->request(self::schema()));

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame(['unexpected' => '12345678901234567890123', '7' => true], $result->getData());
    }

    public function testEveryTextBlockIsReadInOrderAndOtherBlocksAreSkipped(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::json([
            'model' => 'claude-haiku-5-5',
            'content' => [
                ['type' => 'redacted_thinking', 'data' => 'opaque'],
                ['type' => 'text', 'text' => 'The parcel '],
                ['type' => 'thinking', 'thinking' => 'not the answer', 'signature' => 'sig'],
                ['type' => 'text', 'text' => 'came late.'],
                ['type' => 'text', 'text' => 7],
                'a string',
            ],
            'stop_reason' => 'end_turn',
        ])));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('The parcel came late.', $result->getText());
    }

    public function testACompatibleGatewayIsAskedAtItsOwnAddress(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Done.', 'end_turn', null, '')));

        $result = $this->protocol($transport)->write($this->compatibleConnection(), $this->request());

        self::assertSame('http://127.0.0.1:8080/v1', $transport->sent[0]->getConnection()->getEndpoint());
        self::assertSame('/messages', $transport->sent[0]->getPath());
        self::assertSame('2026-10-21', $transport->sent[0]->getHeaders()['anthropic-version'] ?? null);
        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('anthropic_compatible', $result->getProvider());
        self::assertSame('gateway-model', $result->getModel());
        self::assertSame(0, $result->getUsage()->getInputTokens());
        self::assertSame(0, $result->getUsage()->getOutputTokens());
    }

    #[DataProvider('everyEnding')]
    public function testEveryExchangeThatIsNotAnAnswerEndsTheWritingWithItsOutcome(
        ?TransportFailure $failure,
        int $status,
        string $body,
        int $attempts,
        Outcome $expected,
        string $reason,
        int $inputTokens
    ): void {
        $transport = new RecordingTransport(
            $failure === null ? $this->delivered($status, $body, $attempts) : $this->failed($failure, $attempts)
        );

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame($expected, $result->getOutcome());
        self::assertSame($reason, $result->getReason());
        self::assertSame('', $result->getText());
        self::assertNull($result->getData());
        self::assertSame($attempts, $result->getUsage()->getRequests());
        self::assertSame($inputTokens, $result->getUsage()->getInputTokens());
        self::assertSame('anthropic', $result->getProvider());
        self::assertSame('claude-haiku-5-5', $result->getModel());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    /**
     * @return array<string, array{0: ?TransportFailure, 1: int, 2: string, 3: int, 4: Outcome, 5: string, 6: int}>
     */
    public static function everyEnding(): array
    {
        $echoingKey = '{"type":"error","error":{"type":"authentication_error",'
            . '"message":"invalid x-api-key: ' . self::key() . '"},"request_id":"req_unit"}';
        $body = static fn (mixed $content, string $stop = 'end_turn'): string => self::json([
            'model' => 'claude-haiku-5-5',
            'content' => $content,
            'stop_reason' => $stop,
            'usage' => ['input_tokens' => 41, 'output_tokens' => 12],
        ]);
        $text = static fn (mixed $text, string $stop = 'end_turn'): string => $body(
            [['type' => 'text', 'text' => $text]],
            $stop
        );

        return [
            'timeout' => [TransportFailure::Timeout, 0, '', 1, Outcome::TimedOut, 'timeout', 0],
            'connect' => [TransportFailure::Connect, 0, '', 2, Outcome::Failed, 'connect', 0],
            'refused address' => [TransportFailure::RefusedAddress, 0, '', 0, Outcome::Failed, 'refused_address', 0],
            'too large' => [TransportFailure::TooLarge, 0, '', 1, Outcome::Failed, 'too_large', 0],
            'protocol' => [TransportFailure::Protocol, 0, '', 1, Outcome::Failed, 'protocol', 0],
            'status 401 echoing the key' => [null, 401, $echoingKey, 1, Outcome::Failed, 'unauthorized', 0],
            'status 403' => [null, 403, '', 1, Outcome::Failed, 'unauthorized', 0],
            '429 after its retry' => [null, 429, '', 2, Outcome::Failed, 'rate_limited', 0],
            'status 400' => [
                null, 400, '{"type":"error","error":{"type":"invalid_request_error","message":"bad"}}', 1,
                Outcome::Failed, 'rejected', 0,
            ],
            'status 402' => [null, 402, '', 1, Outcome::Failed, 'rejected', 0],
            'status 404' => [null, 404, '', 1, Outcome::Failed, 'rejected', 0],
            'status 413' => [null, 413, '', 1, Outcome::Failed, 'rejected', 0],
            'status 500' => [null, 500, '', 1, Outcome::Failed, 'server_error', 0],
            '529 overloaded' => [null, 529, '', 1, Outcome::Failed, 'server_error', 0],
            '503 after its retry' => [null, 503, '', 2, Outcome::Failed, 'server_error', 0],
            'status 301' => [null, 301, '', 1, Outcome::Failed, 'server_error', 0],
            'status 204' => [null, 204, '', 1, Outcome::Failed, 'server_error', 0],
            '200, not JSON' => [
                null, 200, '<html>' . self::key() . '</html>', 1, Outcome::Malformed, 'unreadable_body', 0,
            ],
            '200, empty' => [null, 200, '', 1, Outcome::Malformed, 'unreadable_body', 0],
            '200, a list' => [null, 200, '[{"content":[]}]', 1, Outcome::Malformed, 'unreadable_body', 0],
            '200, no content' => [
                null, 200, '{"stop_reason":"end_turn","usage":{"input_tokens":41}}', 1, Outcome::Malformed,
                'unreadable_body', 41,
            ],
            '200, content as an object' => [
                null, 200, '{"content":{"0":{"type":"text","text":"Hi"}}}', 1, Outcome::Malformed,
                'unreadable_body', 0,
            ],
            '200, content as a string' => [null, 200, $body('Hi'), 1, Outcome::Malformed, 'unreadable_body', 41],
            '200, nested past the depth limit' => [
                null, 200, '{"content":' . str_repeat('[', 40) . str_repeat(']', 40) . '}', 1, Outcome::Malformed,
                'unreadable_body', 0,
            ],
            '200, a refusal' => [null, 200, $body([], 'refusal'), 1, Outcome::Refused, 'refusal', 41],
            '200, a refusal after some text' => [
                null, 200, $text('Here is', 'refusal'), 1, Outcome::Refused, 'refusal', 41,
            ],
            '200, a refusal without content' => [
                null, 200, '{"stop_reason":"refusal","stop_details":{"type":"refusal","category":"cyber"}}', 1,
                Outcome::Refused, 'refusal', 0,
            ],
            '200, cut off at the cap' => [
                null, 200, $text('The parcel', 'max_tokens'), 1, Outcome::Malformed, 'cut_off', 41,
            ],
            '200, cut off while thinking' => [
                null, 200, $body([['type' => 'thinking', 'thinking' => '', 'signature' => 's']], 'max_tokens'), 1,
                Outcome::Malformed, 'cut_off', 41,
            ],
            '200, the context window exceeded' => [
                null, 200, $text('The', 'model_context_window_exceeded'), 1, Outcome::Malformed,
                'context_exceeded', 41,
            ],
            '200, a turn left unfinished' => [
                null, 200, $text('The', 'pause_turn'), 1, Outcome::Malformed, 'unfinished', 41,
            ],
            '200, content empty' => [null, 200, $body([]), 1, Outcome::Malformed, 'no_text', 41],
            '200, thinking alone' => [
                null, 200, $body([['type' => 'thinking', 'thinking' => '', 'signature' => 's']]), 1,
                Outcome::Malformed, 'no_text', 41,
            ],
            '200, text empty' => [null, 200, $text(''), 1, Outcome::Malformed, 'no_text', 41],
            '200, text only white space' => [null, 200, $text(" \n\t"), 1, Outcome::Malformed, 'no_text', 41],
            '200, text not a string' => [null, 200, $text(['Hi']), 1, Outcome::Malformed, 'no_text', 41],
            '200, a block without a type' => [
                null, 200, $body([['text' => 'Hi']]), 1, Outcome::Malformed, 'no_text', 41,
            ],
            '200, text holding the key' => [
                null, 200, $text('Your key is ' . self::key()), 1, Outcome::Malformed, 'echoed_credential', 41,
            ],
        ];
    }

    #[DataProvider('textsThatAreNotAJsonObject')]
    public function testUnderASchemaATextThatIsNotAJsonObjectIsMalformed(string $text): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message($text)));

        $result = $this->protocol($transport)->write($this->connection(), $this->request(self::schema()));

        self::assertSame(Outcome::Malformed, $result->getOutcome());
        self::assertSame('not_json', $result->getReason());
        self::assertSame('', $result->getText());
        self::assertNull($result->getData());
        self::assertSame(41, $result->getUsage()->getInputTokens());
        self::assertSame(12, $result->getUsage()->getOutputTokens());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function textsThatAreNotAJsonObject(): array
    {
        return [
            'prose' => ['The parcel came late.'],
            'prose around an object' => ['Sure! {"summary":"Late.","mood":"angry"}'],
            'a fenced object' => ["```json\n{\"summary\":\"Late.\",\"mood\":\"angry\"}\n```"],
            'cut short' => ['{"summary":"Late.","mood":'],
            'a list' => ['[{"summary":"Late."}]'],
            'an empty list' => ['[]'],
            'a string' => ['"Late."'],
            'a number' => ['12'],
            'nested past the depth limit' => [
                '{"a":' . str_repeat('[', 20) . str_repeat(']', 20) . '}',
            ],
        ];
    }

    public function testAnEmptyJsonObjectIsDecodedAsEmptyData(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('{}')));

        $result = $this->protocol($transport)->write($this->connection(), $this->request(self::schema()));

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame([], $result->getData());
    }

    public function testMissingUsageCountsNoTokens(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Fine.', 'end_turn', null)));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame(0, $result->getUsage()->getInputTokens());
        self::assertSame(0, $result->getUsage()->getOutputTokens());
        self::assertSame(1, $result->getUsage()->getRequests());
    }

    public function testTheInputIsTheSumOfTheBilledInputCounts(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Fine.', 'end_turn', [
            'input_tokens' => 41,
            'cache_creation_input_tokens' => 2000,
            'cache_read_input_tokens' => 300,
            'output_tokens' => 12,
            'output_tokens_details' => ['thinking_tokens' => 9],
        ])));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(2341, $result->getUsage()->getInputTokens());
        self::assertSame(12, $result->getUsage()->getOutputTokens(), 'The output count already holds the thinking.');
    }

    public function testTheInputSumIsKeptAtWhatTheJournalHolds(): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Fine.', 'end_turn', [
            'input_tokens' => 4294967295,
            'cache_read_input_tokens' => 4294967295,
            'output_tokens' => 1,
        ])));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(4294967295, $result->getUsage()->getInputTokens());
    }

    /**
     * @param array<string, mixed> $usage
     */
    #[DataProvider('unreadableUsages')]
    public function testTokenCountsThatAreNotNonNegativeIntegersCountAsZero(array $usage): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Fine.', 'end_turn', $usage)));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(0, $result->getUsage()->getInputTokens());
        self::assertSame(0, $result->getUsage()->getOutputTokens());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableUsages(): array
    {
        return [
            'negative' => [['input_tokens' => -4, 'output_tokens' => -1]],
            'as strings' => [['input_tokens' => '41', 'output_tokens' => '12']],
            'as floats' => [['input_tokens' => 41.5, 'output_tokens' => 1.5]],
            'null cache counts' => [
                ['input_tokens' => null, 'cache_read_input_tokens' => null, 'output_tokens' => null],
            ],
            'above what the journal holds' => [['input_tokens' => 4294967296, 'output_tokens' => 4294967296]],
            'under other names' => [['prompt_tokens' => 41, 'completion_tokens' => 12]],
        ];
    }

    #[DataProvider('echoedModels')]
    public function testTheModelIsTakenFromTheAnswerOnlyWhenItFitsTheGrammar(string $echoed, string $expected): void
    {
        $transport = new RecordingTransport(
            $this->delivered(200, self::message('Fine.', 'end_turn', null, $echoed))
        );

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame($expected, $result->getModel());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function echoedModels(): array
    {
        return [
            'another model of the family' => ['claude-sonnet-5-5', 'claude-sonnet-5-5'],
            'with a slash, as a gateway names it' => ['anthropic/claude-haiku-5-5', 'anthropic/claude-haiku-5-5'],
            'with a colon and a dot' => ['vendor.claude:5', 'vendor.claude:5'],
            '128 characters' => [str_repeat('m', 128), str_repeat('m', 128)],
            '129 characters' => [str_repeat('m', 129), 'claude-haiku-5-5'],
            'with a space' => ['claude haiku', 'claude-haiku-5-5'],
            'with a tag' => ['<b>claude</b>', 'claude-haiku-5-5'],
            'empty' => ['', 'claude-haiku-5-5'],
            'the credential' => [self::key(), 'claude-haiku-5-5'],
            'holding the credential' => ['x-' . self::key(), 'claude-haiku-5-5'],
        ];
    }

    public function testAModelThatIsNotAStringIsNotTaken(): void
    {
        $transport = new RecordingTransport($this->delivered(
            200,
            '{"model":14,"content":[{"type":"text","text":"Fine."}],"stop_reason":"end_turn"}'
        ));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('claude-haiku-5-5', $result->getModel());
    }

    #[DataProvider('stopReasonsThatLetTheTextBeRead')]
    public function testAStopReasonWithoutAnEndingOfItsOwnLetsTheTextBeRead(string $stopReason): void
    {
        $transport = new RecordingTransport($this->delivered(200, self::message('Fine.', $stopReason)));

        $result = $this->protocol($transport)->write($this->connection(), $this->request());

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('Fine.', $result->getText());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function stopReasonsThatLetTheTextBeRead(): array
    {
        return [
            'end of turn' => ['end_turn'],
            'a stop sequence' => ['stop_sequence'],
            'a tool call' => ['tool_use'],
            'one the module does not know' => ['something_new'],
        ];
    }

    public function testASchemaThatCannotBeWrittenAsJsonFailsAndNothingIsSent(): void
    {
        $transport = new RecordingTransport();
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => "\xC3\x28"]]];

        $result = $this->protocol($transport)->write($this->connection(), $this->request($schema));

        self::assertSame(Outcome::Failed, $result->getOutcome());
        self::assertSame('unencodable_request', $result->getReason());
        self::assertSame([], $transport->sent);
        self::assertSame(0, $result->getUsage()->getRequests());
        self::assertSame('anthropic', $result->getProvider());
        $this->assertCredentialOnlyInTheHeader($transport, $result);
    }

    public function testACredentialThatCannotBeAHeaderValueIsRefusedWithoutBeingNamed(): void
    {
        $credential = "sk-ant-unit-broken\r\nX-Injected: 1";
        $transport = new RecordingTransport();

        try {
            $this->protocol($transport)->write($this->connection($credential), $this->request());
            self::fail('A credential holding a line break reached a request.');
        } catch (InvalidRequestException $exception) {
            self::assertStringNotContainsString('sk-ant-unit-broken', $exception->getMessage());
            self::assertStringNotContainsString('X-Injected', $exception->getMessage());
        }
        self::assertSame([], $transport->sent);
    }

    public function testEveryReasonCodeOfTheModuleFitsTheCoresGrammar(): void
    {
        $codes = [
            ProtocolReasonInterface::UNAUTHORIZED,
            ProtocolReasonInterface::RATE_LIMITED,
            ProtocolReasonInterface::REJECTED,
            ProtocolReasonInterface::SERVER_ERROR,
            ProtocolReasonInterface::REFUSAL,
            ProtocolReasonInterface::CUT_OFF,
            AnswerReader::REASON_CONTEXT_EXCEEDED,
            ProtocolReasonInterface::UNFINISHED,
            ProtocolReasonInterface::UNREADABLE_BODY,
            ProtocolReasonInterface::NO_TEXT,
            ProtocolReasonInterface::ECHOED_CREDENTIAL,
            ProtocolReasonInterface::NOT_JSON,
            ProtocolReasonInterface::UNENCODABLE_REQUEST,
        ];
        foreach (TransportFailure::cases() as $failure) {
            $codes[] = $failure->value;
        }

        foreach ($codes as $code) {
            self::assertMatchesRegularExpression(Outcome::REASON_PATTERN, $code);
        }
        self::assertCount(count($codes), array_unique($codes));
    }

    /**
     * The credential is in the x-api-key header of every request sent and in nothing else the test can see, and
     * every request names the API version
     *
     * @param RecordingTransport $transport
     * @param WritingResultInterface $result
     * @return void
     */
    private function assertCredentialOnlyInTheHeader(
        RecordingTransport $transport,
        WritingResultInterface $result
    ): void {
        foreach ($transport->sent as $request) {
            self::assertStringNotContainsString(self::key(), $request->getPath());
            self::assertStringNotContainsString(self::key(), $request->getBody());
            self::assertStringNotContainsString(self::key(), $request->getConnection()->getEndpoint());
            self::assertSame('2026-10-21', $request->getHeaders()['anthropic-version'] ?? null);
            foreach ($request->getHeaders() as $name => $value) {
                if ($name === 'x-api-key') {
                    self::assertSame(self::key(), $value);
                    continue;
                }
                self::assertStringNotContainsString(self::key(), $value);
            }
        }
        self::assertStringNotContainsString(self::key(), print_r($result, true));
        self::assertStringNotContainsString(self::key(), $result->getText());
        self::assertStringNotContainsString(self::key(), json_encode($result->getData(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::key(), $result->getModel());
        self::assertStringNotContainsString(self::key(), $result->getProvider());
        self::assertStringNotContainsString(self::key(), $result->getReason());
        if ($result->getReason() !== '') {
            self::assertMatchesRegularExpression(Outcome::REASON_PATTERN, $result->getReason());
        }
    }
}
