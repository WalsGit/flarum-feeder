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

use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Feed;

/**
 * Decide whether a new item is imported. A cancelled item is stored as `filtered`
 * with the reason, so it is never fetched again. The first cancel() wins.
 * Also fired for the new content of a published item: cancelling only prevents FeedItemChanged.
 */
class FeedItemFiltering
{
    private ?string $reason = null;

    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItemData $item,
    ) {
    }

    public function cancel(string $reason): void
    {
        $this->reason ??= $reason;
    }

    public function isCancelled(): bool
    {
        return $this->reason !== null;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }
}