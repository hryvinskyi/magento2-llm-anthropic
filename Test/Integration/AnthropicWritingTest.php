<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\WritingRequestFactoryInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultInterface;
use Hryvinskyi\Llm\Api\FeatureSettingFactoryInterface;
use Hryvinskyi\Llm\Api\FeatureSettingRepositoryInterface;
use Hryvinskyi\Llm\Api\TextWriterInterface;
use Hryvinskyi\Llm\Model\Budget\BudgetInterface;
use Hryvinskyi\Llm\Model\ResourceModel\Call as CallResource;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

/**
 * Writings asked through the core's text writer and answered by the hosted provider over this module's protocol,
 * with the key saved the way the admin form saves it and a recording transport in place of the network: a free
 * text, a schema-bound answer the core accepts, one whose data breaks the schema and that the core turns into
 * `malformed`, a refusal and an answer cut off at the cap. Each sends one request with the key in its header alone
 * and the API version beside it, and writes one journal line; every row is written inside the test's transaction.
 */
#[
    AppArea('adminhtml'),
    DbIsolation(true),
]
class AnthropicWritingTest extends TestCase
{
    use AnthropicDoubles;
    use SavesSettings;

    private const KEY = 'sk-ant-integration-w71e';

    /**
     * @var RecordingTransport
     */
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->noteSettings();
        $this->saveAsTheForm([
            'general' => ['enabled' => '1'],
            'writing' => ['provider' => 'anthropic'],
            'provider_anthropic' => ['credential' => self::KEY],
        ]);
        $this->transport = $this->plantDoubles('writing');
        $this->emptyJournal();
        $this->service(FeatureSettingRepositoryInterface::class)->save(
            $this->service(FeatureSettingFactoryInterface::class)->create('test_feature', true)
        );
    }

    protected function tearDown(): void
    {
        $this->forgetDoubles();
        $this->restoreSettings();
    }

    public function testAFreeTextIsWrittenByTheHostedProvider(): void
    {
        $usedBefore = $this->service(BudgetInterface::class)->usedToday('test_feature');
        $this->transport->script($this->delivered(200, self::message('A late, crushed parcel.', 37, 9)));

        $result = $this->write(null);

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame('', $result->getReason());
        self::assertSame('A late, crushed parcel.', $result->getText());
        self::assertNull($result->getData());
        self::assertSame('anthropic', $result->getProvider());
        self::assertSame('claude-haiku-5-5', $result->getModel());
        self::assertSame(37, $result->getUsage()->getInputTokens());
        self::assertSame(9, $result->getUsage()->getOutputTokens());
        self::assertSame(1, $result->getUsage()->getRequests());
        self::assertCount(1, $this->transport->sent);
        $sent = $this->transport->sent[0];
        self::assertSame('https://api.anthropic.com/v1', $sent->getConnection()->getEndpoint());
        self::assertSame('/messages', $sent->getPath());
        self::assertSame(self::KEY, $sent->getHeaders()['x-api-key'] ?? null);
        self::assertSame('2026-10-21', $sent->getHeaders()['anthropic-version'] ?? null);
        self::assertSame(
            '{"model":"claude-haiku-5-5","max_tokens":1324,'
            . '"system":"Summarise the customer message in one sentence.",'
            . '"messages":[{"role":"user","content":"The parcel arrived late and the box was crushed."}],'
            . '"output_config":{"effort":"low"}}',
            $sent->getBody()
        );
        self::assertSame($usedBefore + 1, $this->service(BudgetInterface::class)->usedToday('test_feature'));
        $line = $this->onlyJournalLine();
        self::assertSame('answered', $line[CallResource::OUTCOME]);
        self::assertSame('writing', $line[CallResource::ABILITY]);
        self::assertSame('anthropic', $line[CallResource::PROVIDER_CODE]);
        self::assertSame('claude-haiku-5-5', $line[CallResource::MODEL]);
        self::assertSame('37', self::text($line[CallResource::INPUT_TOKENS]));
        self::assertSame('9', self::text($line[CallResource::OUTPUT_TOKENS]));
        $this->assertKeyOnlyInTheHeader($result);
    }

    public function testASchemaBoundAnswerTheCoreAcceptsCarriesItsData(): void
    {
        $this->transport->script($this->delivered(
            200,
            self::message('{"summary":"A late, crushed parcel.","mood":"angry"}', 52, 14)
        ));

        $result = $this->write(self::schema());

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertSame(['summary' => 'A late, crushed parcel.', 'mood' => 'angry'], $result->getData());
        self::assertStringContainsString(
            '"output_config":{"effort":"low","format":{"type":"json_schema","schema":{"type":"object",',
            $this->transport->sent[0]->getBody()
        );
        self::assertSame('answered', $this->onlyJournalLine()[CallResource::OUTCOME]);
        $this->assertKeyOnlyInTheHeader($result);
    }

    public function testDataThatBreaksTheSchemaIsMalformedByTheCore(): void
    {
        $this->transport->script($this->delivered(
            200,
            self::message('{"summary":"A late, crushed parcel.","mood":"furious"}', 52, 14)
        ));

        $result = $this->write(self::schema());

        self::assertSame(Outcome::Malformed, $result->getOutcome());
        self::assertSame('schema', $result->getReason());
        self::assertSame('', $result->getText());
        self::assertNull($result->getData());
        self::assertSame(52, $result->getUsage()->getInputTokens());
        self::assertSame(14, $result->getUsage()->getOutputTokens());
        $line = $this->onlyJournalLine();
        self::assertSame('malformed', $line[CallResource::OUTCOME]);
        self::assertSame('schema', self::text($line[CallResource::REASON]));
        $this->assertKeyOnlyInTheHeader($result);
    }

    public function testARefusalIsRefusedWithItsReasonOnTheResultAndTheJournalLine(): void
    {
        $this->transport->script($this->delivered(200, json_encode([
            'model' => 'claude-haiku-5-5',
            'content' => [],
            'stop_reason' => 'refusal',
            'stop_details' => ['type' => 'refusal', 'category' => null, 'explanation' => null],
            'usage' => ['input_tokens' => 30, 'output_tokens' => 6],
        ], JSON_THROW_ON_ERROR)));

        $result = $this->write(null);

        self::assertSame(Outcome::Refused, $result->getOutcome());
        self::assertSame('refusal', $result->getReason());
        self::assertSame(30, $result->getUsage()->getInputTokens());
        $line = $this->onlyJournalLine();
        self::assertSame('refused', $line[CallResource::OUTCOME]);
        self::assertSame('refusal', self::text($line[CallResource::REASON]));
        $this->assertKeyOnlyInTheHeader($result);
    }

    public function testAnAnswerCutOffAtTheCapIsMalformed(): void
    {
        $this->transport->script($this->delivered(200, self::message('{"summary":"A late', 52, 1324, 'max_tokens')));

        $result = $this->write(self::schema());

        self::assertSame(Outcome::Malformed, $result->getOutcome());
        self::assertSame('cut_off', $result->getReason());
        self::assertSame(1324, $result->getUsage()->getOutputTokens());
        self::assertSame('cut_off', self::text($this->onlyJournalLine()[CallResource::REASON]));
        $this->assertKeyOnlyInTheHeader($result);
    }

    /**
     * The writing every test asks for the test feature
     *
     * @param array<string, mixed>|null $schema
     * @return WritingResultInterface
     */
    private function write(?array $schema): WritingResultInterface
    {
        return $this->service(TextWriterInterface::class)->write(
            'test_feature',
            $this->service(WritingRequestFactoryInterface::class)->create(
                'Summarise the customer message in one sentence.',
                'The parcel arrived late and the box was crushed.',
                $schema,
                300
            )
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
                'summary' => ['type' => 'string'],
                'mood' => ['type' => 'string', 'enum' => ['calm', 'angry']],
            ],
            'required' => ['summary', 'mood'],
            'additionalProperties' => false,
        ];
    }

    /**
     * The one journal line of the test
     *
     * @return array<mixed>
     */
    private function onlyJournalLine(): array
    {
        $lines = $this->journalLines();
        self::assertCount(1, $lines, 'Expected exactly one journal line.');

        return $lines[0];
    }

    /**
     * The key is in the request header and in nothing the result or the journal holds
     *
     * @param WritingResultInterface $result
     * @return void
     */
    private function assertKeyOnlyInTheHeader(WritingResultInterface $result): void
    {
        foreach ($this->transport->sent as $sent) {
            self::assertStringNotContainsString(self::KEY, $sent->getBody());
            self::assertStringNotContainsString(self::KEY, $sent->getPath());
        }
        self::assertStringNotContainsString(self::KEY, print_r($result, true));
        foreach ($this->journalLines() as $line) {
            foreach ($line as $column) {
                self::assertStringNotContainsString(self::KEY, self::text($column));
            }
        }
    }
}
