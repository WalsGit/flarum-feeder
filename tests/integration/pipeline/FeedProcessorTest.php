<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration\pipeline;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Started;
use Flarum\Extend;
use Flarum\Foundation\Paths;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Saving as PostSaving;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Events\Dispatcher;
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Event\BeforePublish;
use Walsgit\Feeder\Event\FeedItemChanged;
use Walsgit\Feeder\Event\FeedItemFetched;
use Walsgit\Feeder\Event\FeedItemFiltering;
use Walsgit\Feeder\Event\FeedItemScheduling;
use Walsgit\Feeder\Event\ItemPublished;
use Walsgit\Feeder\Extend\Feeder;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Http\FeedFetcher;
use Walsgit\Feeder\Log\FeedLogger;
use Walsgit\Feeder\Pipeline\FeedProcessor;
use Walsgit\Feeder\Publisher\DiscussionPublisher;
use Walsgit\Feeder\Publisher\PublishingContext;
use Walsgit\Feeder\Tests\integration\CheckedPublisher;
use Walsgit\Feeder\Tests\integration\FeedApprovalPolicy;

class FeedProcessorTest extends TestCase
{
    // A public IP literal: no DNS lookup, and the mock handler never touches the network.
    private const FEED_URL = 'https://93.184.215.14/feed.xml';

    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> requests sent by the fetcher */
    private array $requests = [];

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'walsgit-feeder');

        // A fresh test database has no tags settings: use the usual defaults.
        $this->setting('flarum-tags.min_primary_tags', '1');
        $this->setting('flarum-tags.max_primary_tags', '1');
        $this->setting('flarum-tags.min_secondary_tags', '0');
        $this->setting('flarum-tags.max_secondary_tags', '3');

        $this->prepareDatabase([
            User::class => [
                ['id' => 2, 'username' => 'newsbot', 'email' => 'newsbot@machine.local', 'is_email_confirmed' => 1],
            ],
            'tags' => [
                ['id' => 1, 'name' => 'News', 'slug' => 'news', 'position' => 0, 'is_restricted' => 0],
                ['id' => 2, 'name' => 'Staff', 'slug' => 'staff', 'position' => 1, 'is_restricted' => 1],
            ],
        ]);
    }

    /**
     * @param list<Response> $responses
     */
    private function processor(array $responses): FeedProcessor
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));
        $client = new Client(['handler' => $stack]);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher($client));

        return $this->app()->getContainer()->make(FeedProcessor::class);
    }

    private function rss(): Response
    {
        return new Response(200, ['ETag' => '"v1"'], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml'));
    }

    /**
     * The fixture feed without some of its items.
     */
    private function rssWithout(string ...$guids): Response
    {
        $xml = (string) $this->rss()->getBody();

        foreach ($guids as $guid) {
            $xml = (string) preg_replace('#<item>(?:(?!</item>).)*'.preg_quote($guid, '#').'(?:(?!</item>).)*</item>#s', '', $xml);
        }

        return new Response(200, [], $xml);
    }

    /**
     * @return list<string> guids of the items hidden because they left the feed
     */
    private function goneItems(): array
    {
        return array_values(FeedItem::query()->whereNotNull('gone_at')->orderBy('guid')->pluck('guid')->all());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function feed(array $attributes = []): Feed
    {
        $this->app();

        $feed = new Feed();
        $feed->url = self::FEED_URL;
        $feed->user_id = 2;
        $feed->tag_ids = [1];
        // Publish what the fixture feeds hold (the first-run options have their own tests).
        $feed->future_items_only = false;
        $feed->initial_items = 100;
        $feed->forceFill($attributes)->save();

        return $feed;
    }

    public function test_new_items_become_discussions_by_the_feed_author(): void
    {
        $processor = $this->processor([$this->rss()]);
        $feed = $this->feed();

        $result = $processor->process($feed);

        $this->assertNull($result->error);
        $this->assertSame(3, $result->published, (string) FeedItem::query()->value('error'));

        $discussions = Discussion::query()->where('user_id', 2)->orderBy('id')->get();
        $this->assertCount(3, $discussions);

        /** @var Discussion $first */
        $first = $discussions->firstWhere('title', 'First & bold post');
        $this->assertNotNull($first);
        $this->assertSame([1], $first->tags()->pluck('id')->map(fn ($id) => (int) $id)->all());

        $content = (string) $first->firstPost?->content;
        $this->assertStringContainsString('Short summary', $content, 'The excerpt comes from the summary.');
        // No language pack in the test environment: only the link itself is checked.
        $this->assertStringContainsString('[First & bold post](https://example.com/posts/first#comments)', $content);
        $this->assertStringNotContainsString('<script', $content);

        $item = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_PUBLISHED, $item->status);
        $this->assertSame($first->id, $item->discussion_id);
        $this->assertSame($first->first_post_id, $item->post_id);

        $feed->refresh();
        $this->assertSame('"v1"', $feed->etag);
        $this->assertNotNull($feed->last_fetched_at);
        $this->assertNull($feed->last_error);
    }

    public function test_a_second_run_imports_nothing_twice(): void
    {
        $processor = $this->processor([$this->rss(), $this->rss()]);
        $feed = $this->feed();

        $processor->process($feed);
        $second = $processor->process($feed, true);

        $this->assertSame(0, $second->published);
        $this->assertSame(3, FeedItem::query()->count());
        $this->assertSame(3, Discussion::query()->count());
    }

    public function test_the_first_run_publishes_only_future_items_by_default(): void
    {
        $later = str_replace('urn:example:1', 'urn:example:9', (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml'));
        $processor = $this->processor([$this->rss(), new Response(200, [], $later)]);
        $feed = $this->feed(['future_items_only' => true]);

        $first = $processor->process($feed);

        $this->assertSame(0, $first->published);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_SKIPPED)->count());
        $this->assertSame(0, Discussion::query()->count());

        // Later runs publish what is new.
        $second = $processor->process($feed, true);

        $this->assertSame(1, $second->published);
        $this->assertSame('urn:example:9', FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->value('guid'));
    }

    public function test_the_first_run_can_publish_the_newest_current_items(): void
    {
        $processor = $this->processor([$this->rss()]);
        $feed = $this->feed(['future_items_only' => false, 'initial_items' => 1]);

        $result = $processor->process($feed);

        $this->assertSame(1, $result->published);
        // The only dated item is the newest.
        $this->assertSame('urn:example:1', FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->value('guid'));
        $this->assertSame(2, FeedItem::query()->where('status', FeedItem::STATUS_SKIPPED)->count());
    }

    public function test_full_content_is_converted_and_sanitized(): void
    {
        $processor = $this->processor([$this->rss()]);
        $processor->process($this->feed(['full_content' => true]));

        $item = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $content = (string) $item->discussion?->firstPost?->content;

        $this->assertStringContainsString('Full content', $content);
        $this->assertStringNotContainsString('alert(1)', $content);
    }

    public function test_cancelled_items_are_stored_as_filtered(): void
    {
        $this->extend((new Extend\Event())->listen(FeedItemFiltering::class, function (FeedItemFiltering $event) {
            if ($event->item->guid === 'urn:example:2') {
                $event->cancel('Not interesting');
            }
        }));

        $result = $this->processor([$this->rss()])->process($this->feed());

        $this->assertSame(2, $result->published);
        $this->assertSame(1, $result->filtered);

        $item = FeedItem::query()->where('guid', 'urn:example:2')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_FILTERED, $item->status);
        $this->assertSame('Not interesting', $item->error);
        $this->assertNull($item->discussion_id);
    }

    public function test_listeners_can_change_the_payload(): void
    {
        $this->extend((new Extend\Event())->listen(BeforePublish::class, function (BeforePublish $event) {
            $event->payload->title = '[Feed] '.$event->payload->title;
        }));

        $this->processor([$this->rss()])->process($this->feed());

        $this->assertTrue(Discussion::query()->where('title', '[Feed] Relative link')->exists());
    }

    public function test_an_item_with_only_a_title_is_published_with_its_title_escaped(): void
    {
        $seen = null;
        $this->extend((new Extend\Event())->listen(BeforePublish::class, function (BeforePublish $event) use (&$seen) {
            $seen = $event->payload->content;
        }));

        $xml = '<rss version="2.0"><channel><title>T</title><link>https://example.com</link><description>D</description>'
            .'<item><guid isPermaLink="false">title-only</guid><title>@newsbot says *hello*</title></item></channel></rss>';
        $result = $this->processor([new Response(200, [], $xml)])->process($this->feed());

        $this->assertSame(1, $result->published, (string) FeedItem::query()->value('error'));
        $this->assertSame('@newsbot says *hello*', $seen, 'Publishers get the title as it is.');

        $discussion = Discussion::query()->firstOrFail();
        $this->assertSame('@newsbot says *hello*', $discussion->title);
        $this->assertSame('\\@newsbot says \\*hello\\*', $discussion->firstPost?->content, 'No mention, no formatting.');
    }

    public function test_the_discussion_publisher_only_needs_the_payload(): void
    {
        $this->app();

        $result = $this->app()->getContainer()->make(DiscussionPublisher::class)->publish(new Feed(), new FeedItem(), new PublishPayload(
            title: 'From another extension',
            content: 'An **introduction**.',
            tagIds: [1],
            actor: User::query()->findOrFail(2),
        ));

        $discussion = Discussion::query()->findOrFail($result->discussionId);
        $this->assertSame('From another extension', $discussion->title);
        $this->assertSame($discussion->first_post_id, $result->postId);
        $this->assertSame(0, Feed::query()->count() + FeedItem::query()->count(), 'Neither the feed nor the item is saved.');
    }

    public function test_the_feed_can_be_saved_while_its_items_are_published(): void
    {
        // Publishers receive the same feed object as these listeners.
        $this->extend((new Extend\Event())->listen(BeforePublish::class, function (BeforePublish $event) {
            $event->feed->refresh();
            $event->feed->setSetting('test.count', $event->feed->setting('test.count', 0) + 1);
            $event->feed->save();
        }));

        $feed = $this->feed();
        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertSame(3, $result->published);
        $feed->refresh();
        $this->assertSame(3, $feed->setting('test.count'));
        $this->assertSame('"v1"', $feed->etag, 'The run is still recorded.');
    }

    public function test_items_fail_when_the_author_may_not_post_in_the_tag(): void
    {
        $result = $this->processor([$this->rss()])->process($this->feed(['tag_ids' => [2]]));

        $this->assertNull($result->error, 'An item failing does not fail the run.');
        $this->assertSame(3, $result->failed);
        $this->assertSame(0, Discussion::query()->count());

        $item = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_FAILED, $item->status);
        $this->assertNotEmpty($item->error);
    }

    public function test_flarum_listeners_know_which_item_is_being_published(): void
    {
        $seen = [];
        $this->extend(
            (new Extend\Event())
                ->listen(BeforePublish::class, function () use (&$seen) {
                    $seen[] = ['before', $this->publishing()->feed()];
                })
                ->listen(PostSaving::class, function () use (&$seen) {
                    $seen[] = ['saving', $this->publishing()->feed()?->id, $this->publishing()->feedItem()?->guid];
                })
        );

        $feed = $this->feed();
        $this->processor([$this->rss()])->process($feed);

        $this->assertContains(['saving', $feed->id, 'urn:example:1'], $seen);
        $this->assertCount(3, array_filter($seen, fn ($entry) => $entry[0] === 'saving' && $entry[1] === $feed->id));
        $this->assertContains(['before', null], $seen, 'BeforePublish comes before the publication.');
        $this->assertNull($this->publishing()->feed(), 'Nothing is left after the run.');
    }

    public function test_nothing_is_left_when_a_publication_fails(): void
    {
        $result = $this->processor([$this->rss()])->process($this->feed(['tag_ids' => [2]]));

        $this->assertSame(3, $result->failed);
        $this->assertNull($this->publishing()->feed());
        $this->assertNull($this->publishing()->feedItem());
    }

    public function test_an_error_after_the_discussion_is_created_leaves_the_item_published(): void
    {
        // As when a notification email cannot be sent: Flarum has already saved the discussion.
        $announced = [];
        $this->extend(
            (new Extend\Event())
                ->listen(Started::class, function () {
                    throw new \RuntimeException('mail down');
                })
                ->listen(ItemPublished::class, function (ItemPublished $event) use (&$announced) {
                    $announced[] = [$event->result->discussionId, $event->result->error?->getMessage()];
                })
        );
        $feed = $this->feed(['use_item_date' => true]);
        $processor = $this->processor([$this->rss(), $this->rss()]);

        $result = $processor->process($feed);

        $this->assertNull($result->error);
        $this->assertSame(3, $result->published);
        $this->assertSame(3, $result->failed, 'The errors are still counted.');
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->count());

        $item = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $discussion = $item->discussion;
        $this->assertInstanceOf(Discussion::class, $discussion);
        $this->assertSame('First & bold post', $discussion->title);
        $this->assertSame($discussion->first_post_id, $item->post_id);
        $this->assertSame(1, $discussion->tags()->count());
        $this->assertEquals($item->source_published_at, $discussion->created_at, 'The item date is applied.');
        $this->assertCount(3, $announced);
        $this->assertContains([$discussion->id, 'mail down'], $announced);

        $processor->process($feed, true, $feed->items()->where('status', FeedItem::STATUS_FAILED));
        $this->assertSame(3, Discussion::query()->count(), 'Retrying creates no duplicate.');
    }

    public function test_an_error_while_the_discussion_is_saved_fails_the_item_and_leaves_nothing(): void
    {
        // The first post's events are fired inside the transaction that saves the discussion.
        $fail = true;
        $this->extend((new Extend\Event())->listen(Posted::class, function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('refused');
            }
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rss()]);

        $result = $processor->process($feed);

        $this->assertSame(0, $result->published);
        $this->assertSame(3, $result->failed);
        $this->assertSame(0, Discussion::query()->count());
        $this->assertSame(['refused'], FeedItem::query()->where('status', FeedItem::STATUS_FAILED)->distinct()->pluck('error')->all());

        $fail = false;
        $processor->process($feed, true, $feed->items()->where('status', FeedItem::STATUS_FAILED));
        $this->assertSame(3, Discussion::query()->count());
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->count());
    }

    public function test_a_policy_can_require_approval_for_one_feed(): void
    {
        // What flarum/approval checks when a post is saved, granted to members as it does by default.
        $this->prepareDatabase(['group_permission' => [['permission' => 'discussion.startWithoutApproval', 'group_id' => 3]]]);
        $this->extend((new Extend\Policy())->modelPolicy(Discussion::class, FeedApprovalPolicy::class));

        $withoutApproval = [];
        $this->extend((new Extend\Event())->listen(PostSaving::class, function (PostSaving $event) use (&$withoutApproval) {
            $withoutApproval[$this->publishing()->feed()?->title][] = $event->actor->can('startWithoutApproval', $event->post->discussion);
        }));

        $processor = $this->processor([$this->rss(), $this->rss()]);
        $processor->process($this->feed(['title' => 'moderated', 'settings' => ['test' => ['require_approval' => true]]]));
        $processor->process($this->feed(['title' => 'trusted']));

        $this->assertSame([false, false, false], $withoutApproval['moderated']);
        $this->assertSame([true, true, true], $withoutApproval['trusted']);

        $discussion = Discussion::query()->firstOrFail();
        $this->assertTrue(User::query()->findOrFail(2)->can('startWithoutApproval', $discussion), 'The author keeps the right outside a publication.');
    }

    private function publishing(): PublishingContext
    {
        return $this->app()->getContainer()->make(PublishingContext::class);
    }

    public function test_unknown_publisher_fails_the_run_without_reading_items(): void
    {
        $feed = $this->feed(['publisher' => 'missing']);
        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertNotNull($result->error);
        $this->assertSame(0, FeedItem::query()->count());

        $feed->refresh();
        $this->assertStringContainsString('Unknown publisher', (string) $feed->last_error);
        $this->assertSame(1, $feed->error_count);
    }

    public function test_a_publisher_can_refuse_the_run_before_the_feed_is_read(): void
    {
        $this->extend((new Feeder())->publisher(CheckedPublisher::class));
        CheckedPublisher::reset('The target is locked.');

        // No response to give: reading the feed would end in another error.
        $feed = $this->feed(['publisher' => 'checked', 'etag' => '"v0"', 'last_modified' => 'Mon, 01 Dec 2025 00:00:00 GMT']);
        $result = $this->processor([])->process($feed);

        $this->assertSame('The target is locked.', $result->error);
        $this->assertSame([2], CheckedPublisher::$checkedAs, 'Checked once, as the feed author.');
        $this->assertSame(0, FeedItem::query()->count());

        $feed->refresh();
        $this->assertSame('The target is locked.', $feed->last_error);
        $this->assertSame(1, $feed->error_count);
        $this->assertSame('"v0"', $feed->etag);
        $this->assertSame('Mon, 01 Dec 2025 00:00:00 GMT', $feed->last_modified);

        CheckedPublisher::reset();
        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertNull($result->error);
        $this->assertSame(3, $result->published);
        $this->assertNull($feed->refresh()->last_error);
        $this->assertSame(0, $feed->error_count);
    }

    public function test_a_refusing_publisher_does_not_stop_a_manual_feed_from_collecting(): void
    {
        $this->extend((new Feeder())->publisher(CheckedPublisher::class));
        CheckedPublisher::reset('The target is locked.');

        $feed = $this->feed(['publisher' => 'checked', 'auto_publish' => false]);
        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertNull($result->error);
        $this->assertSame(3, $result->pending);
        $this->assertSame([], CheckedPublisher::$checkedAs);

        // Publishing them needs the target.
        $result = $this->processor([])->publishPending($feed);

        $this->assertSame('The target is locked.', $result->error);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PENDING)->count());
        $this->assertNull($feed->refresh()->last_error);

        CheckedPublisher::reset();
        $this->assertSame(3, $this->processor([$this->rss()])->publishPending($feed)->published);
        $this->assertSame([2], CheckedPublisher::$checkedAs);
    }

    public function test_fetch_errors_are_recorded_on_the_feed(): void
    {
        $feed = $this->feed();
        $result = $this->processor([new Response(404)])->process($feed);

        $this->assertSame('HTTP error 404', $result->error);
        $this->assertSame('HTTP error 404', $feed->refresh()->last_error);
    }

    public function test_repeated_errors_slow_the_feed_down_up_to_the_cap(): void
    {
        $this->setting('walsgit-feeder.backoff_max_hours', '3');
        $feed = $this->feed(['interval_minutes' => 60, 'error_count' => 2]);

        $this->processor([new Response(500)])->process($feed);
        $feed->refresh();

        // Third error in a row: 60 × 2² = 240 minutes, capped at 3 hours.
        $this->assertSame(3, $feed->error_count);
        $this->assertEqualsWithDelta(180, Carbon::now()->diffInMinutes($feed->next_fetch_at), 1);
        $this->assertTrue($feed->is_enabled);
    }

    public function test_a_first_error_keeps_the_normal_interval(): void
    {
        $feed = $this->feed(['interval_minutes' => 60]);

        $this->processor([new Response(500)])->process($feed);

        $this->assertEqualsWithDelta(60, Carbon::now()->diffInMinutes($feed->refresh()->next_fetch_at), 1);
    }

    public function test_feeds_are_disabled_after_the_configured_number_of_errors(): void
    {
        $this->setting('walsgit-feeder.disable_after_errors', '3');
        $feed = $this->feed(['error_count' => 2]);

        $this->processor([new Response(500)])->process($feed);

        $this->assertFalse($feed->refresh()->is_enabled);
    }

    public function test_errors_go_to_the_log_file_only_when_enabled(): void
    {
        $this->app();
        $dir = $this->app()->getContainer()->make(Paths::class)->storage.'/logs/walsgit-feeder';
        array_map('unlink', glob("$dir/*.log") ?: []);

        $this->processor([new Response(500)])->process($this->feed());
        $this->assertSame([], glob("$dir/*.log") ?: []);

        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set(FeedLogger::SETTING, '1');
        $this->processor([new Response(404)])->process($this->feed());

        $files = glob("$dir/*.log") ?: [];
        $this->assertCount(1, $files);
        $log = (string) file_get_contents($files[0]);
        $this->assertStringContainsString('run failed', $log);
        $this->assertStringContainsString('HTTP error 404', $log);
        $this->assertStringNotContainsString('HTTP error 500', $log);

        array_map('unlink', $files);
    }

    public function test_discussions_take_the_item_date_when_the_feed_asks_for_it(): void
    {
        $feed = $this->feed(['use_item_date' => true]);
        $this->processor([$this->rss()])->process($feed);

        $first = Discussion::query()->where('title', 'First & bold post')->firstOrFail();
        $this->assertSame('2026-11-30 10:00:00', $first->created_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 10:00:00', $first->last_posted_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-30 10:00:00', $first->firstPost?->created_at?->utc()->format('Y-m-d H:i:s'));

        // An item without a valid date keeps the time it was published.
        $undated = FeedItem::query()->where('guid', 'urn:example:2')->firstOrFail();
        $discussion = Discussion::query()->findOrFail($undated->discussion_id);
        $this->assertEqualsWithDelta(time(), $discussion->created_at?->getTimestamp(), 60);
    }

    public function test_discussions_keep_their_real_date_by_default(): void
    {
        $this->processor([$this->rss()])->process($this->feed());

        $first = Discussion::query()->where('title', 'First & bold post')->firstOrFail();
        $this->assertEqualsWithDelta(time(), $first->created_at?->getTimestamp(), 60);
    }

    public function test_the_item_image_is_shown_on_top_of_the_discussion(): void
    {
        $images = new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/images.xml'));
        $this->processor([$images])->process($this->feed());

        $inline = Discussion::query()->where('title', 'Image in the description')->firstOrFail();
        $this->assertStringStartsWith('![Image in the description](https://example.com/uploads/a.webp?w=1&h=2)', (string) $inline->firstPost?->content);

        $none = Discussion::query()->where('title', 'No image')->firstOrFail();
        $this->assertStringNotContainsString('![', (string) $none->firstPost?->content);
    }

    public function test_full_content_does_not_repeat_the_image(): void
    {
        $images = new Response(200, [], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/images.xml'));
        $this->processor([$images])->process($this->feed(['full_content' => true]));

        $inline = Discussion::query()->where('title', 'Image in the description')->firstOrFail();
        $this->assertSame(1, substr_count((string) $inline->firstPost?->content, 'https://example.com/uploads/a.webp'));
    }

    public function test_a_feed_without_author_publishes_as_the_main_admin(): void
    {
        $this->processor([$this->rss()])->process($this->feed(['user_id' => null, 'tag_ids' => [1]]));

        $this->assertSame([1], Discussion::query()->pluck('user_id')->unique()->values()->all());
    }

    public function test_a_feed_without_author_publishes_as_the_default_author(): void
    {
        $this->setting('walsgit-feeder.default_user_id', '2');

        $this->processor([$this->rss()])->process($this->feed(['user_id' => null]));

        $this->assertSame([2], Discussion::query()->pluck('user_id')->unique()->values()->all());
    }

    public function test_manual_feeds_keep_new_items_pending(): void
    {
        $result = $this->processor([$this->rss()])->process($this->feed(['auto_publish' => false]));

        $this->assertSame(3, $result->pending);
        $this->assertSame(0, $result->published);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PENDING)->count());
        $this->assertSame(0, Discussion::query()->count());
    }

    public function test_pending_items_are_published_from_the_feed_read_again(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);
        $first = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();

        // One item first, then the rest; the feed is read again each time.
        $result = $this->processor([$this->rss(), $this->rss()])->publishPending($feed, $first->id);
        $this->assertSame(1, $result->published);
        $this->assertSame(FeedItem::STATUS_PUBLISHED, $first->refresh()->status);
        $this->assertNotNull($first->discussion_id);

        $result = $this->processor([$this->rss()])->publishPending($feed);
        $this->assertSame(2, $result->published);
        $this->assertSame(0, $result->gone);
        $this->assertSame(3, Discussion::query()->count());
    }

    public function test_pending_items_gone_from_the_feed_stay_pending(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);

        $empty = new Response(200, [], '<?xml version="1.0"?><rss version="2.0"><channel><title>Empty</title><link>https://example.com</link><description>-</description></channel></rss>');
        $result = $this->processor([$empty])->publishPending($feed);

        $this->assertSame(0, $result->published);
        $this->assertSame(3, $result->gone);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PENDING)->count());
    }

    public function test_unpublished_items_gone_from_the_feed_are_hidden_until_they_come_back(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);
        FeedItem::query()->where('guid', 'urn:example:2')->update(['status' => FeedItem::STATUS_SKIPPED]);

        $this->processor([$this->rssWithout('urn:example:1', 'urn:example:2')])->process($feed, true);
        $this->assertSame(['urn:example:1', 'urn:example:2'], $this->goneItems());
        $this->assertSame(1, $feed->currentItems()->count());

        // Back in the feed: shown again as they were, not imported as new items.
        $result = $this->processor([$this->rss()])->process($feed, true);
        $this->assertSame(0, $result->pending);
        $this->assertSame([], $this->goneItems());
        $this->assertSame(FeedItem::STATUS_SKIPPED, FeedItem::query()->where('guid', 'urn:example:2')->value('status'));
    }

    public function test_published_and_filtered_items_gone_from_the_feed_stay_visible(): void
    {
        $feed = $this->feed();
        $this->processor([$this->rss()])->process($feed);
        FeedItem::query()->where('guid', 'urn:example:2')->update(['status' => FeedItem::STATUS_FILTERED]);

        $this->processor([$this->rssWithout('urn:example:1', 'urn:example:2')])->process($feed, true);

        $this->assertSame([], $this->goneItems());
    }

    public function test_an_unread_or_empty_feed_hides_nothing(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);

        $empty = $this->rssWithout('urn:example:1', 'urn:example:2', 'urn:example:3');
        $this->processor([$empty])->process($feed, true);
        $this->processor([new Response(304)])->process($feed);
        $this->processor([new Response(500)])->process($feed);

        $this->assertSame([], $this->goneItems());
    }

    public function test_an_item_found_gone_when_publishing_is_hidden(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);

        $result = $this->processor([$this->rssWithout('urn:example:1')])->publishPending($feed);

        $this->assertSame(2, $result->published);
        $this->assertSame(1, $result->gone);
        $this->assertSame(['urn:example:1'], $this->goneItems());
    }

    public function test_a_manual_feed_keeps_all_items_of_its_first_run_pending(): void
    {
        // The first-run options only apply to automatic publishing.
        $result = $this->processor([$this->rss()])->process($this->feed(['auto_publish' => false, 'future_items_only' => true]));

        $this->assertSame(3, $result->pending);
        $this->assertSame(0, FeedItem::query()->where('status', FeedItem::STATUS_SKIPPED)->count());
    }

    public function test_the_first_run_keeps_only_the_newest_items(): void
    {
        $this->setting('walsgit-feeder.first_run_max_items', '2');

        $this->processor([$this->rss()])->process($this->feed(['auto_publish' => false]));

        $this->assertSame(2, FeedItem::query()->where('status', FeedItem::STATUS_PENDING)->count());
        $this->assertSame(1, FeedItem::query()->where('status', FeedItem::STATUS_SKIPPED)->count());
        $this->assertSame(FeedItem::STATUS_PENDING, FeedItem::query()->where('guid', 'urn:example:1')->value('status'), 'The dated item is the newest.');
    }

    public function test_items_left_out_of_the_first_run_are_not_imported_later(): void
    {
        $this->setting('walsgit-feeder.first_run_max_items', '2');
        $feed = $this->feed();

        $this->assertSame(2, $this->processor([$this->rss()])->process($feed)->published);

        $again = $this->processor([$this->rss()])->process($feed, true);

        $this->assertSame(0, $again->published);
        $this->assertSame(2, Discussion::query()->count());
    }

    public function test_a_skipped_item_can_be_published_with_its_own_date(): void
    {
        $feed = $this->feed(['auto_publish' => false]);
        $this->processor([$this->rss()])->process($feed);
        $first = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $first->status = FeedItem::STATUS_SKIPPED;
        $first->save();

        $this->assertSame(2, $this->processor([$this->rss()])->publishPending($feed)->published, 'Publish all leaves skipped items out.');
        $this->assertSame(FeedItem::STATUS_SKIPPED, $first->refresh()->status);

        $result = $this->processor([$this->rss()])->publishPending($feed, $first->id, true);

        $this->assertSame(1, $result->published);
        $discussion = Discussion::query()->findOrFail($first->refresh()->discussion_id);
        $this->assertSame('2026-11-30 10:00:00', $discussion->created_at?->utc()->format('Y-m-d H:i:s'));
    }

    public function test_pending_items_are_filtered_again_when_published(): void
    {
        // The filter only refuses the item at publication time, as if its content had changed meanwhile.
        $refuse = false;
        $this->extend((new Extend\Event())->listen(FeedItemFiltering::class, function (FeedItemFiltering $event) use (&$refuse) {
            if ($refuse && $event->item->guid === 'urn:example:2') {
                $event->cancel('Changed meanwhile');
            }
        }));

        $feed = $this->feed(['auto_publish' => false]);
        $this->assertSame(3, $this->processor([$this->rss()])->process($feed)->pending);

        $refuse = true;
        $result = $this->processor([$this->rss()])->publishPending($feed);

        $this->assertSame(2, $result->published);
        $this->assertSame(1, $result->filtered);
        $item = FeedItem::query()->where('guid', 'urn:example:2')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_FILTERED, $item->status);
        $this->assertSame('Changed meanwhile', $item->error);
        $this->assertNull($item->discussion_id);
    }

    public function test_an_unexpected_error_while_storing_items_is_recorded_on_the_feed(): void
    {
        $processor = $this->processor([$this->rss()]);
        $feed = $this->feed(['future_items_only' => true]);
        FeedItem::creating(fn () => throw new \RuntimeException('database refused the row'));

        $result = $processor->process($feed);

        $this->assertSame('database refused the row', $result->error);
        $feed->refresh();
        $this->assertSame('database refused the row', $feed->last_error);
        $this->assertSame(1, $feed->error_count);
        $this->assertNotNull($feed->next_fetch_at, 'The next run is planned: the feed is not retried at every run.');
    }

    /**
     * Defers the items not deferred yet by $minutes, and records the events seen.
     *
     * @param list<array{guid: string, deferredBefore: bool, runCount: int}> $seen
     */
    private function deferNewItems(int $minutes, array &$seen = [], ?string $guid = null): void
    {
        $this->extend((new Extend\Event())->listen(FeedItemScheduling::class, function (FeedItemScheduling $event) use ($minutes, &$seen, $guid) {
            $seen[] = ['guid' => $event->item->guid, 'deferredBefore' => $event->feedItem->publish_after !== null, 'runCount' => $event->runCount];

            if ($event->feedItem->publish_after === null && ($guid === null || $event->item->guid === $guid)) {
                $event->defer(Carbon::now()->addMinutes($minutes));
            }
        }));
    }

    public function test_a_deferred_item_is_published_by_the_first_run_after_its_date(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $seen = [];
        $this->deferNewItems(30, $seen, 'urn:example:2');
        $feed = $this->feed();

        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertSame(2, $result->published);
        $this->assertSame(1, $result->deferred);
        $item = FeedItem::query()->where('guid', 'urn:example:2')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_PENDING, $item->status);
        $this->assertSame('2026-12-18 12:30:00', $item->publish_after?->toDateTimeString());
        // Run again at the item's date, not after the feed's 60-minute interval.
        $this->assertSame('2026-12-18 12:30:00', $feed->refresh()->next_fetch_at?->toDateTimeString());

        // Not due yet: nothing to publish, and the HTTP cache is still used.
        Carbon::setTestNow('2026-12-18 12:10:00');
        $this->processor([new Response(304)])->process($feed);
        $this->assertTrue($this->requests[1]['request']->hasHeader('If-None-Match'));
        $this->assertSame(FeedItem::STATUS_PENDING, $item->refresh()->status);

        // Due: the feed is read in full again (a 304 would leave nothing to publish).
        Carbon::setTestNow('2026-12-18 12:31:00');
        $result = $this->processor([$this->rss()])->process($feed);

        $this->assertFalse($this->requests[2]['request']->hasHeader('If-None-Match'));
        $this->assertSame(1, $result->published);
        $this->assertSame(0, $result->deferred);
        $this->assertSame(FeedItem::STATUS_PUBLISHED, $item->refresh()->status);
        $this->assertSame('2026-12-18 12:30:00', $item->publish_after?->toDateTimeString()); // kept
        $this->assertSame(3, Discussion::query()->count());
        $this->assertSame('2026-12-18 13:31:00', $feed->refresh()->next_fetch_at?->toDateTimeString());

        // Fired again for the due item, which listeners recognize.
        $this->assertSame(['guid' => 'urn:example:2', 'deferredBefore' => true, 'runCount' => 0], end($seen));
    }

    public function test_the_latest_date_wins_and_past_dates_are_ignored(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');

        foreach ([120, -10, 60, 0] as $minutes) {
            $this->extend((new Extend\Event())->listen(FeedItemScheduling::class, fn (FeedItemScheduling $event) => $event->defer(Carbon::now()->addMinutes($minutes))));
        }

        $result = $this->processor([$this->rss()])->process($this->feed());

        $this->assertSame(3, $result->deferred);
        $this->assertSame(['2026-12-18 14:00:00'], FeedItem::query()->get()->map(fn (FeedItem $item) => $item->publish_after?->toDateTimeString())->unique()->values()->all());

        $event = new FeedItemScheduling(new Feed(), new FeedItem(), $this->anyItem(), 0);
        $event->defer(Carbon::now());
        $this->assertNull($event->deferredUntil());
    }

    private function anyItem(): \Walsgit\Feeder\Data\FeedItemData
    {
        return $this->app()->getContainer()->make(\Walsgit\Feeder\Parser\FeedParser::class)->parse((string) $this->rss()->getBody(), self::FEED_URL)[0];
    }

    public function test_due_items_go_first_and_count_in_the_run_limit(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $seen = [];
        $this->deferNewItems(10, $seen);
        $this->setting('walsgit-feeder.max_items_per_run', '2');
        $feed = $this->feed();

        $result = $this->processor([$this->rss()])->process($feed);
        $this->assertSame(2, $result->deferred);
        $this->assertSame(1, $result->remaining);

        Carbon::setTestNow('2026-12-18 12:11:00');
        $seen = [];
        $result = $this->processor([$this->rss()])->process($feed);

        // The 2 due items take the 2 places: the third item is still not read.
        $this->assertSame(2, $result->published);
        $this->assertSame(1, $result->remaining);
        $this->assertSame([0, 1], array_column($seen, 'runCount'));
        $this->assertSame([true, true], array_column($seen, 'deferredBefore'));

        // The new item is deferred in its turn.
        Carbon::setTestNow('2026-12-18 12:16:00');
        $result = $this->processor([$this->rss()])->process($feed);
        $this->assertSame(1, $result->deferred);
        $this->assertSame(0, $result->remaining);
    }

    public function test_a_deferred_item_gone_from_the_feed_is_hidden_not_published(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $this->deferNewItems(30, guid: 'urn:example:2');
        $feed = $this->feed();
        $this->processor([$this->rss()])->process($feed);

        Carbon::setTestNow('2026-12-18 12:31:00');
        $result = $this->processor([$this->rssWithout('urn:example:2')])->process($feed);

        $this->assertSame(0, $result->published);
        $this->assertSame(['urn:example:2'], $this->goneItems());
        // Hidden: it does not bring the next run forward.
        $this->assertSame('2026-12-18 13:31:00', $feed->refresh()->next_fetch_at?->toDateTimeString());

        // Back in the feed: shown again, and published by the following run (it is due).
        Carbon::setTestNow('2026-12-18 13:32:00');
        $result = $this->processor([$this->rss()])->process($feed);
        $this->assertSame(0, $result->published);
        $this->assertSame([], $this->goneItems());
        $this->assertSame('2026-12-18 12:30:00', $feed->refresh()->next_fetch_at?->toDateTimeString());

        $result = $this->processor([$this->rss()])->process($feed);
        $this->assertSame(1, $result->published);
    }

    public function test_manual_publishing_never_defers(): void
    {
        Carbon::setTestNow('2026-12-18 12:00:00');
        $seen = [];
        $this->deferNewItems(30, $seen);
        $feed = $this->feed();
        $this->processor([$this->rss()])->process($feed);
        $this->assertSame(3, FeedItem::query()->whereNotNull('publish_after')->count());

        // The admin publishes a deferred item now.
        $seen = [];
        $result = $this->processor([$this->rss()])->publishPending($feed, (int) FeedItem::query()->value('id'));
        $this->assertSame(1, $result->published);

        // A manual feed only stores its items.
        $feed->auto_publish = false;
        $feed->save();
        $this->processor([$this->rss()])->publishPending($feed);
        $this->assertSame([], $seen);
        $this->assertSame(3, Discussion::query()->count());
    }

    /**
     * The fixture feed with another summary for its first item (what the excerpt is made from).
     */
    private function rssChanged(string $summary = 'Corrected summary'): Response
    {
        return new Response(200, [], str_replace('Short &lt;em&gt;summary&lt;/em&gt;', $summary, (string) $this->rss()->getBody()));
    }

    /**
     * @param list<FeedItemChanged> $seen
     */
    private function recordChanges(array &$seen): void
    {
        $this->extend((new Extend\Event())->listen(FeedItemChanged::class, function (FeedItemChanged $event) use (&$seen) {
            $seen[] = $event;
        }));
    }

    public function test_a_changed_item_is_reported_once_and_nothing_is_changed_on_the_forum(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $feed = $this->feed();
        $this->processor([$this->rss()])->process($feed);
        $posts = CommentPost::query()->orderBy('id')->get()->pluck('content', 'id')->all();

        $processor = $this->processor([$this->rss(), $this->rssChanged(), $this->rssChanged()]);
        $processor->process($feed, true);
        $this->assertSame([], $seen, 'Nothing changed yet.');

        $result = $processor->process($feed, true);
        $processor->process($feed, true);

        $this->assertCount(1, $seen);
        $this->assertSame('urn:example:1', $seen[0]->item->guid);
        $this->assertSame('Corrected summary', $seen[0]->item->summaryHtml, 'The current content.');
        $this->assertSame($seen[0]->item->contentHash, $seen[0]->feedItem->refresh()->content_hash);
        $this->assertNotNull($seen[0]->feedItem->discussion_id);
        $this->assertNotNull($seen[0]->feedItem->post_id);
        $this->assertSame(0, $result->published + $result->failed);
        $this->assertSame($posts, CommentPost::query()->orderBy('id')->get()->pluck('content', 'id')->all());
    }

    public function test_the_payload_of_a_changed_item_goes_through_before_publish_on_demand(): void
    {
        $seen = [];
        $updates = [];
        $this->recordChanges($seen);
        $this->extend((new Extend\Event())->listen(BeforePublish::class, function (BeforePublish $event) use (&$updates) {
            $event->payload->title = '[News] '.$event->payload->title;
            $updates[] = $event->isUpdate;
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged()]);
        $processor->process($feed);
        $this->assertSame([false, false, false], $updates);

        $processor->process($feed, true);
        $this->assertCount(3, $updates, 'Not built until a listener asks for it.');

        $payload = $seen[0]->payload();
        $this->assertSame([false, false, false, true], $updates);
        $this->assertStringStartsWith('[News] First', $payload->title);
        $this->assertStringContainsString('Corrected summary', $payload->content);
        $this->assertSame([1], $payload->tagIds);
        $this->assertSame(2, $payload->actor->id);
        $this->assertSame($payload, $seen[0]->payload());
        $this->assertCount(4, $updates);
        $this->assertSame(3, Discussion::query()->count());
    }

    public function test_a_listener_can_update_the_published_post(): void
    {
        $this->setting('allow_post_editing', '-1');
        // The example of docs/EXTENSION-API.md.
        $this->extend((new Extend\Event())->listen(FeedItemChanged::class, function (FeedItemChanged $event) {
            $post = $event->feedItem->post;
            $payload = $event->payload();

            if (! $post instanceof CommentPost || $post->content === $payload->content || ! $payload->actor->can('edit', $post)) {
                return;
            }

            $post->revise($payload->content, $payload->actor)->save();

            foreach ($post->releaseEvents() as $revised) {
                $this->app()->getContainer()->make(Dispatcher::class)->dispatch($revised);
            }
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged()]);
        $processor->process($feed);

        $result = $processor->process($feed, true);

        $this->assertSame(0, $result->failed);
        $post = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail()->post;
        $this->assertInstanceOf(CommentPost::class, $post);
        $this->assertStringContainsString('Corrected summary', $post->content);
        $this->assertSame(2, $post->edited_user_id);
    }

    public function test_a_failing_listener_leaves_the_item_published_and_is_not_called_again(): void
    {
        $calls = 0;
        $this->extend((new Extend\Event())->listen(FeedItemChanged::class, function () use (&$calls) {
            $calls++;

            throw new \RuntimeException('cannot update');
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged(), $this->rssChanged()]);
        $processor->process($feed);

        $result = $processor->process($feed, true);
        $this->assertSame(1, $result->failed);
        $this->assertNull($result->error);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->count());

        $this->assertSame(0, $processor->process($feed, true)->failed);
        $this->assertSame(1, $calls);
    }

    public function test_a_failing_listener_stops_neither_the_other_items_nor_the_run(): void
    {
        $seen = [];
        $this->extend((new Extend\Event())->listen(FeedItemChanged::class, function (FeedItemChanged $event) {
            if ($event->item->guid === 'urn:example:1') {
                throw new \RuntimeException('cannot update');
            }
        }));
        $this->recordChanges($seen);
        $feed = $this->feed();
        $changed = str_replace('Relative link', 'Corrected title', (string) $this->rssChanged()->getBody());
        $processor = $this->processor([$this->rss(), new Response(200, [], $changed)]);
        $processor->process($feed);

        $result = $processor->process($feed, true);

        $this->assertSame(1, $result->failed);
        $this->assertNull($result->error);
        $this->assertSame(['urn:example:2'], array_map(fn (FeedItemChanged $event) => $event->item->guid, $seen));
    }

    public function test_a_failing_filter_leaves_a_changed_item_published_and_unreported(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $this->extend((new Extend\Event())->listen(FeedItemFiltering::class, function (FeedItemFiltering $event) {
            if ($event->item->summaryHtml === 'Corrected summary') {
                throw new \RuntimeException('cannot filter');
            }
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged(), $this->rssChanged()]);
        $processor->process($feed);

        $this->assertSame(1, $processor->process($feed, true)->failed);
        $this->assertSame(0, $processor->process($feed, true)->failed, 'Not offered again.');
        $this->assertSame([], $seen);
        $this->assertSame(3, FeedItem::query()->where('status', FeedItem::STATUS_PUBLISHED)->count());
    }

    public function test_a_change_fires_no_publication_event_even_when_its_payload_is_built(): void
    {
        $events = [];

        foreach ([FeedItemFetched::class, FeedItemScheduling::class, ItemPublished::class] as $class) {
            $this->extend((new Extend\Event())->listen($class, function (object $event) use (&$events) {
                $events[] = $event::class;
            }));
        }

        $this->extend((new Extend\Event())->listen(FeedItemChanged::class, function (FeedItemChanged $event) use (&$events) {
            $event->payload();
            $events[] = $this->publishing()->feedItem();
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged()]);
        $processor->process($feed);
        $this->assertCount(9, $events);
        $events = [];
        $posts = CommentPost::query()->count();

        $processor->process($feed, true);

        $this->assertSame([null], $events, 'Only FeedItemChanged, outside a publication.');
        $this->assertSame($posts, CommentPost::query()->count());
    }

    public function test_an_item_that_comes_back_changed_is_reported_even_if_its_discussion_was_deleted(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssWithout('urn:example:1'), $this->rssChanged()]);
        $processor->process($feed);
        FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail()->discussion?->delete();

        $processor->process($feed, true);
        $this->assertSame([], $seen);

        $processor->process($feed, true);
        $this->assertCount(1, $seen);
        $this->assertNull($seen[0]->feedItem->discussion);
        $this->assertNull($seen[0]->feedItem->post);

        // Flarum leaves foreign keys off on SQLite: the IDs stay there.
        if ($this->database()->getDriverName() !== 'sqlite') {
            $this->assertNull($seen[0]->feedItem->discussion_id);
            $this->assertNull($seen[0]->feedItem->post_id);
        }
    }

    public function test_manual_publishing_leaves_the_changes_to_the_next_run(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $feed = $this->feed(['auto_publish' => false]);
        $processor = $this->processor([$this->rss(), $this->rss(), $this->rssChanged(), $this->rssChanged()]);
        $processor->process($feed);
        $processor->publishPending($feed, (int) FeedItem::query()->where('guid', 'urn:example:1')->value('id'));

        $this->assertSame(2, $processor->publishPending($feed)->published);
        $this->assertSame([], $seen);

        $processor->process($feed, true);
        $this->assertCount(1, $seen);
    }

    public function test_a_change_refused_by_a_filter_is_not_reported(): void
    {
        $seen = [];
        $refused = 0;
        $this->recordChanges($seen);
        $this->extend((new Extend\Event())->listen(FeedItemFiltering::class, function (FeedItemFiltering $event) use (&$refused) {
            if (str_contains((string) $event->item->summaryHtml, 'Spam')) {
                $refused++;
                $event->cancel('Spam.');
            }
        }));
        $feed = $this->feed();
        $processor = $this->processor([$this->rss(), $this->rssChanged('Spam'), $this->rssChanged('Spam'), $this->rssChanged()]);
        $processor->process($feed);

        $result = $processor->process($feed, true);
        $this->assertSame([], $seen);
        $this->assertSame(0, $result->filtered + $result->failed);
        $feedItem = FeedItem::query()->where('guid', 'urn:example:1')->firstOrFail();
        $this->assertSame(FeedItem::STATUS_PUBLISHED, $feedItem->status);
        $this->assertNull($feedItem->error);

        $processor->process($feed, true);
        $this->assertSame(1, $refused, 'The refused content is not offered again.');

        $processor->process($feed, true);
        $this->assertCount(1, $seen, 'The next accepted change is reported.');
    }

    public function test_only_published_items_are_reported_with_the_content_they_were_published_with(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $feed = $this->feed(['auto_publish' => false]);
        $processor = $this->processor([$this->rss(), $this->rssChanged(), $this->rssChanged(), $this->rssChanged(), $this->rssChanged('Again')]);
        $processor->process($feed);

        $processor->process($feed, true);
        $this->assertSame([], $seen, 'Pending items are not reported.');

        // Published with the changed content: that content is not a change for the next run.
        $processor->publishPending($feed);
        $processor->process($feed, true);
        $this->assertSame([], $seen);

        // Manual feeds report their changes too.
        $processor->process($feed, true);
        $this->assertCount(1, $seen);
    }

    public function test_a_guid_listed_twice_is_not_reported_at_every_run(): void
    {
        $seen = [];
        $this->recordChanges($seen);
        $body = (string) $this->rss()->getBody();
        $twice = str_replace('</channel>', '<item><title>Other</title><guid>urn:example:1</guid></item></channel>', $body);
        $feed = $this->feed();
        $processor = $this->processor([new Response(200, [], $twice), new Response(200, [], $twice)]);

        $processor->process($feed);
        $processor->process($feed, true);

        $this->assertSame([], $seen);
    }
}
