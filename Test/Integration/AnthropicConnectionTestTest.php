<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\ConnectionTesterInterface;
use Hryvinskyi\Llm\Api\Data\ConnectionTestReason;
use Hryvinskyi\Llm\Api\Protocol\HttpMethod;
use Magento\TestFramework\Fixture\AppArea;
use PHPUnit\Framework\TestCase;

/**
 * The core's connection test for a provider of the Messages protocol sends this module's model list, page by page,
 * with a key typed and not saved, through a recording transport, and reads what came back as a reason and the ids
 * listed
 */
#[
    AppArea('adminhtml'),
]
class AnthropicConnectionTestTest extends TestCase
{
    use AnthropicDoubles;

    private const KEY = 'sk-ant-integration-c0nn';

    /**
     * @var RecordingTransport
     */
    private RecordingTransport $transport;

    protected function setUp(): void
    {
        $this->transport = $this->plantDoubles('');
    }

    protected function tearDown(): void
    {
        $this->forgetDoubles();
    }

    public function testAListedModelSetIsOk(): void
    {
        $this->transport->script($this->delivered(
            200,
            '{"data":[{"type":"model","id":"claude-haiku-5-5","display_name":"Claude Haiku 5.5",'
            . '"created_at":"2026-10-01T00:00:00Z"}],"has_more":false,'
            . '"first_id":"claude-haiku-5-5","last_id":"claude-haiku-5-5"}'
        ));

        $result = $this->service(ConnectionTesterInterface::class)->test('anthropic', '', self::KEY);

        self::assertSame(ConnectionTestReason::Ok, $result->getReason());
        self::assertTrue($result->isSuccessful());
        self::assertTrue($result->isListed());
        self::assertSame(['claude-haiku-5-5'], $result->getModels());
        self::assertCount(1, $this->transport->sent);
        $sent = $this->transport->sent[0];
        self::assertSame(HttpMethod::Get, $sent->getMethod());
        self::assertSame('https://api.anthropic.com/v1', $sent->getConnection()->getEndpoint());
        self::assertSame('/models', $sent->getPath());
        self::assertSame(['limit' => '100'], $sent->getQuery());
        self::assertSame(self::KEY, $sent->getHeaders()['x-api-key'] ?? null);
        self::assertSame('2026-10-21', $sent->getHeaders()['anthropic-version'] ?? null);
        self::assertSame('', $sent->getBody());
    }

    public function testTheNextPageIsAskedForAfterTheLastIdUntilThereIsNoMore(): void
    {
        $this->transport->script(
            $this->delivered(
                200,
                '{"data":[{"type":"model","id":"claude-haiku-5-5"}],"has_more":true,'
                . '"first_id":"claude-haiku-5-5","last_id":"claude-haiku-5-5"}'
            ),
            $this->delivered(
                200,
                '{"data":[{"type":"model","id":"claude-sonnet-5-5","display_name":"<b>Sonnet</b>"}],'
                . '"has_more":false,"first_id":"claude-sonnet-5-5","last_id":"claude-sonnet-5-5"}'
            )
        );

        $result = $this->service(ConnectionTesterInterface::class)->test('anthropic', '', self::KEY);

        self::assertSame(ConnectionTestReason::Ok, $result->getReason());
        self::assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5'], $result->getModels());
        self::assertCount(2, $this->transport->sent);
        self::assertSame(
            ['limit' => '100', 'after_id' => 'claude-haiku-5-5'],
            $this->transport->sent[1]->getQuery()
        );
    }

    public function testACompatibleGatewayIsListedWithoutAModelChosen(): void
    {
        $this->transport->script($this->delivered(
            200,
            '{"data":[{"type":"model","id":"served-model-1"}],"has_more":false}'
        ));

        $result = $this->service(ConnectionTesterInterface::class)
            ->test('anthropic_compatible', 'https://gateway.example.test/v1', self::KEY);

        self::assertSame(ConnectionTestReason::Ok, $result->getReason());
        self::assertSame(['served-model-1'], $result->getModels());
        self::assertSame('https://gateway.example.test/v1', $this->transport->sent[0]->getConnection()->getEndpoint());
        self::assertSame('/models', $this->transport->sent[0]->getPath());
    }

    public function testARefusedKeyIsUnauthorized(): void
    {
        $this->transport->script($this->delivered(
            401,
            '{"type":"error","error":{"type":"authentication_error","message":"invalid x-api-key"}}'
        ));

        $result = $this->service(ConnectionTesterInterface::class)->test('anthropic', '', self::KEY);

        self::assertSame(ConnectionTestReason::Unauthorized, $result->getReason());
        self::assertFalse($result->isSuccessful());
        self::assertCount(1, $this->transport->sent);
    }
}
