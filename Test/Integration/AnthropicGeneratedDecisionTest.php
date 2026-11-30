<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Data\DecisionRequestFactoryInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\QuestionFactoryInterface;
use Hryvinskyi\Llm\Api\DecisionMakerInterface;
use Hryvinskyi\Llm\Api\FeatureSettingFactoryInterface;
use Hryvinskyi\Llm\Api\FeatureSettingRepositoryInterface;
use Hryvinskyi\Llm\Model\ResourceModel\Call as CallResource;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

/**
 * A decision feature pointed at the hosted provider, which only writes: the core's decision maker asks the typed
 * question through its generated decision over this module's protocol, as one writing bound to the output format,
 * and the answer comes back estimated. Every row is written inside the test's transaction.
 */
#[
    AppArea('adminhtml'),
    DbIsolation(true),
]
class AnthropicGeneratedDecisionTest extends TestCase
{
    use AnthropicDoubles;
    use SavesSettings;

    private const KEY = 'sk-ant-integration-d9e4';

    /**
     * @var RecordingTransport
     */
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->noteSettings();
        $this->saveAsTheForm([
            'general' => ['enabled' => '1'],
            'provider_anthropic' => ['credential' => self::KEY],
        ]);
        $this->transport = $this->plantDoubles('decision');
        $this->emptyJournal();
    }

    protected function tearDown(): void
    {
        $this->forgetDoubles();
        $this->restoreSettings();
    }

    public function testADecisionServedByTheWritingProviderComesBackEstimated(): void
    {
        $this->service(FeatureSettingRepositoryInterface::class)->save(
            $this->service(FeatureSettingFactoryInterface::class)->create('test_feature', true, 'anthropic')
        );
        $this->transport->script($this->delivered(200, self::message('{"is_complaint":0.91}', 210, 8)));

        $result = $this->service(DecisionMakerInterface::class)->decide(
            'test_feature',
            $this->service(DecisionRequestFactoryInterface::class)->create('The parcel arrived late.', [
                $this->service(QuestionFactoryInterface::class)->yesNo('is_complaint', 'Is it a complaint?'),
            ])
        );

        self::assertSame(Outcome::Answered, $result->getOutcome());
        self::assertTrue($result->isEstimated());
        self::assertSame(0.91, $result->answer('is_complaint')?->probabilityOf('yes'));
        self::assertSame('anthropic', $result->getProvider());
        self::assertSame('claude-haiku-5-5', $result->getModel());
        self::assertSame(210, $result->getUsage()->getInputTokens());
        self::assertSame(1, $result->getUsage()->getRequests());
        self::assertCount(1, $this->transport->sent);
        $sent = $this->transport->sent[0];
        self::assertSame('/messages', $sent->getPath());
        self::assertSame(self::KEY, $sent->getHeaders()['x-api-key'] ?? null);
        self::assertSame('2026-10-21', $sent->getHeaders()['anthropic-version'] ?? null);
        $body = json_decode($sent->getBody(), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(
            [
                'effort' => 'low',
                'format' => [
                    'type' => 'json_schema',
                    'schema' => [
                        'type' => 'object',
                        'properties' => ['is_complaint' => self::schemaOf($body, 'is_complaint')],
                        'required' => ['is_complaint'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            $body['output_config'] ?? null
        );
        self::assertStringNotContainsString(self::KEY, $sent->getBody());
        $lines = $this->journalLines();
        self::assertCount(1, $lines);
        self::assertSame('decision', $lines[0][CallResource::ABILITY]);
        self::assertSame('answered', $lines[0][CallResource::OUTCOME]);
        self::assertSame('1', self::text($lines[0][CallResource::IS_ESTIMATED]));
        self::assertSame('anthropic', $lines[0][CallResource::PROVIDER_CODE]);
        foreach ($lines[0] as $column) {
            self::assertStringNotContainsString(self::KEY, self::text($column));
        }
    }

    /**
     * The schema the sent body gives one question, which must be a number
     *
     * @param array<mixed> $body
     * @param string $questionId
     * @return array<mixed>
     */
    private static function schemaOf(array $body, string $questionId): array
    {
        $outputConfig = $body['output_config'] ?? null;
        self::assertIsArray($outputConfig);
        $format = $outputConfig['format'] ?? null;
        self::assertIsArray($format);
        $schema = $format['schema'] ?? null;
        self::assertIsArray($schema);
        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties);
        $question = $properties[$questionId] ?? null;
        self::assertIsArray($question);
        self::assertSame('number', $question['type'] ?? null);

        return $question;
    }
}
