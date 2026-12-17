<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Publisher;

use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * Tells which feed item is being published, from anywhere (a policy, a Flarum event listener...)
 * while a publisher's publish() runs. Shared service: get it through constructor injection.
 */
final class PublishingContext
{
    /** @var list<array{Feed, FeedItem}> publications in progress, innermost last */
    private array $stack = [];

    /** The feed being published, null outside a publication. */
    public function feed(): ?Feed
    {
        return $this->current()[0] ?? null;
    }

    /** The stored item being published (status pending), null outside a publication. */
    public function feedItem(): ?FeedItem
    {
        return $this->current()[1] ?? null;
    }

    /**
     * @internal called by the pipeline around Publisher::publish()
     *
     * @template T
     *
     * @param callable(): T $publish
     *
     * @return T
     */
    public function run(Feed $feed, FeedItem $feedItem, callable $publish): mixed
    {
        $this->stack[] = [$feed, $feedItem];

        try {
            return $publish();
        } finally {
            array_pop($this->stack);
        }
    }

    /** @return array{Feed, FeedItem}|null */
    private function current(): ?array
    {
        return end($this->stack) ?: null;
    }
}
