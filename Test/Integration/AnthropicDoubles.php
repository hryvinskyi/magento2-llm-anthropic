<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\FeatureRegistryInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpExchangeFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpExchangeInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpTransportInterface;
use Hryvinskyi\Llm\Model\Config\Source\DecisionProviders;
use Hryvinskyi\Llm\Model\Config\Source\WritingProviders;
use Hryvinskyi\Llm\Model\Connection\ConnectionResolver;
use Hryvinskyi\Llm\Model\Connection\ConnectionTester;
use Hryvinskyi\Llm\Model\Connection\ModelLister;
use Hryvinskyi\Llm\Model\Connection\Prober;
use Hryvinskyi\Llm\Model\Connection\ProviderStatus;
use Hryvinskyi\Llm\Model\Feature\Feature;
use Hryvinskyi\Llm\Model\Feature\FeatureAvailability;
use Hryvinskyi\Llm\Model\Feature\FeatureRegistry;
use Hryvinskyi\Llm\Model\Feature\FeatureSettingRepository;
use Hryvinskyi\Llm\Model\Feature\FeatureSettingRules;
use Hryvinskyi\Llm\Model\Feature\FeatureStateReader;
use Hryvinskyi\Llm\Model\Journal\CallJournal;
use Hryvinskyi\Llm\Model\Journal\CallListeners;
use Hryvinskyi\Llm\Model\Maker\CallFlow;
use Hryvinskyi\Llm\Model\Maker\Conversation;
use Hryvinskyi\Llm\Model\Maker\ConversationCall;
use Hryvinskyi\Llm\Model\Maker\DecisionCall;
use Hryvinskyi\Llm\Model\Maker\DecisionMaker;
use Hryvinskyi\Llm\Model\Maker\FailureLog;
use Hryvinskyi\Llm\Model\Maker\TextWriter;
use Hryvinskyi\Llm\Model\Maker\WritingCall;
use Hryvinskyi\Llm\Model\Protocol\ConversationProtocolPool;
use Hryvinskyi\Llm\Model\Protocol\ProtocolPool;
use Hryvinskyi\Llm\Model\Provider\ProviderEligibility;
use Hryvinskyi\Llm\Model\ResourceModel\Call as CallResource;
use Hryvinskyi\Llm\Model\Settings\FeatureSettings;
use Hryvinskyi\Llm\Model\Settings\StoredCredentials;
use Hryvinskyi\LlmAnthropic\Model\ConversationProtocol;
use Hryvinskyi\LlmAnthropic\Model\MessagesProtocol;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\ObjectManager;

/**
 * Puts a recording transport and a test feature into the real container, and takes them out again.
 *
 * Both are planted as the shared instances their interfaces resolve to. Every shared service that holds the
 * transport or the feature registry, directly or through another one, is dropped before and after, so none built
 * with a double outlives the test and none built without it is used by it. The providers are the ones this
 * module declares: the provider registry is never replaced.
 *
 * The feature is `test_feature`, of the ability the test asks for.
 */
trait AnthropicDoubles
{
    /**
     * Shared services that hold the transport or the feature registry
     *
     * @var list<class-string>
     */
    private static array $holdersOfDoubles = [
        MessagesProtocol::class,
        ConversationProtocol::class,
        ConversationProtocolPool::class,
        ProtocolPool::class,
        ProviderEligibility::class,
        ConnectionResolver::class,
        ProviderStatus::class,
        ConnectionTester::class,
        Prober::class,
        ModelLister::class,
        FeatureSettingRules::class,
        FeatureSettingRepository::class,
        FeatureSettings::class,
        FeatureAvailability::class,
        FeatureStateReader::class,
        DecisionProviders::class,
        WritingProviders::class,
        StoredCredentials::class,
        CallJournal::class,
        CallListeners::class,
        FailureLog::class,
        CallFlow::class,
        Conversation::class,
        ConversationCall::class,
        DecisionCall::class,
        WritingCall::class,
        DecisionMaker::class,
        TextWriter::class,
    ];

    /**
     * Plant a recording transport, and the test feature of an ability when one is named
     *
     * @param string $ability `writing`, `decision`, `conversation`, or empty for no feature
     * @return RecordingTransport
     */
    private function plantDoubles(string $ability): RecordingTransport
    {
        $objectManager = $this->testObjectManager();
        $transport = new RecordingTransport();
        $this->forgetHoldersOfDoubles();
        $objectManager->addSharedInstance($transport, HttpTransportInterface::class, true);
        $objectManager->addSharedInstance($transport, 'HryvinskyiLlmConversationHttpTransport');
        if ($ability !== '') {
            $features = $objectManager->create(FeatureRegistry::class, ['features' => [
                'test_feature' => $objectManager->create(Feature::class, [
                    'key' => 'test_feature',
                    'label' => 'Test feature',
                    'ability' => $ability,
                    'moduleName' => 'Test_Module',
                    'disclosure' => 'A test text leaves the store.',
                ]),
            ]]);
            $objectManager->addSharedInstance($features, FeatureRegistryInterface::class, true);
        }

        return $transport;
    }

