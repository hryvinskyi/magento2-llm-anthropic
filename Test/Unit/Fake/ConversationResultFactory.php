<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Fake;

use Hryvinskyi\Llm\Api\Data\ConversationResultFactoryInterface;
use Hryvinskyi\Llm\Api\Data\ConversationResultInterface;
use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\UsageInterface;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationJson;
use Hryvinskyi\Llm\Model\Data\Conversation\ConversationTurnData;
use Hryvinskyi\Llm\Model\Data\ConversationResult;

/**
 * Creates real validated conversation results in the standalone suite.
 */
class ConversationResultFactory implements ConversationResultFactoryInterface
{
    /**
     * @inheritDoc
     */
    public function answered(
        string $text,
        array $toolCalls,
        string $stopReason,
        UsageInterface $usage,
        string $provider,
        string $model,
        ?array $continuation = null
    ): ConversationResultInterface {
        $json = new ConversationJson();

        return new ConversationResult(
            $json,
            new ConversationTurnData($json),
            Outcome::Answered,
            $usage,
            $text,
            $stopReason,
            $provider,
            $model,
            answer: (object) ['toolCalls' => $toolCalls, 'continuation' => $continuation]
        );
    }

    /**
     * @inheritDoc
     */
    public function unanswered(
        Outcome $outcome,
        string $provider = '',
        string $model = '',
        ?UsageInterface $usage = null,
        string $reason = ''
    ): ConversationResultInterface {
        $json = new ConversationJson();

        return new ConversationResult(
            $json,
            new ConversationTurnData($json),
            $outcome,
            $usage ?? (new UsageFactory())->create(0, 0, 0),
            provider: $provider,
            model: $model,
            reason: $reason
        );
    }
}
