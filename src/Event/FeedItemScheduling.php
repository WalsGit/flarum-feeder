<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Event;

use Carbon\Carbon;
use DateTimeImmutable;
use DateTimeInterface;
use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * Decide when an item of an automatic feed is published: now, or later with defer().
 * Fired again when a deferred item is due. The latest date wins.
 */
class FeedItemScheduling
{
    private ?DateTimeImmutable $until = null;

    /**
     * @param int $runCount items this run already let through to publication (not deferred) before this one
     */
    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItem $feedItem,
        public readonly FeedItemData $item,
        public readonly int $runCount,
    ) {
    }

    /**
     * Publishes the item at the first run after $until. A date not in the future is ignored.
     */
    public function defer(DateTimeInterface $until): void
    {
        if ($until->getTimestamp() > Carbon::now()->getTimestamp() && ($this->until === null || $until > $this->until)) {
            $this->until = DateTimeImmutable::createFromInterface($until);
        }
    }

    public function deferredUntil(): ?DateTimeImmutable
    {
        return $this->until;
    }
}
