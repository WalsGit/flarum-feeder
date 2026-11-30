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

use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Publisher\PublishResult;

/**
 * An item was published and its row updated (status `published`).
 */
class ItemPublished
{
    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItem $feedItem,
        public readonly PublishResult $result,
    ) {
    }
}