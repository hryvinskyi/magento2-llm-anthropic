<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Fake;

use Hryvinskyi\Llm\Api\Protocol\ModelPageFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\ModelPageInterface;
use Hryvinskyi\Llm\Model\Data\ModelPage;

/**
 * Creates the core's own page value, so its rules (only string ids are kept, an unreadable page names nothing) hold
 * in tests
 */
class ModelPageFactory implements ModelPageFactoryInterface
{
    /**
     * @inheritDoc
     */
    public function create(array $models, string $nextCursor = ''): ModelPageInterface
    {
        return new ModelPage($models, $nextCursor);
    }

    /**
     * @inheritDoc
     */
    public function unreadable(): ModelPageInterface
    {
        return new ModelPage([], '', false);
    }
}
