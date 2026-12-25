<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Foundation\ValidationException;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Walsgit\Feeder\Event\FeedSaving;
use Walsgit\Feeder\Extend\Feeder;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Http\FeedFetcher;
use Walsgit\Feeder\Tests\integration\CheckedPublisher;

class FeedApiTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const FEED_URL = 'https://93.184.215.14/feed.xml';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'walsgit-feeder');
        $this->extend((new Feeder())->settings('test', TestSettingsValidator::class));

        $this->setting('flarum-tags.min_primary_tags', '0');
        $this->setting('flarum-tags.max_primary_tags', '1');
        $this->setting('flarum-tags.min_secondary_tags', '0');
        $this->setting('flarum-tags.max_secondary_tags', '3');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'tags' => [
                ['id' => 1, 'name' => 'News', 'slug' => 'news', 'position' => 0],
            ],
            Feed::class => [
                ['id' => 1, 'url' => self::FEED_URL, 'user_id' => 2, 'tag_ids' => '[1]', 'publisher' => 'discussion', 'is_enabled' => true, 'full_content' => false, 'future_items_only' => false, 'initial_items' => 100, 'error_count' => 0, 'settings' => json_encode(['other' => ['kept' => true]])],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     */
    private function sendFeed(string $method, string $path, array $attributes, array $relationships = [], int $as = 1): ResponseInterface
    {
        return $this->send($this->request($method, $path, [
            'authenticatedAs' => $as,
            'json' => ['data' => array_filter([
                'type' => 'walsgit-feeder-feeds',
                'id' => str_contains($path, '/1') ? '1' : null,
                'attributes' => $attributes,
                'relationships' => $relationships,
            ])],
        ]));
    }

    private function author(int $id = 2): array
    {
        return ['user' => ['data' => ['type' => 'users', 'id' => (string) $id]]];
    }

    public function test_only_admins_can_use_the_api(): void
    {
        $this->assertSame(403, $this->send($this->request('GET', '/api/walsgit-feeder-feeds'))->getStatusCode());
        $this->assertSame(403, $this->send($this->request('GET', '/api/walsgit-feeder-feeds', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(403, $this->sendFeed('POST', '/api/walsgit-feeder-feeds', ['url' => self::FEED_URL], $this->author(), 2)->getStatusCode());
        $this->assertSame(403, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(403, $this->send($this->request('DELETE', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 2]))->getStatusCode());

        $this->assertSame(403, $this->send($this->request('GET', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(403, $this->sendFeed('PATCH', '/api/walsgit-feeder-feeds/1', ['isEnabled' => false], [], 2)->getStatusCode());
        $this->assertSame(403, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/publish-pending', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertSame(403, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/skip-pending', ['authenticatedAs' => 2]))->getStatusCode());
        $this->assertTrue(Feed::query()->findOrFail(1)->is_enabled);

        $response = $this->send($this->request('GET', '/api/walsgit-feeder-feeds', ['authenticatedAs' => 1]));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, json_decode((string) $response->getBody(), true)['data']);
    }

    public function test_admin_creates_a_feed(): void
    {
        $response = $this->sendFeed('POST', '/api/walsgit-feeder-feeds', [
            'url' => 'https://example.com/rss',
            'title' => 'Example',
            'tagIds' => [1],
            'intervalMinutes' => 30,
            'fullContent' => true,
            'settings' => ['test' => ['mode' => 'posts']],
        ], $this->author());

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];
        $feed = Feed::query()->findOrFail($data['id']);

        $this->assertSame('https://example.com/rss', $feed->url);
        $this->assertSame([1], $feed->tag_ids);
        $this->assertSame(30, $feed->interval_minutes);
        $this->assertTrue($feed->full_content);
        $this->assertTrue($feed->is_enabled);
        $this->assertSame('discussion', $feed->publisher);
        $this->assertSame(2, $feed->user_id);
        $this->assertSame(['test' => ['mode' => 'posts']], $feed->settings);
        $this->assertSame(0, $data['attributes']['itemCount']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidFeeds(): array
    {
        return [
            'not http' => [['url' => 'ftp://example.com/rss']],
            'not a url' => [['url' => 'example']],
            'interval too short' => [['url' => 'https://example.com/rss', 'intervalMinutes' => 1]],
            'unknown publisher' => [['url' => 'https://example.com/rss', 'publisher' => 'nope']],
            'unknown tag' => [['url' => 'https://example.com/rss', 'tagIds' => [999]]],
            'tags not a list' => [['url' => 'https://example.com/rss', 'tagIds' => ['a' => 1]]],
            'unknown settings namespace' => [['url' => 'https://example.com/rss', 'settings' => ['pro' => ['mode' => 'posts']]]],
            'settings refused by their validator' => [['url' => 'https://example.com/rss', 'settings' => ['test' => ['mode' => 'x', 'extra' => 1]]]],
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('invalidFeeds')]
    public function test_invalid_feeds_are_rejected(array $attributes): void
    {
        $response = $this->sendFeed('POST', '/api/walsgit-feeder-feeds', $attributes, $this->author());

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, Feed::query()->count());
    }

    public function test_the_author_is_optional(): void
    {
        $response = $this->sendFeed('POST', '/api/walsgit-feeder-feeds', ['url' => 'https://example.com/rss']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Feed::query()->latest('id')->firstOrFail()->user_id);
    }

    public function test_a_feed_created_with_its_url_only_gets_the_defaults(): void
    {
        $response = $this->sendFeed('POST', '/api/walsgit-feeder-feeds', ['url' => 'https://example.com/rss']);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $feed = Feed::query()->latest('id')->firstOrFail();
        $this->assertNull($feed->title);
        $this->assertNull($feed->tag_ids);
        $this->assertSame('discussion', $feed->publisher);
        $this->assertTrue($feed->is_enabled);
        $this->assertTrue($feed->auto_publish);
        $this->assertTrue($feed->future_items_only);
        $this->assertNull($feed->settings);
        $this->assertFalse($feed->full_content);
        $this->assertFalse($feed->use_item_date);
        $this->assertSame(5, $feed->initial_items);
        $this->assertNull($feed->interval_minutes);
        $this->assertNull($feed->user_id);
    }

    public function test_the_list_returns_every_feed(): void
    {
        $this->app();
        Feed::query()->insert(array_map(
            fn (int $i) => ['url' => "https://example.com/$i", 'is_enabled' => $i % 2 === 0],
            range(1, 60),
        ));

        $response = $this->send($this->request('GET', '/api/walsgit-feeder-feeds', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertCount(61, json_decode((string) $response->getBody(), true)['data']);
    }

    public function test_two_feeds_can_have_the_same_url(): void
    {
        $response = $this->sendFeed('POST', '/api/walsgit-feeder-feeds', ['url' => self::FEED_URL]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(2, Feed::query()->where('url', self::FEED_URL)->count());
    }

    public function test_update_keeps_the_settings_of_other_namespaces(): void
    {
        $response = $this->sendFeed('PATCH', '/api/walsgit-feeder-feeds/1', [
            'isEnabled' => false,
            'settings' => ['test' => ['mode' => 'discussions']],
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $feed = Feed::query()->findOrFail(1);
        $this->assertFalse($feed->is_enabled);
        // MySQL's JSON type does not keep key order.
        $settings = $feed->settings ?? [];
        ksort($settings);
        $this->assertSame(['other' => ['kept' => true], 'test' => ['mode' => 'discussions']], $settings);
    }

    public function test_delete_removes_the_feed(): void
    {
        $this->assertSame(204, $this->send($this->request('DELETE', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertNull(Feed::query()->find(1));
    }

    /**
     * Imports the 3 items of the fixture feed: 3 discussions.
     */
    private function importFixtureFeed(): void
    {
        $this->app();
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml')),
        ]))]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher($client));

        $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]));
        $this->assertSame(3, Discussion::query()->count());
    }

    public function test_delete_keeps_the_discussions_by_default(): void
    {
        $this->importFixtureFeed();

        $response = $this->send($this->request('GET', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1]));
        $this->assertSame(3, json_decode((string) $response->getBody(), true)['data']['attributes']['discussionCount']);

        $this->assertSame(204, $this->send($this->request('DELETE', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertSame(3, Discussion::query()->count());
    }

    public function test_delete_can_delete_the_discussions_too(): void
    {
        $this->importFixtureFeed();

        $request = $this->request('DELETE', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1])->withQueryParams(['deleteDiscussions' => '1']);

        $response = $this->send($request);
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Feed::query()->find(1));
        $this->assertSame(0, Discussion::query()->count());
    }

    public function test_only_the_discussions_created_by_the_feed_are_counted_and_deleted(): void
    {
        $post = fn (int $id, int $discussionId, int $number, int $userId) => [
            'id' => $id, 'discussion_id' => $discussionId, 'number' => $number, 'user_id' => $userId, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now(),
        ];
        $item = fn (int $id, int $discussionId, int $postId) => [
            'id' => $id, 'feed_id' => 1, 'guid_hash' => str_repeat((string) $id, 64), 'guid' => "item-$id", 'status' => 'published', 'discussion_id' => $discussionId, 'post_id' => $postId,
        ];

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Created by the feed', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 2, 'created_at' => Carbon::now()],
                ['id' => 2, 'title' => 'Created by a member', 'user_id' => 2, 'first_post_id' => 3, 'comment_count' => 3, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                $post(1, 1, 1, 2),
                $post(2, 1, 2, 1),
                $post(3, 2, 1, 2),
                $post(4, 2, 2, 1), // The feed's reply.
                $post(5, 2, 3, 2),
            ],
            FeedItem::class => [
                $item(1, 1, 1),
                $item(2, 1, 1), // Two items in one post: still one discussion.
                $item(3, 2, 4),
            ],
        ]);

        $attributes = function (string $path): array {
            $data = json_decode((string) $this->send($this->request('GET', $path, ['authenticatedAs' => 1]))->getBody(), true)['data'];

            return ($data[0] ?? $data)['attributes'];
        };
        $this->assertSame(1, $attributes('/api/walsgit-feeder-feeds')['discussionCount']);
        $this->assertSame(1, $attributes('/api/walsgit-feeder-feeds/1')['discussionCount']);

        $request = $this->request('DELETE', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1])->withQueryParams(['deleteDiscussions' => '1']);
        $response = $this->send($request);

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Feed::query()->find(1));
        $this->assertNull(Discussion::query()->find(1));
        $this->assertSame(3, Discussion::query()->find(2)?->first_post_id);
        $this->assertSame([3, 4, 5], Post::query()->orderBy('id')->pluck('id')->all());
    }

    public function test_pending_items_can_be_skipped_or_published(): void
    {
        $this->app();
        $rss = fn () => new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml'));
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([$rss(), $rss()]))]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher($client));
        Feed::query()->whereKey(1)->update(['auto_publish' => false]);

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]));
        $this->assertSame(3, json_decode((string) $response->getBody(), true)['data']['attributes']['pendingItemCount']);
        $this->assertSame(0, Discussion::query()->count());

        $skip = fn (int $id) => $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/skip-pending', ['authenticatedAs' => 1])->withQueryParams(['itemId' => (string) $id]));
        $first = (int) FeedItem::query()->where('guid', 'urn:example:1')->value('id');
        $this->assertSame(200, $skip($first)->getStatusCode());
        $this->assertSame(422, $skip($first)->getStatusCode(), 'A skipped item is no longer pending.');

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/publish-pending', ['authenticatedAs' => 1]));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, json_decode((string) $response->getBody(), true)['data']['attributes']['pendingItemCount']);
        $this->assertSame(2, Discussion::query()->count());
        $this->assertSame(FeedItem::STATUS_SKIPPED, FeedItem::query()->find($first)?->status);
    }

    public function test_all_pending_items_can_be_skipped(): void
    {
        $this->prepareDatabase([
            FeedItem::class => [
                ['id' => 1, 'feed_id' => 1, 'guid_hash' => str_repeat('a', 64), 'guid' => 'a', 'status' => 'pending'],
                ['id' => 2, 'feed_id' => 1, 'guid_hash' => str_repeat('b', 64), 'guid' => 'b', 'status' => 'pending'],
                ['id' => 3, 'feed_id' => 1, 'guid_hash' => str_repeat('c', 64), 'guid' => 'c', 'status' => 'failed'],
            ],
        ]);

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/skip-pending', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['skipped', 'skipped', 'failed'], FeedItem::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_items_gone_from_the_feed_are_left_out(): void
    {
        $gone = ['feed_id' => 1, 'gone_at' => Carbon::now()];
        $this->prepareDatabase([
            FeedItem::class => [
                ['id' => 1, 'guid_hash' => str_repeat('a', 64), 'guid' => 'a', 'status' => 'pending'] + $gone,
                ['id' => 2, 'guid_hash' => str_repeat('b', 64), 'guid' => 'b', 'status' => 'failed'] + $gone,
                ['id' => 3, 'guid_hash' => str_repeat('c', 64), 'guid' => 'c', 'status' => 'pending', 'feed_id' => 1, 'gone_at' => null],
            ],
        ]);

        $response = $this->send($this->request('GET', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1])->withQueryParams(['include' => 'latestItems']));
        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertSame(1, $data['attributes']['itemCount']);
        $this->assertSame(1, $data['attributes']['pendingItemCount']);
        $this->assertSame(0, $data['attributes']['failedItemCount']);
        $this->assertSame(['3'], array_column($data['relationships']['latestItems']['data'], 'id'));
        $this->assertNull($data['attributes']['run']);

        $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/skip-pending', ['authenticatedAs' => 1]));
        $this->assertSame(['pending', 'failed', 'skipped'], FeedItem::query()->orderBy('id')->pluck('status')->all());
    }

    public function test_fetch_now_runs_the_feed(): void
    {
        $this->app();
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml')),
        ]))]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher($client));

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(3, FeedItem::query()->where('feed_id', 1)->where('status', 'published')->count(), (string) Feed::query()->find(1)?->last_error.' '.FeedItem::query()->value('error'));
        $attributes = json_decode((string) $response->getBody(), true)['data']['attributes'];
        $this->assertSame(3, $attributes['itemCount']);
        $this->assertSame(['published' => 3, 'pending' => 0, 'deferred' => 0, 'failed' => 0, 'filtered' => 0, 'gone' => 0], $attributes['run']);
    }

    public function test_a_disabled_feed_cannot_be_fetched_or_retried(): void
    {
        $this->prepareDatabase([
            FeedItem::class => [
                ['id' => 1, 'feed_id' => 1, 'guid' => 'urn:example:1', 'guid_hash' => hash('sha256', 'urn:example:1'), 'status' => 'failed', 'error' => 'Validation failed'],
            ],
        ]);
        $this->mockFeedResponse();
        Feed::query()->whereKey(1)->update(['is_enabled' => false]);

        $this->assertSame(422, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertSame(422, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1]))->getStatusCode());
        $this->assertSame(0, FeedItem::query()->where('status', 'published')->count());
        $this->assertSame(1, FeedItem::query()->where('status', 'failed')->count(), 'Failed items are kept.');
    }

    public function test_enabling_a_feed_again_resets_its_errors(): void
    {
        $this->app();
        Feed::query()->whereKey(1)->update(['is_enabled' => false, 'error_count' => 4, 'last_error' => 'HTTP error 404', 'next_fetch_at' => Carbon::now()->addDay()]);

        $response = $this->send($this->request('PATCH', '/api/walsgit-feeder-feeds/1', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'walsgit-feeder-feeds', 'id' => '1', 'attributes' => ['isEnabled' => true]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $feed = Feed::query()->findOrFail(1);
        $this->assertTrue($feed->is_enabled);
        $this->assertSame(0, $feed->error_count);
        $this->assertNull($feed->last_error);
        $this->assertNull($feed->next_fetch_at);
    }

    private function mockFeedResponse(): void
    {
        $this->app();
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml')),
        ]))]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher($client));
    }

    public function test_retry_failed_imports_the_failed_items_again(): void
    {
        $this->prepareDatabase([
            FeedItem::class => [
                ['id' => 1, 'feed_id' => 1, 'guid' => 'urn:example:1', 'guid_hash' => hash('sha256', 'urn:example:1'), 'status' => 'failed', 'error' => 'Validation failed'],
            ],
        ]);
        $this->mockFeedResponse();

        $this->assertSame(403, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 2]))->getStatusCode());

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, FeedItem::query()->where('status', 'failed')->count());
        $this->assertSame(3, FeedItem::query()->where('status', 'published')->count());
    }

    public function test_retry_failed_can_retry_one_item_only(): void
    {
        $this->prepareDatabase([
            FeedItem::class => [
                ['id' => 1, 'feed_id' => 1, 'guid' => 'urn:example:1', 'guid_hash' => hash('sha256', 'urn:example:1'), 'status' => 'failed', 'error' => 'Validation failed'],
                ['id' => 2, 'feed_id' => 1, 'guid' => 'urn:example:2', 'guid_hash' => hash('sha256', 'urn:example:2'), 'status' => 'failed', 'error' => 'Validation failed'],
                ['id' => 3, 'feed_id' => 1, 'guid' => 'urn:example:3', 'guid_hash' => hash('sha256', 'urn:example:3'), 'status' => 'published'],
            ],
        ]);
        $this->mockFeedResponse();

        $this->assertSame(422, $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1])->withQueryParams(['itemId' => '3']))->getStatusCode(), 'A published item is not retried.');

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1])->withQueryParams(['itemId' => '1']));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(['urn:example:2'], FeedItem::query()->where('status', 'failed')->pluck('guid')->all());
        $this->assertSame(1, FeedItem::query()->where('guid', 'urn:example:1')->where('status', 'published')->count());
    }

    /**
     * @param list<Response> $responses
     */
    private function failedItems(array $responses): void
    {
        $this->prepareDatabase([
            FeedItem::class => array_map(
                fn (int $n) => ['id' => $n, 'feed_id' => 1, 'guid' => "urn:example:$n", 'guid_hash' => hash('sha256', "urn:example:$n"), 'status' => 'failed', 'error' => 'Validation failed'],
                [1, 2, 3]
            ),
        ]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher(new Client(['handler' => HandlerStack::create(new MockHandler($responses))])));
    }

    public function test_retry_failed_keeps_the_items_when_the_publisher_refuses_the_run(): void
    {
        $this->extend((new Feeder())->publisher(CheckedPublisher::class));
        CheckedPublisher::reset('The target is locked.');
        $this->failedItems([]);
        Feed::query()->whereKey(1)->update(['publisher' => 'checked']);

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('The target is locked.', json_decode((string) $response->getBody(), true)['data']['attributes']['lastError']);
        $this->assertSame([1, 2, 3], FeedItem::query()->where('status', 'failed')->orderBy('id')->pluck('id')->all());
    }

    public function test_retry_failed_keeps_the_items_when_the_feed_cannot_be_read(): void
    {
        $this->failedItems([new Response(500)]);

        $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1]));

        $this->assertSame([1, 2, 3], FeedItem::query()->where('status', 'failed')->orderBy('id')->pluck('id')->all());
    }

    public function test_retrying_every_item_of_a_feed_is_not_a_first_run(): void
    {
        $this->failedItems([new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml'))]);
        Feed::query()->whereKey(1)->update(['future_items_only' => true]);

        $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/retry-failed', ['authenticatedAs' => 1]));

        $this->assertSame(3, FeedItem::query()->where('status', 'published')->count(), 'They are published, not skipped as old items.');
    }

    public function test_publish_pending_is_refused_with_the_publisher_message(): void
    {
        $this->extend((new Feeder())->publisher(CheckedPublisher::class));
        CheckedPublisher::reset('The target is locked.');
        $this->failedItems([]);
        FeedItem::query()->update(['status' => 'pending', 'error' => null]);
        Feed::query()->whereKey(1)->update(['publisher' => 'checked', 'auto_publish' => false]);

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/publish-pending', ['authenticatedAs' => 1]));

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('Nothing was published: The target is locked.', (string) $response->getBody());
        $this->assertSame(3, FeedItem::query()->where('status', 'pending')->count());
    }

    public function test_feed_includes_its_latest_items_with_their_discussion(): void
    {
        $this->mockFeedResponse();
        $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]));

        $response = $this->send($this->request('GET', '/api/walsgit-feeder-feeds/1', ['authenticatedAs' => 1])->withQueryParams(['include' => 'latestItems.discussion']));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertCount(3, $body['data']['relationships']['latestItems']['data']);

        $types = array_count_values(array_column($body['included'], 'type'));
        $this->assertSame(3, $types['walsgit-feeder-items']);
        $this->assertSame(3, $types['discussions']);
    }

    /**
     * @param callable(FeedSaving): void $listener
     */
    private function onFeedSaving(callable $listener): void
    {
        $this->extend((new Extend\Event())->listen(FeedSaving::class, $listener));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function feedWrites(): array
    {
        return [
            'create' => ['POST', '/api/walsgit-feeder-feeds'],
            'update' => ['PATCH', '/api/walsgit-feeder-feeds/1'],
        ];
    }

    #[DataProvider('feedWrites')]
    public function test_feed_saving_sees_every_value_before_the_write(string $method, string $path): void
    {
        $seen = [];
        $this->onFeedSaving(function (FeedSaving $event) use (&$seen) {
            $seen[] = [
                'actor' => $event->actor->id,
                'author' => $event->feed->user?->id,
                'url' => $event->feed->url,
                'mode' => $event->feed->setting('test.mode'),
                'written' => Feed::query()->where('url', $event->feed->url)->exists(),
            ];
        });

        // Feed 1 belongs to user 2: the author changes on update.
        $response = $this->sendFeed($method, $path, [
            'url' => 'https://example.com/rss',
            'settings' => ['test' => ['mode' => 'posts']],
        ], $this->author(1));

        $this->assertSame($method === 'POST' ? 201 : 200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([['actor' => 1, 'author' => 1, 'url' => 'https://example.com/rss', 'mode' => 'posts', 'written' => false]], $seen);
    }

    #[DataProvider('feedWrites')]
    public function test_feed_saving_can_change_a_setting(string $method, string $path): void
    {
        $this->onFeedSaving(fn (FeedSaving $event) => $event->feed->setSetting('test.added', 'by listener'));

        $response = $this->sendFeed($method, $path, ['url' => 'https://example.com/rss']);

        $this->assertSame($method === 'POST' ? 201 : 200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true)['data'];
        $this->assertSame('by listener', $data['attributes']['settings']['test']['added']);
        $this->assertSame('by listener', Feed::query()->findOrFail($data['id'])->setting('test.added'));
    }

    #[DataProvider('feedWrites')]
    public function test_feed_saving_can_refuse_the_write(string $method, string $path): void
    {
        $this->onFeedSaving(function (): void {
            throw new ValidationException(['settings' => 'Refused by the listener.']);
        });

        $response = $this->sendFeed($method, $path, ['url' => 'https://example.com/rss'], $this->author(1));

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('Refused by the listener.', (string) $response->getBody());
        $feed = Feed::query()->sole();
        $this->assertSame(self::FEED_URL, $feed->url);
        $this->assertSame(2, $feed->user_id);
    }

    public function test_feed_saving_fires_when_only_the_publisher_changes(): void
    {
        $seen = [];
        $this->onFeedSaving(function (FeedSaving $event) use (&$seen) {
            $seen[] = [$event->feed->getOriginal('publisher'), $event->feed->publisher, $event->feed->user?->id];
        });
        $this->app();
        Feed::query()->whereKey(1)->update(['publisher' => 'removed']);

        $response = $this->sendFeed('PATCH', '/api/walsgit-feeder-feeds/1', ['publisher' => 'discussion']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([['removed', 'discussion', 2]], $seen);
    }

    public function test_feed_saving_does_not_fire_for_a_run(): void
    {
        $fired = 0;
        $this->onFeedSaving(function () use (&$fired) {
            $fired++;
        });
        $this->mockFeedResponse();

        $response = $this->send($this->request('POST', '/api/walsgit-feeder-feeds/1/fetch', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull(Feed::query()->findOrFail(1)->last_fetched_at);
        $this->assertSame(0, $fired);
    }

    #[DataProvider('feedWrites')]
    public function test_feed_saving_can_create_a_discussion(string $method, string $path): void
    {
        $this->onFeedSaving(function (FeedSaving $event) {
            /** @var Discussion $discussion */
            $discussion = resolve(JsonApi::class)
                ->forResource(DiscussionResource::class)
                ->forEndpoint('create')
                ->process([
                    'data' => [
                        'attributes' => ['title' => 'Made by a listener', 'content' => 'Hello there'],
                        'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
                    ],
                ], [], ['actor' => $event->feed->user]);

            $event->feed->setSetting('test.discussion', $discussion->id);
        });

        $response = $this->sendFeed($method, $path, ['url' => 'https://example.com/rss', 'title' => 'My feed'], $this->author());

        $this->assertSame($method === 'POST' ? 201 : 200, $response->getStatusCode(), (string) $response->getBody());
        $discussion = Discussion::query()->sole();
        $this->assertSame('Made by a listener', $discussion->title);
        $this->assertSame(2, $discussion->user_id);

        $data = json_decode((string) $response->getBody(), true)['data'];
        $this->assertSame('walsgit-feeder-feeds', $data['type']);
        $this->assertSame('My feed', $data['attributes']['title']);
        $this->assertSame($discussion->id, $data['attributes']['settings']['test']['discussion']);

        $feed = Feed::query()->findOrFail($data['id']);
        $this->assertSame('https://example.com/rss', $feed->url);
        $this->assertSame($discussion->id, $feed->setting('test.discussion'));
    }
}
