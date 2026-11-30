<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Data\PriceSource;
use Hryvinskyi\Llm\Api\ModelCatalogueInterface;
use Hryvinskyi\Llm\Api\ModelPricesInterface;
use Hryvinskyi\Llm\Api\ProviderPresentationsInterface;
use Hryvinskyi\Llm\Model\Price\ManualPriceRows;
use Hryvinskyi\Llm\Model\Price\ManualPriceRules;
use Hryvinskyi\Llm\Model\Price\ModelPrices;
use Hryvinskyi\Llm\Model\Provider\ModelCatalogue;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

/**
 * What the module declares about its providers, read back through the real container, which checks every entry as
 * it builds the registry's readers: the hosted provider's models, the presentation of both providers, and the
 * prices a merchant enters in the "Prices you enter" field, saved the way the settings form saves them
 */
#[
    AppArea('adminhtml'),
    DbIsolation(true),
]
class AnthropicCatalogueTest extends TestCase
{
    use AnthropicDoubles;
    use SavesSettings;

    /**
     * Shared services that hold the catalogue or the manual price rows
     *
     * @var list<class-string>
     */
    private static array $holdersOfPrices = [
        ModelCatalogue::class,
        ManualPriceRules::class,
        ManualPriceRows::class,
        ModelPrices::class,
    ];

    protected function setUp(): void
    {
        $this->noteSettings();
        $this->forgetPrices();
    }

    protected function tearDown(): void
    {
        $this->restoreSettings();
        $this->forgetPrices();
    }

    public function testTheHostedProviderDeclaresItsPricedModels(): void
    {
        $catalogue = $this->service(ModelCatalogueInterface::class);
        $models = $catalogue->forProvider('anthropic');

        self::assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5', 'claude-opus-5-5'], array_keys($models));
        $haiku = $models['claude-haiku-5-5'];
        self::assertSame(
            'Fast and inexpensive. Fits short texts such as purposes and translations.',
            $haiku->getDescription()
        );
        self::assertSame(1000000, $haiku->getContextTokens());
        self::assertTrue($haiku->isRecommended());
        self::assertSame([], $haiku->getAliases());
        self::assertNotNull($haiku->getPrice());
        self::assertSame(100, $haiku->getPrice()->getInputNanoPerToken());
        self::assertSame(500, $haiku->getPrice()->getOutputNanoPerToken());
        $sonnet = $models['claude-sonnet-5-5'];
        self::assertSame('Stronger writing and reasoning, for longer texts.', $sonnet->getDescription());
        self::assertSame(1000000, $sonnet->getContextTokens());
        self::assertFalse($sonnet->isRecommended());
        self::assertSame([], $sonnet->getAliases());
        self::assertNotNull($sonnet->getPrice());
        self::assertSame(2000, $sonnet->getPrice()->getInputNanoPerToken());
        self::assertSame(10000, $sonnet->getPrice()->getOutputNanoPerToken());
        $opus = $models['claude-opus-5-5'];
        self::assertSame('The most capable. Rarely needed for what modules ask.', $opus->getDescription());
        self::assertSame(1000000, $opus->getContextTokens());
        self::assertFalse($opus->isRecommended());
        self::assertSame([], $opus->getAliases());
        self::assertNotNull($opus->getPrice());
        self::assertSame(4000, $opus->getPrice()->getInputNanoPerToken());
        self::assertSame(20000, $opus->getPrice()->getOutputNanoPerToken());
        self::assertSame('2026-11-14', $catalogue->pricesAsOf('anthropic'));
        $quote = $this->service(ModelPricesInterface::class)->priceOf('anthropic', 'claude-haiku-5-5');
        self::assertNotNull($quote);
        self::assertSame(PriceSource::Catalogue, $quote->getSource());
        self::assertSame('2026-11-14', $quote->getAsOf());
    }

    public function testTheCompatibleEndpointHasNoCatalogue(): void
    {
        self::assertSame([], $this->service(ModelCatalogueInterface::class)->forProvider('anthropic_compatible'));
        self::assertSame('', $this->service(ModelCatalogueInterface::class)->pricesAsOf('anthropic_compatible'));
    }

