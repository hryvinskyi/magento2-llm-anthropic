<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\ConversationRequestInterface;
use Hryvinskyi\Llm\Api\Data\ConversationResultFactoryInterface;
use Hryvinskyi\Llm\Api\Data\ConversationResultInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Api\Data\UsageFactoryInterface;
use Hryvinskyi\Llm\Api\Exception\InvalidRequestException;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use Hryvinskyi\Llm\Api\Protocol\ConversationProtocolInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingsInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpTransportInterface;
use JsonException;

/**
 * Exchanges a conversation turn through the Messages API.
 */
class ConversationProtocol implements ConversationProtocolInterface
{
    /**
     * @param HttpTransportInterface $transport
     * @param ConversationBody $body
     * @param WireRequest $wireRequest
     * @param ExchangeEndingsInterface $endings
     * @param ConversationReader $reader
     * @param ConversationResultFactoryInterface $results
     * @param UsageFactoryInterface $usages
     */
    public function __construct(
        private readonly HttpTransportInterface $transport,
        private readonly ConversationBody $body,
        private readonly WireRequest $wireRequest,
        private readonly ExchangeEndingsInterface $endings,
        private readonly ConversationReader $reader,
        private readonly ConversationResultFactoryInterface $results,
        private readonly UsageFactoryInterface $usages
    ) {
    }

    /**
     * @inheritDoc
     */
    public function converse(
        ConnectionInterface $connection,
        ConversationRequestInterface $request
    ): ConversationResultInterface {
        $provider = $connection->getProvider()->getCode();
        $model = $connection->getModel();
        try {
            $body = $this->body->of($connection, $request);
        } catch (JsonException) {
            return $this->results->unanswered(
                Outcome::Failed,
                $provider,
                $model,
                null,
                ProtocolReasonInterface::UNENCODABLE_REQUEST
            );
        }

        $exchange = $this->transport->send($this->wireRequest->messages($connection, $body));
        $ending = $this->endings->endingOf($exchange);
        if ($ending !== null) {
            return $this->results->unanswered(
                $ending->getOutcome(),
                $provider,
                $model,
                $this->usages->create(0, 0, $exchange->getAttempts()),
                $ending->getReason()
            );
        }

        $read = $this->reader->read($exchange->getBody(), $model, $connection->getCredential());
        $usage = $this->usages->create($read['inputTokens'], $read['outputTokens'], $exchange->getAttempts());
        if ($read['ending'] !== null) {
            return $this->results->unanswered(
                $read['ending']->getOutcome(),
                $provider,
                $read['model'],
                $usage,
                $read['ending']->getReason()
            );
        }

        $content = $read['content'];
        try {
            return $this->results->answered(
                $content['text'],
                $content['calls'],
                $read['stop'],
                $usage,
                $provider,
                $read['model'],
                $this->body->continuation($provider, $content['blocks'])
            );
        } catch (InvalidRequestException) {
            return $this->results->unanswered(
                Outcome::Malformed,
                $provider,
                $read['model'],
                $usage,
                ProtocolReasonInterface::UNREADABLE_BODY
            );
        }
    }
}
