<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Api\Exception\InvalidDeclarationException;
use Hryvinskyi\LlmAnthropic\Model\MessagesBody;
use Hryvinskyi\LlmAnthropic\Model\ProviderProfiles;
use Hryvinskyi\LlmAnthropic\Model\SchemaMapping;
use Hryvinskyi\LlmAnthropic\Test\Unit\AnthropicFixture;
use PHPUnit\Framework\TestCase;

/**
 * The body of a message in each of its forms — free text, a schema bound by the output format, a schema spelled
 * out in the instructions — for the hosted provider's profile, a gateway's and an endpoint without one
 */
class MessagesBodyTest extends TestCase
{
    use AnthropicFixture;

    public function testAFreeTextRequestHasNoOutputFormat(): void
    {
        self::assertSame(
            self::hostedBodyStart() . '}}',
            $this->messagesBody()->of($this->connection(), $this->request())
        );
    }

    public function testASchemaIsSentAsTheOutputFormat(): void
    {
        self::assertSame(
            self::hostedBodyStart() . ','
            . '"format":{"type":"json_schema","schema":{'
            . '"type":"object","properties":{'
            . '"summary":{"type":"string","description":"One sentence."},'
            . '"mood":{"type":"string","enum":["calm","angry"]}},'
            . '"required":["summary","mood"],"additionalProperties":false}}}}',
            $this->messagesBody()->of($this->connection(), $this->request(self::schema()))
        );
    }

    public function testAnOptionalPropertyStaysInTheOutputFormat(): void
    {
        self::assertSame(
            self::hostedBodyStart() . ','
            . '"format":{"type":"json_schema","schema":{'
            . '"type":"object","properties":{"summary":{"type":"string"},"note":{"type":"string"}},'
            . '"required":["summary"],"additionalProperties":false}}}}',
            $this->messagesBody()->of($this->connection(), $this->request(self::optionalSchema()))
        );
    }

    public function testASchemaTheOutputFormatCannotTakeIsSpelledOutInTheInstructions(): void
    {
        $body = json_decode(
            $this->messagesBody()->of($this->connection(), $this->request(self::overOptionalSchema())),
            true,
            32,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($body);

        $mapped = (new SchemaMapping())->mapped(self::overOptionalSchema())['schema'];
        self::assertSame(
            'Summarise the customer message in one sentence.'
            . "\n\nAnswer with one JSON object and nothing else: no prose and no code fence. "
            . "It must match this JSON Schema:\n"
            . json_encode($mapped, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $body['system'] ?? null
        );
        self::assertSame(['effort' => 'low'], $body['output_config'] ?? null);
    }

    public function testAGatewayGetsTheHeadroomButNoEffort(): void
    {
        self::assertSame(
            '{"model":"gateway-model","max_tokens":1324,'
            . '"system":"Summarise the customer message in one sentence.",'
            . '"messages":[{"role":"user","content":"The parcel arrived late and the box was crushed."}]}',
            $this->messagesBody()->of($this->compatibleConnection(), $this->request())
        );
    }

    public function testAGatewayIsSentTheOutputFormatAlone(): void
    {
        $body = $this->messagesBody()->of($this->compatibleConnection(), $this->request(self::schema()));

        self::assertStringContainsString('"output_config":{"format":{"type":"json_schema",', $body);
        self::assertStringNotContainsString('"effort"', $body);
    }

    public function testAProviderWithoutAProfileIsSentTheRequestsOwnCapAndNoOutputConfig(): void
    {
        $body = new MessagesBody(new SchemaMapping(), new ProviderProfiles());

        self::assertSame(
            '{"model":"claude-haiku-5-5","max_tokens":300,'
            . '"system":"Summarise the customer message in one sentence.",'
            . '"messages":[{"role":"user","content":"The parcel arrived late and the box was crushed."}]}',
            $body->of($this->connection(), $this->request())
        );
    }

    public function testAConnectionWithoutAModelSendsNone(): void
    {
        $body = $this->messagesBody()->of($this->compatibleConnection(''), $this->request());

        self::assertStringStartsWith('{"max_tokens":1324,', $body);
        self::assertStringNotContainsString('"model"', $body);
    }

    public function testAnEmptyInputSendsTheInstructionsAsTheOneUserMessage(): void
    {
        self::assertSame(
            '{"model":"claude-haiku-5-5","max_tokens":1324,'
            . '"messages":[{"role":"user","content":"Summarise the customer message in one sentence."}],'
            . '"output_config":{"effort":"low"}}',
            $this->messagesBody()->of($this->connection(), $this->request(null, ''))
        );
    }

    public function testNoThinkingSettingIsEverSent(): void
    {
        foreach ([null, self::schema(), self::overOptionalSchema()] as $schema) {
            self::assertStringNotContainsString(
                '"thinking"',
                $this->messagesBody()->of($this->connection(), $this->request($schema))
            );
        }
    }

    public function testTheCapIsTheRequestsCapPlusTheHeadroom(): void
    {
        $body = $this->messagesBody()->of($this->connection(), $this->request(null, 'x', 64000));

        self::assertStringContainsString('"max_tokens":65024', $body);
    }

    public function testTextsAreSentAsUnescapedUtf8(): void
    {
        $body = $this->messagesBody()->of($this->connection(), $this->request(null, 'Посилка прийшла / пізно'));

        self::assertStringContainsString('"content":"Посилка прийшла / пізно"', $body);
    }

    public function testASchemaTextThatIsNotUtf8CannotBeEncoded(): void
    {
        $schema = ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => "\xC3\x28"]]];

        $this->expectException(\JsonException::class);
        $this->messagesBody()->of($this->connection(), $this->request($schema));
    }

    public function testAnInvalidProfileIsADeclarationError(): void
    {
        $body = new MessagesBody(new SchemaMapping(), new ProviderProfiles(['anthropic' => ['effort' => 'none']]));

        $this->expectException(InvalidDeclarationException::class);
        $body->of($this->connection(), $this->request());
    }

    public function testTheCredentialIsNotPartOfTheBody(): void
    {
        foreach ([null, self::schema(), self::optionalSchema(), self::overOptionalSchema()] as $schema) {
            self::assertStringNotContainsString(
                self::key(),
                $this->messagesBody()->of($this->connection(), $this->request($schema))
            );
        }
    }
}
