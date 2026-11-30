<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Model;

use Hryvinskyi\Llm\Api\Protocol\ConnectionInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpExchangeInterface;
use Hryvinskyi\Llm\Api\Protocol\HttpRequestInterface;
use Hryvinskyi\Llm\Api\Protocol\ModelListingInterface;
use Hryvinskyi\Llm\Api\Protocol\ModelPageFactoryInterface;
use Hryvinskyi\Llm\Api\Protocol\ModelPageInterface;

/**
 * The model list of the Messages protocol, the connection test of every provider that speaks it.
 *
 * Each page is `GET <endpoint>/models` with `limit` PAGE_SIZE, sent with the credential and the API version exactly
 * as a writing is. The API pages by model id: a page answers `has_more` and `last_id`, and the next page is asked
 * for with `after_id` set to that id. A page is read only as a JSON object whose `data` is a list; of each model
 * only its `id` is taken, and of the rest of the body only `has_more` and `last_id`, so no display name or other
 * text an endpoint sends goes further. The core keeps an id only when it is a model name.
 */
class ModelListing implements ModelListingInterface
{
    /**
     * The models asked for per page
     */
    public const PAGE_SIZE = 100;

    public const LIMIT_PARAMETER = 'limit';
    public const CURSOR_PARAMETER = 'after_id';

    /**
     * @param WireRequest $wireRequest
     * @param ModelPageFactoryInterface $pages
     */
    public function __construct(
        private readonly WireRequest $wireRequest,
        private readonly ModelPageFactoryInterface $pages
    ) {
    }

    /**
     * @inheritDoc
     */
    public function request(ConnectionInterface $connection, string $cursor): HttpRequestInterface
    {
        $query = [self::LIMIT_PARAMETER => (string) self::PAGE_SIZE];
        if ($cursor !== '') {
            $query[self::CURSOR_PARAMETER] = $cursor;
        }

        return $this->wireRequest->models($connection, $query);
    }

    /**
     * @inheritDoc
     */
    public function read(HttpExchangeInterface $exchange): ModelPageInterface
    {
        $document = json_decode($exchange->getBody());
        if (!$document instanceof \stdClass) {
            return $this->pages->unreadable();
        }
        $models = $document->data ?? null;
        if (!is_array($models)) {
            return $this->pages->unreadable();
        }
        $ids = [];
        foreach ($models as $model) {
            if ($model instanceof \stdClass && property_exists($model, 'id')) {
                $ids[] = $model->id;
            }
        }

        return $this->pages->create($ids, $this->nextCursor($document));
    }

    /**
     * The id after which the next page starts; empty when the page says there is no more
     *
     * @param \stdClass $document
     * @return string
     */
    private function nextCursor(\stdClass $document): string
    {
        $lastId = $document->last_id ?? null;

        return ($document->has_more ?? false) === true && is_string($lastId) ? $lastId : '';
    }
}
