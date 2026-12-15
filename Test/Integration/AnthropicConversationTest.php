<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\ConversationInterface;
use Hryvinskyi\Llm\Api\Data\ConversationRequestFactoryInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\FeatureSettingFactoryInterface;
use Hryvinskyi\Llm\Api\FeatureSettingRepositoryInterface;
use Hryvinskyi\Llm\Model\ResourceModel\Call as CallResource;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\Config;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Exercises the Messages conversation protocol through the real service and its configured output ceiling.
 */
#[AppArea('adminhtml'), DbIsolation(true)]
class AnthropicConversationTest extends TestCase
{
    use AnthropicDoubles;

    protected function tearDown(): void
    {
        $this->forgetDoubles();
    }

    #[
        Config('hryvinskyi_llm/general/enabled', 1),
        Config('hryvinskyi_llm/conversation/provider', 'anthropic'),
        Config('hryvinskyi_llm/provider_anthropic/credential', 'sk-ant-integration-conversation'),
        Config('hryvinskyi_llm/provider_anthropic/credential_origin', 'https://api.anthropic.com'),
        Config('hryvinskyi_llm/limits/max_output_tokens', '40'),
        Config('hryvinskyi_llm/limits/monthly_budget', '1'),
    ]
    public function testTheConfiguredConversationProviderSendsTheStoreCeilingAndReturnsItsReply(): void
    {
        $transport = $this->plantDoubles('conversation');
        $transport->script($this->delivered(
            200,
            '{"role":"assistant","model":"claude-haiku-5-5","stop_reason":"tool_use","content":'
            . '[{"type":"tool_use","id":"read_1","name":"read","input":{}}],'
            . '"usage":{"input_tokens":19,"output_tokens":12}}'
        ));
        $this->emptyJournal();
        $this->service(FeatureSettingRepositoryInterface::class)->save(
            $this->service(FeatureSettingFactoryInterface::class)->create('test_feature', true)
        );
        $request = $this->service(ConversationRequestFactoryInterface::class)->create(
            'Help with the draft.',
            [['role' => 'user', 'content' => 'Read the draft.']],
            [
                [
                    'name' => 'read',
                    'description' => 'Read the draft.',
                    'input_schema' => ['type' => 'object', 'properties' => new stdClass()],
                ],
            ],
            300
        );

        $answer = $this->service(ConversationInterface::class)->converse('test_feature', $request);

        self::assertSame(Outcome::Answered, $answer->getOutcome(), $answer->getReason());
        self::assertSame('read_1', $answer->getToolCalls()[0]['id'] ?? null);
        self::assertCount(1, $transport->sent);
        self::assertSame('/messages', $transport->sent[0]->getPath());
        $body = json_decode($transport->sent[0]->getBody(), false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $body);
        self::assertSame(40, $body->max_tokens ?? null);
        $lines = $this->journalLines();
        self::assertCount(1, $lines);
        self::assertSame('conversation', $lines[0][CallResource::ABILITY]);
        self::assertSame('anthropic', $lines[0][CallResource::PROVIDER_CODE]);
        self::assertSame('12', self::text($lines[0][CallResource::OUTPUT_TOKENS]));
    }
}
