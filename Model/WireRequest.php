<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Exception\InvalidRequestException;
use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpMethod;
use Hryvinskyi\Llm\Api\Protocol\HttpRequestFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpRequestInterface;

/**
 * The two requests of the Messages protocol, under the connection's endpoint (the API's base address, such as
 * `https://api.anthropic.com/v1`):
 * - `POST <endpoint>/messages` with a JSON body, given MESSAGES_SECONDS in total: a model that thinks before it
 *   writes takes longer than the transport's default allows;
 * - `GET <endpoint>/models`, one page of the model list, which costs no tokens, with the transport's default
 *   timeout; its paging parameters go into the query.
 *
 * Both carry `anthropic-version: API_VERSION`, the version of the API whose request and answer this module reads:
 * a service that is sent no version answers in the oldest one it keeps. The credential goes into the `x-api-key`
 * header and nowhere else: not the path, not the body. The paths are fixed here; an endpoint a merchant types never
 * chooses them.
 */
class WireRequest
{
    public const MESSAGES_PATH = '/messages';
    public const MODELS_PATH = '/models';
    public const MESSAGES_SECONDS = 120;
    public const API_VERSION = '2026-10-21';
    public const VERSION_HEADER = 'anthropic-version';
    public const CREDENTIAL_HEADER = 'x-api-key';
    public const JSON = 'application/json';

    /**
     * @param HttpRequestFactoryInterface $requests
     */
    public function __construct(
        private readonly HttpRequestFactoryInterface $requests
    ) {
    }

    /**
     * The request that sends a message's body over a connection
     *
     * @param ConnectionInterface $connection
     * @param string $body
     * @return HttpRequestInterface
     * @throws InvalidRequestException when the credential cannot be a header value; the message names no value
     */
    public function messages(ConnectionInterface $connection, string $body): HttpRequestInterface
    {
        return $this->requests->create(
            $connection,
            HttpMethod::Post,
            self::MESSAGES_PATH,
            ['Content-Type' => self::JSON] + $this->headers($connection),
            $body,
            self::MESSAGES_SECONDS
        );
    }

    /**
     * The request for one page of the models a connection's credential may use
     *
     * @param ConnectionInterface $connection
     * @param array<string,string> $query the page's parameters
     * @return HttpRequestInterface
     * @throws InvalidRequestException when the credential cannot be a header value or a parameter breaks the
     *     query's rules; the message names no value
     */
    public function models(ConnectionInterface $connection, array $query = []): HttpRequestInterface
    {
        return $this->requests->create(
            $connection,
            HttpMethod::Get,
            self::MODELS_PATH,
            $this->headers($connection),
            '',
            0,
            $query
        );
    }

    /**
     * The headers every request carries: what it accepts, the API version and, when one is set, the credential
     *
     * @param ConnectionInterface $connection
     * @return array<string, string>
     */
    private function headers(ConnectionInterface $connection): array
    {
        $headers = ['Accept' => self::JSON, self::VERSION_HEADER => self::API_VERSION];
        $credential = $connection->getCredential();
        if ($credential !== '') {
            $headers[self::CREDENTIAL_HEADER] = $credential;
        }

        return $headers;
    }
}
