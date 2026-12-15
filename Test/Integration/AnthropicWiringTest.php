<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Data\Ability;
use Hryvinskyi\Llm\Api\Protocol\ProtocolPoolInterface;
use Hryvinskyi\Llm\Api\ProviderRegistryInterface;
use Hryvinskyi\Llm\Model\Connection\ListingPool;
use Hryvinskyi\Llm\Model\Connection\ProbePool;
use Hryvinskyi\LlmAnthropic\Model\ModelListing;
use Hryvinskyi\LlmAnthropic\Model\MessagesProtocol;
use Hryvinskyi\LlmAnthropic\Model\ProviderProfiles;
use Magento\Config\Model\Config\TypePool;
use PHPUnit\Framework\TestCase;

/**
 * What the module adds to the core's pools, read back through the real container: its two providers, its writing
 * protocol, its model list as the connection test, the providers' profiles, and its credential paths marked
 * sensitive
 */
class AnthropicWiringTest extends TestCase
{
    use AnthropicDoubles;

    public function testTheHostedProviderIsDeclared(): void
    {
        $provider = $this->service(ProviderRegistryInterface::class)->get('anthropic');

        self::assertSame('Anthropic', $provider->getLabel());
        self::assertSame('anthropic_messages', $provider->getProtocol());
        self::assertSame([Ability::Writing, Ability::Conversation], $provider->getAbilities());
        self::assertSame('https://api.anthropic.com/v1', $provider->getDefaultEndpoint());
        self::assertSame('claude-haiku-5-5', $provider->getDefaultModel());
        self::assertTrue($provider->requiresCredential());
        self::assertFalse($provider->requiresEndpoint());
    }

    public function testTheCompatibleGatewayProviderIsDeclared(): void
    {
        $provider = $this->service(ProviderRegistryInterface::class)->get('anthropic_compatible');

        self::assertSame('Anthropic-compatible endpoint', $provider->getLabel());
        self::assertSame('anthropic_messages', $provider->getProtocol());
        self::assertSame([Ability::Writing, Ability::Conversation], $provider->getAbilities());
        self::assertSame('', $provider->getDefaultEndpoint());
        self::assertSame('', $provider->getDefaultModel());
        self::assertTrue($provider->requiresCredential());
        self::assertTrue($provider->requiresEndpoint());
    }

    public function testBothProvidersWriteConverseAndEstimateDecisions(): void
    {
        $registry = $this->service(ProviderRegistryInterface::class);

        foreach (['anthropic', 'anthropic_compatible'] as $code) {
            self::assertArrayHasKey($code, $registry->forAbility(Ability::Writing));
            self::assertArrayHasKey($code, $registry->forAbility(Ability::Conversation));
            self::assertArrayNotHasKey($code, $registry->forAbility(Ability::Decision));
            self::assertArrayHasKey($code, $registry->forDecisionByEstimate());
        }
    }

    public function testTheWritingAndDecisionPoolResolvesTheMessagesProtocolForWriting(): void
    {
        $pool = $this->service(ProtocolPoolInterface::class);

        self::assertInstanceOf(MessagesProtocol::class, $pool->writing('anthropic_messages'));
        self::assertNull($pool->decision('anthropic_messages'));
    }

    public function testTheListingPoolAnswersTheModelListAndNoProbeIsLeft(): void
    {
        self::assertInstanceOf(ModelListing::class, $this->service(ListingPool::class)->get('anthropic_messages'));
        self::assertNull($this->service(ProbePool::class)->get('anthropic_messages'));
    }

    public function testTheProfilesAskForLowEffortOnTheHostedProviderAndHeadroomOnBoth(): void
    {
        $profiles = $this->service(ProviderProfiles::class);

        self::assertSame('low', $profiles->effort('anthropic'));
        self::assertSame(1024, $profiles->thinkingHeadroom('anthropic'));
        self::assertSame('', $profiles->effort('anthropic_compatible'));
        self::assertSame(1024, $profiles->thinkingHeadroom('anthropic_compatible'));
    }

    public function testBothCredentialPathsAreSensitive(): void
    {
        $types = $this->service(TypePool::class);

        self::assertTrue($types->isPresent('hryvinskyi_llm/provider_anthropic/credential', TypePool::TYPE_SENSITIVE));
        self::assertTrue(
            $types->isPresent('hryvinskyi_llm/provider_anthropic_compatible/credential', TypePool::TYPE_SENSITIVE)
        );
    }
}
