<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Data\ConnectionRefusal;
use Hryvinskyi\Llm\Api\ProviderStatusInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\DbIsolation;
use PHPUnit\Framework\TestCase;

/**
 * The providers' settings saved through the fields this module declares, the way the admin form saves them: the
 * key is stored encrypted and bound to the origin of the endpoint it was saved with, the platform hands it back
 * decrypted, and a key is never aimed at another endpoint by editing the endpoint alone
 */
#[
    AppArea('adminhtml'),
    DbIsolation(true),
]
class ProviderSettingsFormTest extends TestCase
{
    use AnthropicDoubles;
    use SavesSettings;

    private const KEY = 'sk-ant-integration-7a2c';

    protected function setUp(): void
    {
        $this->noteSettings();
    }

    protected function tearDown(): void
    {
        $this->restoreSettings();
    }

    public function testAKeyForTheHostedProviderIsStoredEncryptedAndBoundToTheDefaultOrigin(): void
    {
        $this->saveAsTheForm(['provider_anthropic' => ['credential' => self::KEY]]);

        $stored = $this->stored('hryvinskyi_llm/provider_anthropic/credential');
        self::assertNotNull($stored);
        self::assertNotSame(self::KEY, $stored);
        self::assertSame(self::KEY, $this->service(EncryptorInterface::class)->decrypt($stored));
        self::assertSame(
            'https://api.anthropic.com',
            $this->stored('hryvinskyi_llm/provider_anthropic/credential_origin')
        );
        $status = $this->service(ProviderStatusInterface::class)->of('anthropic');
        self::assertTrue($status->isCredentialSet());
        self::assertSame('https://api.anthropic.com', $status->getBoundOrigin());
        self::assertSame('https://api.anthropic.com', $status->getEndpointOrigin());
        self::assertNull($status->getRefusal());
        self::assertTrue($status->isUsable());
    }

    public function testAKeyAndAnEndpointForTheCompatibleProviderAreBoundToThatEndpoint(): void
    {
        $this->saveAsTheForm(['provider_anthropic_compatible' => [
            'credential' => self::KEY,
            'endpoint' => 'https://gateway.example.test/v1/',
            'model' => 'served-model-1',
        ]]);

        self::assertSame(
            'https://gateway.example.test/v1',
            $this->stored('hryvinskyi_llm/provider_anthropic_compatible/endpoint')
        );
        self::assertSame('served-model-1', $this->stored('hryvinskyi_llm/provider_anthropic_compatible/model'));
        self::assertSame(
            'https://gateway.example.test',
            $this->stored('hryvinskyi_llm/provider_anthropic_compatible/credential_origin')
        );
        self::assertNotSame(self::KEY, $this->stored('hryvinskyi_llm/provider_anthropic_compatible/credential'));
        $status = $this->service(ProviderStatusInterface::class)->of('anthropic_compatible');
        self::assertSame('https://gateway.example.test', $status->getBoundOrigin());
        self::assertTrue($status->isUsable());
    }

    public function testTheObscuredKeySavedWithAnotherEndpointLeavesTheProviderUnusable(): void
    {
        $this->saveAsTheForm(['provider_anthropic_compatible' => [
            'credential' => self::KEY,
            'endpoint' => 'https://gateway.example.test/v1',
            'model' => 'served-model-1',
        ]]);

        $this->saveAsTheForm(['provider_anthropic_compatible' => [
            'credential' => '******',
            'endpoint' => 'https://elsewhere.example.test/v1',
            'model' => 'served-model-1',
        ]]);

        $status = $this->service(ProviderStatusInterface::class)->of('anthropic_compatible');
        self::assertTrue($status->isCredentialSet());
        self::assertSame('https://gateway.example.test', $status->getBoundOrigin());
        self::assertSame('https://elsewhere.example.test', $status->getEndpointOrigin());
        self::assertSame(ConnectionRefusal::OriginMismatch, $status->getRefusal());
        self::assertFalse($status->isUsable());
    }

    public function testACompatibleProvidersKeyWithoutAnEndpointIsRefused(): void
    {
        try {
            $this->saveAsTheForm(['provider_anthropic_compatible' => [
                'credential' => self::KEY,
                'endpoint' => '',
                'model' => 'served-model-1',
            ]]);
            self::fail('A key without the endpoint it is for was saved.');
        } catch (LocalizedException $exception) {
            self::assertSame(
                'Enter the endpoint this key is for: Anthropic-compatible endpoint has no default endpoint.',
                $exception->getMessage()
            );
            self::assertStringNotContainsString(self::KEY, $exception->getMessage());
        }

        self::assertNull($this->stored('hryvinskyi_llm/provider_anthropic_compatible/credential'));
        self::assertNull($this->stored('hryvinskyi_llm/provider_anthropic_compatible/credential_origin'));
    }

    public function testTheModelsOfBothProvidersAreStoredAtThePublishedPaths(): void
    {
        $this->saveAsTheForm([
            'provider_anthropic' => ['model' => 'claude-haiku-5-5', 'strong_model' => 'claude-sonnet-5-5'],
            'provider_anthropic_compatible' => ['model' => 'served-model-1', 'strong_model' => 'served-model-2'],
        ]);

        self::assertSame('claude-haiku-5-5', $this->stored('hryvinskyi_llm/provider_anthropic/model'));
        self::assertSame('claude-sonnet-5-5', $this->stored('hryvinskyi_llm/provider_anthropic/strong_model'));
        self::assertSame('served-model-2', $this->stored('hryvinskyi_llm/provider_anthropic_compatible/strong_model'));
    }
}