    /**
     * Take the doubles out again
     *
     * @return void
     */
    private function forgetDoubles(): void
    {
        $objectManager = $this->testObjectManager();
        $objectManager->removeSharedInstance(HttpTransportInterface::class, true);
        $objectManager->removeSharedInstance('HryvinskyiLlmConversationHttpTransport');
        $objectManager->removeSharedInstance(FeatureRegistryInterface::class, true);
        $this->forgetHoldersOfDoubles();
    }

    /**
     * Drop every shared service that holds a double
     *
     * @return void
     */
    private function forgetHoldersOfDoubles(): void
    {
        foreach (self::$holdersOfDoubles as $holder) {
            $this->testObjectManager()->removeSharedInstance($holder);
        }
    }

    /**
     * An exchange the transport received in full
     *
     * @param int $status
     * @param string $body
     * @return HttpExchangeInterface
     */
    private function delivered(int $status, string $body): HttpExchangeInterface
    {
        return $this->service(HttpExchangeFactoryInterface::class)->delivered(
            $status,
            $body,
            ['content-type' => 'application/json'],
            1,
            'status ' . $status
        );
    }

    /**
     * A message as the service answers it: a thinking block with its text omitted, then the text
     *
     * @param string $text
     * @param int $inputTokens
     * @param int $outputTokens
     * @param string $stopReason
     * @return string
     */
    private static function message(
        string $text,
        int $inputTokens,
        int $outputTokens,
        string $stopReason = 'end_turn'
    ): string {
        return json_encode([
            'id' => 'msg_integration',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-haiku-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-integration'],
                ['type' => 'text', 'text' => $text],
            ],
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'stop_details' => null,
            'usage' => [
                'input_tokens' => $inputTokens,
                'cache_creation_input_tokens' => 0,
                'cache_read_input_tokens' => 0,
                'output_tokens' => $outputTokens,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The journal lines written since the journal was emptied
     *
     * @return list<array<mixed>>
     */
    private function journalLines(): array
    {
        $connection = $this->journalConnection();
        $lines = [];
        foreach ($connection->fetchAll($connection->select()->from($this->journalTable())) as $row) {
            if (is_array($row)) {
                $lines[] = $row;
            }
        }

        return $lines;
    }

    /**
     * Empty the journal; the test's transaction puts its rows back
     *
     * @return void
     */
    private function emptyJournal(): void
    {
        $this->journalConnection()->delete($this->journalTable());
    }

    /**
     * A column's value as text
     *
     * @param mixed $value
     * @return string
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The journal's connection
     *
     * @return AdapterInterface
     */
    private function journalConnection(): AdapterInterface
    {
        $connection = $this->service(CallResource::class)->getConnection();
        if (!$connection instanceof AdapterInterface) {
            self::fail('The journal table cannot be reached.');
        }

        return $connection;
    }

    /**
     * The journal's table
     *
     * @return string
     */
    private function journalTable(): string
    {
        return $this->service(CallResource::class)->getMainTable();
    }

    /**
     * The test framework's object manager
     *
     * @return ObjectManager
     */
    private function testObjectManager(): ObjectManager
    {
        $objectManager = Bootstrap::getObjectManager();
        if (!$objectManager instanceof ObjectManager) {
            self::fail('The test framework object manager is not in place.');
        }

        return $objectManager;
    }

    /**
     * A shared service from the container, checked against the type asked for
     *
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private function service(string $type): object
    {
        $service = Bootstrap::getObjectManager()->get($type);
        if (!$service instanceof $type) {
            self::fail(sprintf('The container does not resolve %s.', $type));
        }

        return $service;
    }

    /**
     * A new instance from the container, checked against the type asked for
     *
     * @template T of object
     * @param class-string<T> $type
     * @param array<string, mixed> $arguments
     * @return T
     */
    private function newInstance(string $type, array $arguments = []): object
    {
        $instance = Bootstrap::getObjectManager()->create($type, $arguments);
        if (!$instance instanceof $type) {
            self::fail(sprintf('The container does not create %s.', $type));
        }

        return $instance;
    }
}