    public function testPricesEnteredForTheCompatibleEndpointAreItsManualPrices(): void
    {
        $this->saveRowsAsTheForm('provider_anthropic_compatible', 'manual_prices', [
            '_1' => ['model' => 'served-model-1', 'price_in' => '1.25', 'price_out' => '5'],
            '_2' => ['model' => '', 'price_in' => '', 'price_out' => ''],
        ]);
        $this->reread();

        $prices = $this->service(ModelPricesInterface::class);
        $quote = $prices->priceOf('anthropic_compatible', 'served-model-1');

        self::assertNotNull($quote);
        self::assertSame(PriceSource::Manual, $quote->getSource());
        self::assertSame(1250, $quote->getPrice()->getInputNanoPerToken());
        self::assertSame(5000, $quote->getPrice()->getOutputNanoPerToken());
        self::assertSame('', $quote->getAsOf());
        self::assertNull($prices->priceOf('anthropic_compatible', 'served-model-2'));
        self::assertNull($prices->priceOf('anthropic', 'served-model-1'));
    }

    public function testAPriceEnteredForAModelTheCatalogueDoesPriceIsRefused(): void
    {
        try {
            $this->saveRowsAsTheForm('provider_anthropic', 'manual_prices', [
                '_1' => ['model' => 'claude-sonnet-5-5', 'price_in' => '0.001', 'price_out' => '0.001'],
            ]);
            self::fail('A manual price for a model the catalogue prices was saved.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('Row 1', $exception->getMessage());
            self::assertStringContainsString('claude-sonnet-5-5', $exception->getMessage());
        }

        self::assertNull($this->stored('hryvinskyi_llm/provider_anthropic/manual_prices'));
    }

    public function testAModelTheCatalogueDoesNotNameMayBePricedByHand(): void
    {
        $this->saveRowsAsTheForm('provider_anthropic', 'manual_prices', [
            '_1' => ['model' => 'unlisted-model-1', 'price_in' => '2', 'price_out' => '8'],
        ]);
        $this->reread();

        $quote = $this->service(ModelPricesInterface::class)->priceOf('anthropic', 'unlisted-model-1');

        self::assertNotNull($quote);
        self::assertSame(PriceSource::Manual, $quote->getSource());
        self::assertSame(2000, $quote->getPrice()->getInputNanoPerToken());
        self::assertSame(8000, $quote->getPrice()->getOutputNanoPerToken());
        self::assertSame('', $quote->getAsOf());
        self::assertSame(
            PriceSource::Catalogue,
            $this->service(ModelPricesInterface::class)->priceOf('anthropic', 'claude-sonnet-5-5')?->getSource()
        );
    }

    public function testARowThatBreaksARuleIsRefusedNamingTheRow(): void
    {
        try {
            $this->saveRowsAsTheForm('provider_anthropic_compatible', 'manual_prices', [
                '_1' => ['model' => 'served-model-1', 'price_in' => '1.25', 'price_out' => ''],
            ]);
            self::fail('A manual price without its output price was saved.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('Row 1', $exception->getMessage());
        }

        self::assertNull($this->stored('hryvinskyi_llm/provider_anthropic_compatible/manual_prices'));
    }

    public function testBothProvidersArePresented(): void
    {
        $presentations = $this->service(ProviderPresentationsInterface::class);

        $hosted = $presentations->of('anthropic');
        self::assertSame('Claude models.', $hosted->getDescription());
        self::assertSame('cloud', $hosted->getIcon());
        self::assertSame('sk-ant-...', $hosted->getKeyHint());
        self::assertSame(
            'Create one in the Anthropic console; it needs no permission beyond using models.',
            $hosted->getConsoleHint()
        );
        self::assertSame(10, $hosted->getSortOrder());

        $compatible = $presentations->of('anthropic_compatible');
        self::assertSame(
            'A service that speaks this API, or a model you host. Needs a base URL.',
            $compatible->getDescription()
        );
        self::assertSame('dns', $compatible->getIcon());
        self::assertSame('', $compatible->getKeyHint());
        self::assertSame('The key or token your endpoint expects.', $compatible->getConsoleHint());
        self::assertSame(40, $compatible->getSortOrder());
    }

    /**
     * Read the configuration again, and build the price readers anew
     *
     * @return void
     */
    private function reread(): void
    {
        $this->service(ReinitableConfigInterface::class)->reinit();
        $this->forgetPrices();
    }

    /**
     * Drop every shared service that holds the catalogue or the manual price rows
     *
     * @return void
     */
    private function forgetPrices(): void
    {
        foreach (self::$holdersOfPrices as $holder) {
            $this->testObjectManager()->removeSharedInstance($holder);
        }
    }
}
