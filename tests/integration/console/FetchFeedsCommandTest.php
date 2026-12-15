<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration\console;

use Carbon\Carbon;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Http\FeedFetcher;

class FetchFeedsCommandTest extends ConsoleTestCase
{
    private MockHandler $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('walsgit-feeder');

        $this->prepareDatabase([
            User::class => [
                ['id' => 2, 'username' => 'newsbot', 'email' => 'newsbot@machine.local', 'is_email_confirmed' => 1],
            ],
        ]);
    }

    /**
     * @param list<Response> $responses
     */
    private function mockHttp(array $responses): void
    {
        $this->http = new MockHandler($responses);
        $this->app()->getContainer()->instance(FeedFetcher::class, new FeedFetcher(new Client(['handler' => HandlerStack::create($this->http)])));
    }

    private function rss(): Response
    {
        return new Response(200, ['ETag' => '"v1"'], (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function feed(array $attributes = []): Feed
    {
        $this->app();

        $feed = new Feed();
        $feed->url = 'https://93.184.215.14/feed.xml';
        $feed->user_id = 2;
        $feed->future_items_only = false;
        $feed->initial_items = 100;
        $feed->forceFill($attributes)->save();

        return $feed;
    }

    public function test_only_enabled_due_feeds_are_fetched(): void
    {
        $this->mockHttp([$this->rss()]);
        $due = $this->feed(['next_fetch_at' => Carbon::now()->subMinute()]);
        $notDue = $this->feed(['next_fetch_at' => Carbon::now()->addHour()]);
        $disabled = $this->feed(['is_enabled' => false]);

        $output = $this->runCommand(['command' => 'feeder:fetch']);

        $this->assertStringContainsString("#$due->id", $output);
        $this->assertStringContainsString('3 published', $output);
        $this->assertStringNotContainsString("#$notDue->id", $output);
        $this->assertStringNotContainsString("#$disabled->id", $output);

        // The next run is planned with the default interval (60 minutes).
        $next = $due->refresh()->next_fetch_at;
        $this->assertNotNull($next);
        $this->assertEqualsWithDelta(Carbon::now()->addMinutes(60)->getTimestamp(), $next->getTimestamp(), 5);
    }

    public function test_feed_option_runs_one_feed_even_if_not_due(): void
    {
        $this->mockHttp([$this->rss()]);
        $this->feed();
        $target = $this->feed(['next_fetch_at' => Carbon::now()->addHour(), 'interval_minutes' => 15]);

        $output = $this->runCommand(['command' => 'feeder:fetch', '--feed' => (string) $target->id]);

        $this->assertStringContainsString("#$target->id", $output);
        $this->assertSame(3, FeedItem::query()->where('feed_id', $target->id)->count());
        $this->assertSame(0, $this->http->count(), 'Only one feed was requested.');
        $this->assertEqualsWithDelta(Carbon::now()->addMinutes(15)->getTimestamp(), $target->refresh()->next_fetch_at?->getTimestamp(), 5);
    }

    public function test_feed_option_never_runs_a_disabled_feed(): void
    {
        $this->mockHttp([$this->rss()]);
        $feed = $this->feed(['is_enabled' => false]);

        $output = $this->runCommand(['command' => 'feeder:fetch', '--feed' => (string) $feed->id]);

        $this->assertStringContainsString("Feed $feed->id is disabled", $output);
        $this->assertSame(1, $this->http->count(), 'The feed was not requested.');
    }

    public function test_unknown_feed_id_fails(): void
    {
        $this->app();

        $this->assertStringContainsString('Feed 999 not found', $this->runCommand(['command' => 'feeder:fetch', '--feed' => '999']));
    }

    public function test_a_failing_feed_does_not_stop_the_others(): void
    {
        $this->mockHttp([new Response(500), $this->rss()]);
        $broken = $this->feed();
        $working = $this->feed();

        $output = $this->runCommand(['command' => 'feeder:fetch']);

        $this->assertStringContainsString('HTTP error 500', $output);
        $this->assertSame(1, $broken->refresh()->error_count);
        $this->assertSame(3, FeedItem::query()->where('feed_id', $working->id)->count());
    }

    public function test_items_over_the_limit_wait_for_the_next_run(): void
    {
        $this->setting('walsgit-feeder.max_items_per_run', '2');
        $this->mockHttp([$this->rss(), $this->rss()]);
        $feed = $this->feed();

        $output = $this->runCommand(['command' => 'feeder:fetch']);

        $this->assertStringContainsString('2 published', $output);
        $this->assertStringContainsString('1 left for the next run', $output);
        $this->assertNull($feed->refresh()->etag, 'Validators are not stored while items are left over.');
        $this->assertEqualsWithDelta(Carbon::now()->addMinutes(5)->getTimestamp(), $feed->next_fetch_at?->getTimestamp(), 5);

        $this->runCommand(['command' => 'feeder:fetch', '--force' => true]);

        $this->assertSame(3, FeedItem::query()->where('feed_id', $feed->id)->count());
        $this->assertSame('"v1"', $feed->refresh()->etag);
    }

    public function test_a_feed_that_cannot_be_saved_does_not_stop_the_others(): void
    {
        $this->mockHttp([$this->rss(), $this->rss()]);
        $broken = $this->feed();
        $working = $this->feed();
        Feed::saving(fn (Feed $feed) => $feed->id === $broken->id ? throw new \RuntimeException('cannot save') : null);

        $output = $this->runCommand(['command' => 'feeder:fetch']);

        $this->assertStringContainsString('cannot save', $output);
        $this->assertSame(3, FeedItem::query()->where('feed_id', $working->id)->count());
    }
}
