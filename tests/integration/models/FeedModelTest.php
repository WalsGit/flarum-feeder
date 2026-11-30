<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration\models;

use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\Test;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

class FeedModelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('walsgit-feeder');

        $this->prepareDatabase([
            User::class => [
                ['id' => 2, 'username' => 'bot', 'email' => 'bot@machine.local', 'is_email_confirmed' => 1],
            ],
        ]);
    }

    private function createFeed(): Feed
    {
        $this->app();

        $feed = new Feed();
        $feed->url = 'https://example.com/feed.xml';
        $feed->user_id = 2;
        $feed->tag_ids = [1, 2];
        $feed->save();

        return $feed;
    }

    private function createItem(Feed $feed, string $guid): FeedItem
    {
        $item = new FeedItem();
        $item->feed_id = $feed->id;
        $item->guid = $guid;
        $item->guid_hash = hash('sha256', $guid);
        $item->save();

        return $item;
    }

    #[Test]
    public function feed_has_defaults_and_casts(): void
    {
        $id = $this->createFeed()->id;
        $feed = Feed::query()->findOrFail($id);

        $this->assertSame('discussion', $feed->publisher);
        $this->assertTrue($feed->is_enabled);
        $this->assertSame(0, $feed->error_count);
        $this->assertSame([1, 2], $feed->tag_ids);
        $this->assertNull($feed->settings);
        $this->assertSame('bot', $feed->user?->username);
    }

    #[Test]
    public function namespaced_settings_round_trip(): void
    {
        $feed = $this->createFeed();

        $this->assertSame('fallback', $feed->setting('pro.mode', 'fallback'));

        $feed->setSetting('pro.mode', 'posts')->setSetting('pro.target_discussion_id', 12)->save();
        $feed = Feed::query()->findOrFail($feed->id);

        $this->assertSame(['pro' => ['mode' => 'posts', 'target_discussion_id' => 12]], $feed->settings);
        $this->assertSame('posts', $feed->setting('pro.mode'));
    }

    #[Test]
    public function item_defaults_to_pending_and_belongs_to_its_feed(): void
    {
        $feed = $this->createFeed();
        $item = FeedItem::query()->findOrFail($this->createItem($feed, 'urn:a')->id);

        $this->assertSame(FeedItem::STATUS_PENDING, $item->status);
        $this->assertNotNull($item->created_at);
        $this->assertSame($feed->id, $item->feed->id);
        $this->assertSame(1, $feed->items()->count());
    }

    #[Test]
    public function same_guid_in_another_feed_is_allowed(): void
    {
        $this->createItem($this->createFeed(), 'urn:shared');
        $this->createItem($this->createFeed(), 'urn:shared');

        $this->assertSame(2, FeedItem::query()->count());
    }

    #[Test]
    public function same_guid_in_the_same_feed_is_rejected(): void
    {
        $feed = $this->createFeed();
        $this->createItem($feed, 'urn:dup');

        // Last statement of the test: on PostgreSQL the failed insert aborts the transaction.
        $this->expectException(UniqueConstraintViolationException::class);
        $this->createItem($feed, 'urn:dup');
    }
}
