<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Fake;

use Hryvinskyi\Llm\Api\Data\Outcome;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\ExchangeEndingInterface;
use Hryvinskyi\Llm\Model\Data\ExchangeEnding;

/**
 * Creates the core's own ending value
 */
class ExchangeEndingFactory implements ExchangeEndingFactoryInterface
{
    /**
     * @inheritDoc
     */
    public function create(Outcome $outcome, string $reason): ExchangeEndingInterface
    {
        return new ExchangeEnding($outcome, $reason);
    }
}
