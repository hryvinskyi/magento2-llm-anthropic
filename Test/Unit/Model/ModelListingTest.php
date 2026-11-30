<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\LlmAnthropic\Test\Unit\Model;

use Hryvinskyi\Llm\Api\Protocol\HttpMethod;
use Hryvinskyi\LlmAnthropic\Model\ModelListing;
use Hryvinskyi\LlmAnthropic\Test\Unit\AnthropicFixture;
use Hryvinskyi\LlmAnthropic\Test\Unit\Fake\ModelPageFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The model list the connection test reads: each page's request, authenticated and versioned like a writing, and
 * what a page's answer yields — the ids and the cursor, nothing else
 */
class ModelListingTest extends TestCase
{
    use AnthropicFixture;

    public function testTheFirstPageAsksForTheModelListWithTheCredentialInAHeaderOnly(): void
    {
        $request = $this->listing()->request($this->connection(), '');

        self::assertSame(HttpMethod::Get, $request->getMethod());
        self::assertSame('https://api.anthropic.com/v1', $request->getConnection()->getEndpoint());
        self::assertSame('/models', $request->getPath());
        self::assertSame(['limit' => '100'], $request->getQuery());
        self::assertSame([
            'Accept' => 'application/json',
            'anthropic-version' => '2026-10-21',
            'x-api-key' => self::key(),
        ], $request->getHeaders());
        self::assertSame('', $request->getBody());
        self::assertSame(0, $request->getTotalSeconds());
        self::assertStringNotContainsString(self::key(), $request->getPath());
        foreach ($request->getQuery() as $name => $value) {
            self::assertStringNotContainsString(self::key(), $name . '=' . $value);
        }
    }

    public function testALaterPageCarriesTheCursorInTheQuery(): void
    {
        $request = $this->listing()->request($this->connection(), 'claude-haiku-5-5');

        self::assertSame('/models', $request->getPath());
        self::assertSame(['limit' => '100', 'after_id' => 'claude-haiku-5-5'], $request->getQuery());
    }

    public function testACompatibleGatewayIsListedAtItsOwnAddressWithTheVersion(): void
    {
        $request = $this->listing()->request($this->compatibleConnection(), '');

        self::assertSame('http://127.0.0.1:8080/v1', $request->getConnection()->getEndpoint());
        self::assertSame('/models', $request->getPath());
        self::assertSame('2026-10-21', $request->getHeaders()['anthropic-version'] ?? null);
    }

    public function testAPageWithMoreNamesItsLastIdAsTheCursor(): void
    {
        $page = $this->listing()->read($this->delivered(200, self::json([
            'data' => [
                ['type' => 'model', 'id' => 'claude-haiku-5-5', 'display_name' => 'Claude Haiku 5.5'],
                ['type' => 'model', 'id' => 'claude-sonnet-5-5', 'display_name' => 'Claude Sonnet 5.5'],
            ],
            'has_more' => true,
            'first_id' => 'claude-haiku-5-5',
            'last_id' => 'claude-sonnet-5-5',
        ])));

        self::assertTrue($page->isReadable());
        self::assertSame(['claude-haiku-5-5', 'claude-sonnet-5-5'], $page->getModels());
        self::assertSame('claude-sonnet-5-5', $page->getNextCursor());
    }

    public function testPagingStopsWhenThePageSaysThereIsNoMore(): void
    {
        $page = $this->listing()->read($this->delivered(200, self::json([
            'data' => [['type' => 'model', 'id' => 'claude-haiku-5-5']],
            'has_more' => false,
            'last_id' => 'claude-haiku-5-5',
        ])));

        self::assertSame(['claude-haiku-5-5'], $page->getModels());
        self::assertSame('', $page->getNextCursor());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function documentsWithoutAFollowableCursor(): array
    {
        return [
            'no more flag' => [['data' => [], 'last_id' => 'claude-haiku-5-5']],
            'a more flag that is not true' => [['data' => [], 'has_more' => 'yes', 'last_id' => 'claude-haiku-5-5']],
            'no last id' => [['data' => [], 'has_more' => true]],
            'a last id that is a number' => [['data' => [], 'has_more' => true, 'last_id' => 42]],
            'a last id that is an object' => [['data' => [], 'has_more' => true, 'last_id' => ['id' => 'x']]],
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    #[DataProvider('documentsWithoutAFollowableCursor')]
    public function testACursorThatIsNotAStringOrNotAnnouncedIsEmpty(array $document): void
    {
        $page = $this->listing()->read($this->delivered(200, self::json($document)));

        self::assertTrue($page->isReadable());
        self::assertSame('', $page->getNextCursor());
    }

    public function testNothingButTheIdsIsTakenFromAModel(): void
    {
        $page = $this->listing()->read($this->delivered(200, self::json([
            'data' => [[
                'type' => 'model',
                'id' => 'claude-haiku-5-5',
                'display_name' => '<script>alert(1)</script>',
                'created_at' => '2026-10-01T00:00:00Z',
                'max_input_tokens' => 1000000,
            ]],
            'has_more' => false,
        ])));

        self::assertSame(['claude-haiku-5-5'], $page->getModels());
    }

    public function testIdsThatAreNotStringsAndEntriesThatAreNotModelsAreLeftOut(): void
    {
        $page = $this->listing()->read($this->delivered(
            200,
            '{"data":[{"id":7},{"id":null},{"id":["claude-x"]},"claude-bare",{"name":"claude-no-id"},'
            . '{"id":"claude-haiku-5-5"}],"has_more":false}'
        ));

        self::assertTrue($page->isReadable());
        self::assertSame(['claude-haiku-5-5'], $page->getModels());
    }

    public function testAnEmptyListIsAReadablePageWithoutModels(): void
    {
        $page = $this->listing()->read($this->delivered(200, '{"data":[],"has_more":false}'));

        self::assertTrue($page->isReadable());
        self::assertSame([], $page->getModels());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableBodies(): array
    {
        return [
            'empty' => [''],
            'not JSON' => ['<html>gateway error</html>'],
            'a string' => ['"claude-haiku-5-5"'],
            'a number' => ['42'],
            'null' => ['null'],
            'a list' => ['[{"id":"claude-haiku-5-5"}]'],
            'an object without data' => ['{"models":[{"id":"claude-haiku-5-5"}]}'],
            'data that is an object' => ['{"data":{"id":"claude-haiku-5-5"}}'],
            'data that is a string' => ['{"data":"claude-haiku-5-5"}'],
        ];
    }

    #[DataProvider('unreadableBodies')]
    public function testABodyThatIsNotTheModelListIsAnUnreadablePage(string $body): void
    {
        $page = $this->listing()->read($this->delivered(200, $body));

        self::assertFalse($page->isReadable());
        self::assertSame([], $page->getModels());
        self::assertSame('', $page->getNextCursor());
    }

    /**
     * The listing under test
     *
     * @return ModelListing
     */
    private function listing(): ModelListing
    {
        return new ModelListing($this->wireRequest(), new ModelPageFactory());
    }
}
