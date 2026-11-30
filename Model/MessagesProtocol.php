<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\ProtocolReasonInterface;
use Hryvinskyi\Llm\Api\Data\UsageFactoryInterface;
use Hryvinskyi\Llm\Api\Data\WritingRequestInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultFactoryInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultInterface;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingsInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpTransportInterface;
use Hryvinskyi\Llm\Api\Protocol\WritingProtocolInterface;

/**
 * Writes through the Messages API: `POST <endpoint>/messages`, one request per writing.
 *
 * - The body (MessagesBody) asks for free text, or for JSON bound to the request's schema as the output format
 *   can take it (SchemaMapping).
 * - The exchange is read in two steps: the transport's failures and the statuses by the core's exchange endings,
 *   then a 200 body (AnswerReader). Every way it can end is an outcome with a fixed reason code; nothing the
 *   service wrote becomes a reason. A schema that cannot be written as JSON ends the writing as `failed`
 *   (`unencodable_request`) with nothing sent.
 * - An answered result carries the text and, under a schema, the decoded object, unchecked: the core checks it
 *   against the schema. Every result carries the tokens the service reported and the requests the transport
 *   made (its attempts).
 * It throws for nothing a network or the service can do. It holds nothing between calls, and the credential
 * reaches the request header only.
 */
class MessagesProtocol implements WritingProtocolInterface
{
    /**
     * @param HttpTransportInterface $transport
     * @param MessagesBody $messagesBody
     * @param WireRequest $wireRequest
     * @param ExchangeEndingsInterface $endings
     * @param AnswerReader $reader
     * @param WritingResultFactoryInterface $results
     * @param UsageFactoryInterface $usages
     */
    public function __construct(
        private readonly HttpTransportInterface $transport,
        private readonly MessagesBody $messagesBody,
        private readonly WireRequest $wireRequest,
        private readonly ExchangeEndingsInterface $endings,
        private readonly AnswerReader $reader,
        private readonly WritingResultFactoryInterface $results,
        private readonly UsageFactoryInterface $usages
    ) {
    }

    /**
     * @inheritDoc
     */
    public function write(ConnectionInterface $connection, WritingRequestInterface $request): WritingResultInterface
    {
        $provider = $connection->getProvider()->getCode();
        $model = $connection->getModel();
        try {
            $body = $this->messagesBody->of($connection, $request);
        } catch (\JsonException) {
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

        $read = $this->reader->read(
            $exchange->getBody(),
            $request->getSchema() !== null,
            $model,
            $connection->getCredential()
        );
        $usage = $this->usages->create($read['inputTokens'], $read['outputTokens'], $exchange->getAttempts());
        $ending = $read['ending'];
        if ($ending !== null) {
            return $this->results->unanswered(
                $ending->getOutcome(),
                $provider,
                $read['model'],
                $usage,
                $ending->getReason()
            );
        }

        return $this->results->answered($read['text'], $read['data'], $usage, $provider, $read['model']);
    }
}
