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
 * A new item (never imported for this feed) was read from the feed. Informational.
 */
class FeedItemFetched
{
    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItemData $item,
    ) {
    }
}