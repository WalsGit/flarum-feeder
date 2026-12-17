<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\unit\Publisher;

use Flarum\Testing\unit\TestCase;
use RuntimeException;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Publisher\PublishingContext;

class PublishingContextTest extends TestCase
{
    public function test_it_is_empty_outside_a_publication(): void
    {
        $context = new PublishingContext();

        $this->assertNull($context->feed());
        $this->assertNull($context->feedItem());
    }

    public function test_it_holds_the_publication_while_it_runs(): void
    {
        $context = new PublishingContext();
        $feed = new Feed();
        $item = new FeedItem();

        $seen = $context->run($feed, $item, fn () => [$context->feed(), $context->feedItem()]);

        $this->assertSame([$feed, $item], $seen, 'The callback result is returned.');
        $this->assertNull($context->feed());
        $this->assertNull($context->feedItem());
    }

    public function test_it_is_cleared_when_the_publication_throws(): void
    {
        $context = new PublishingContext();

        try {
            $context->run(new Feed(), new FeedItem(), fn () => throw new RuntimeException('refused'));
            $this->fail('The exception is not caught.');
        } catch (RuntimeException) {
        }

        $this->assertNull($context->feed());
        $this->assertNull($context->feedItem());
    }

    public function test_a_nested_publication_is_current_until_it_ends(): void
    {
        $context = new PublishingContext();
        [$outerFeed, $outerItem] = [new Feed(), new FeedItem()];
        [$innerFeed, $innerItem] = [new Feed(), new FeedItem()];

        $context->run($outerFeed, $outerItem, function () use ($context, $outerFeed, $outerItem, $innerFeed, $innerItem) {
            try {
                $context->run($innerFeed, $innerItem, function () use ($context, $innerFeed, $innerItem) {
                    $this->assertSame($innerFeed, $context->feed());
                    $this->assertSame($innerItem, $context->feedItem());

                    throw new RuntimeException('inner failed');
                });
            } catch (RuntimeException) {
            }

            $this->assertSame($outerFeed, $context->feed(), 'The outer publication is current again.');
            $this->assertSame($outerItem, $context->feedItem());
        });

        $this->assertNull($context->feed());
    }
}
