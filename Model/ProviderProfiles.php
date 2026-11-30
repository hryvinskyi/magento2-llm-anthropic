<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Exception\InvalidDeclarationException;

/**
 * What differs between the providers that speak the Messages API, as data declared in `di.xml` under the
 * provider's code: `effort` and `thinking_headroom`.
 *
 * - `effort` is the `output_config.effort` a request is sent with: `low`, `medium`, `high`, `xhigh` or `max`.
 *   Undeclared, none is sent and the model's own default applies, which every model takes, including one that
 *   does not know the parameter.
 * - `thinking_headroom` is the number of tokens added to a request's output cap, 0 (the default) to 200 000: a
 *   model that thinks before it writes counts that thinking against the same `max_tokens`, so without room for
 *   it a short answer can be cut off before its first word.
 *
 * A provider declared nowhere here gets both defaults. A profile with another key or a value outside these rules is
 * a declaration error, thrown when that provider's profile is read.
 */
class ProviderProfiles
{
    public const MAX_HEADROOM = 200000;

    private const KEY_EFFORT = 'effort';
    private const KEY_HEADROOM = 'thinking_headroom';
    private const EFFORTS = ['low' => true, 'medium' => true, 'high' => true, 'xhigh' => true, 'max' => true];

    /**
     * @param array<mixed> $profiles provider code => ['effort' => …, 'thinking_headroom' => …]
     */
    public function __construct(
        private readonly array $profiles = []
    ) {
    }

    /**
     * The effort a provider's requests are sent with; empty when none is sent
     *
     * @param string $providerCode
     * @return string
     * @throws InvalidDeclarationException when the provider's profile names another level
     */
    public function effort(string $providerCode): string
    {
        $effort = $this->profile($providerCode)[self::KEY_EFFORT] ?? '';
        if ($effort === '') {
            return '';
        }
        if (!is_string($effort) || !isset(self::EFFORTS[$effort])) {
            $this->refuse($providerCode, sprintf(
                'names an effort other than %s',
                implode(', ', array_keys(self::EFFORTS))
            ));
        }

        return $effort;
    }

    /**
     * The tokens added to a request's output cap for a provider
     *
     * @param string $providerCode
     * @return int
     * @throws InvalidDeclarationException when the provider's profile names no whole number in range
     */
    public function thinkingHeadroom(string $providerCode): int
    {
        $headroom = filter_var(
            $this->profile($providerCode)[self::KEY_HEADROOM] ?? 0,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0, 'max_range' => self::MAX_HEADROOM]]
        );
        if (!is_int($headroom)) {
            $this->refuse($providerCode, sprintf('names a thinking headroom outside 0-%d', self::MAX_HEADROOM));
        }

        return $headroom;
    }

    /**
     * The declared profile of a provider; empty when it has none
     *
     * @param string $providerCode
     * @return array<mixed>
     * @throws InvalidDeclarationException when the profile is not a map of the known keys
     */
    private function profile(string $providerCode): array
    {
        $profile = $this->profiles[$providerCode] ?? [];
        if (!is_array($profile)) {
            $this->refuse($providerCode, 'is declared as something other than an array of settings');
        }
        $unknown = array_diff(array_map('strval', array_keys($profile)), [self::KEY_EFFORT, self::KEY_HEADROOM]);
        if ($unknown !== []) {
            $this->refuse($providerCode, sprintf('declares unknown settings: %s', implode(', ', $unknown)));
        }

        return $profile;
    }

    /**
     * Refuse a provider's profile
     *
     * @param string $providerCode
     * @param string $problem
     * @return never
     * @throws InvalidDeclarationException
     */
    private function refuse(string $providerCode, string $problem): never
    {
        throw new InvalidDeclarationException(
            InvalidDeclarationException::REASON_DEFINITION,
            sprintf('The Messages profile of provider "%s" %s.', $providerCode, $problem)
        );
    }
}
