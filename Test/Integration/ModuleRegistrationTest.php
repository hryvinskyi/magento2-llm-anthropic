<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Magento\Framework\Module\ModuleListInterface;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The module and every module it follows are enabled in the installation the container is built from
 */
class ModuleRegistrationTest extends TestCase
{
    public function testTheModuleIsEnabled(): void
    {
        self::assertTrue(
            $this->moduleList()->has('Hryvinskyi_LlmAnthropic'),
            'Hryvinskyi_LlmAnthropic is missing from the enabled modules.'
        );
    }

    #[DataProvider('followedModules')]
    public function testEveryModuleItFollowsIsEnabled(string $module): void
    {
        self::assertTrue($this->moduleList()->has($module), $module . ' is not enabled.');
    }

    /**
     * @return array<int, array{0: string}>
     */
    public static function followedModules(): array
    {
        return [
            ['Magento_Config'],
            ['Hryvinskyi_Llm'],
        ];
    }

    private function moduleList(): ModuleListInterface
    {
        $moduleList = Bootstrap::getObjectManager()->get(ModuleListInterface::class);
        if (!$moduleList instanceof ModuleListInterface) {
            self::fail('The container does not resolve the module list.');
        }

        return $moduleList;
    }
}
