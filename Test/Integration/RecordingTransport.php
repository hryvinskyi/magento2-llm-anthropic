<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Integration;

use Hryvinskyi\Llm\Api\Protocol\HttpExchangeInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpRequestInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpTransportInterface;

/**
 * A transport for the tests: it sends nothing, records every request and answers each with the next scripted
 * exchange
 */
class RecordingTransport implements HttpTransportInterface
{
    /**
     * @var list<HttpRequestInterface>
     */
    public array $sent = [];

    /**
     * @var list<HttpExchangeInterface>
     */
    private array $script = [];

    /**
     * Answer the next requests with these exchanges, in order
     *
     * @param HttpExchangeInterface ...$exchanges
     * @return void
     */
    public function script(HttpExchangeInterface ...$exchanges): void
    {
        $this->script = array_values($exchanges);
    }

    /**
     * @inheritDoc
     */
    public function send(HttpRequestInterface $request): HttpExchangeInterface
    {
        $this->sent[] = $request;
        $next = array_shift($this->script);
        if ($next === null) {
            throw new \LogicException('The test scripted no exchange for this request.');
        }

        return $next;
    }
}
