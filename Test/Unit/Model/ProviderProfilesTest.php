<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Api\Exception\InvalidDeclarationException;
use Hryvinskyi\LlmAnthropic\Model\ProviderProfiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The per-provider differences of the protocol as declared data: their defaults, and a bad declaration refused
 */
class ProviderProfilesTest extends TestCase
{
    public function testAProviderWithoutAProfileIsSentNoEffortAndNoHeadroom(): void
    {
        $profiles = new ProviderProfiles(['anthropic' => ['effort' => 'low']]);

        self::assertSame('', $profiles->effort('anthropic_compatible'));
        self::assertSame(0, $profiles->thinkingHeadroom('anthropic_compatible'));
    }

    public function testADeclaredProfileIsRead(): void
    {
        $profiles = new ProviderProfiles([
            'anthropic' => ['effort' => 'low', 'thinking_headroom' => '1024'],
            'other' => ['thinking_headroom' => 2048],
            'empty_effort' => ['effort' => ''],
        ]);

        self::assertSame('low', $profiles->effort('anthropic'));
        self::assertSame(1024, $profiles->thinkingHeadroom('anthropic'));
        self::assertSame('', $profiles->effort('other'));
        self::assertSame(2048, $profiles->thinkingHeadroom('other'));
        self::assertSame('', $profiles->effort('empty_effort'));
    }

    public function testEveryEffortLevelOfTheServiceIsAccepted(): void
    {
        foreach (['low', 'medium', 'high', 'xhigh', 'max'] as $effort) {
            self::assertSame($effort, (new ProviderProfiles(['p' => ['effort' => $effort]]))->effort('p'));
        }
    }

    /**
     * @param mixed $profile
     * @param string $read `effort` or `headroom`
     */
    #[DataProvider('badProfiles')]
    public function testABadProfileIsADeclarationErrorWhenItIsRead(mixed $profile, string $read): void
    {
        $profiles = new ProviderProfiles(['anthropic' => $profile]);
        $readers = [
            'effort' => static fn (): string => $profiles->effort('anthropic'),
            'headroom' => static fn (): int => $profiles->thinkingHeadroom('anthropic'),
        ];

        try {
            $readers[$read]();
            self::fail('A bad profile was read.');
        } catch (InvalidDeclarationException $exception) {
            self::assertSame(InvalidDeclarationException::REASON_DEFINITION, $exception->getReason());
            self::assertStringContainsString('"anthropic"', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function badProfiles(): array
    {
        return [
            'another effort' => [['effort' => 'adaptive'], 'effort'],
            'an effort in capitals' => [['effort' => 'LOW'], 'effort'],
            'an effort that is not a string' => [['effort' => 1], 'effort'],
            'a negative headroom' => [['thinking_headroom' => '-1'], 'headroom'],
            'a headroom with a fraction' => [['thinking_headroom' => '1.5'], 'headroom'],
            'a headroom above the bound' => [['thinking_headroom' => '200001'], 'headroom'],
            'a headroom that is a word' => [['thinking_headroom' => 'many'], 'headroom'],
            'an unknown setting' => [['thinking' => 'disabled'], 'effort'],
            'not an array' => ['low', 'headroom'],
        ];
    }
}
