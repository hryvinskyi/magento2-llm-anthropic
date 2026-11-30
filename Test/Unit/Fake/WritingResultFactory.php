<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Fake;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Data\UsageInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultFactoryInterface;
use Hryvinskyi\Llm\Api\Data\WritingResultInterface;
use Hryvinskyi\Llm\Model\Data\Usage;
use Hryvinskyi\Llm\Model\Data\WritingResult;

/**
 * Creates the core's own result value, which refuses a result that breaks its rules (an answered result without a
 * text, a reason that is not a code, a model outside the model-name grammar)
 */
class WritingResultFactory implements WritingResultFactoryInterface
{
    /**
     * @inheritDoc
     */
    public function answered(
        string $text,
        ?array $data,
        UsageInterface $usage,
        string $provider,
        string $model
    ): WritingResultInterface {
        return new WritingResult(Outcome::Answered, $usage, $text, $data, $provider, $model);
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
    ): WritingResultInterface {
        return new WritingResult($outcome, $usage ?? new Usage(0, 0, 0), '', null, $provider, $model, $reason);
    }
}
