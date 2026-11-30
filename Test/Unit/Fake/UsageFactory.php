<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Fake;

use Hryvinskyi\Llm\Api\Data\UsageFactoryInterface;
use Hryvinskyi\Llm\Api\Data\UsageInterface;
use Hryvinskyi\Llm\Model\Data\Usage;

/**
 * Creates the core's own usage value
 */
class UsageFactory implements UsageFactoryInterface
{
    /**
     * @inheritDoc
     */
    public function create(int $inputTokens, int $outputTokens, int $requests = 1): UsageInterface
    {
        return new Usage($inputTokens, $outputTokens, $requests);
    }
}
