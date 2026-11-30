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
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * Last chance to change what gets published: modify $payload in place.
 */
class BeforePublish
{
    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItem $feedItem,
        public readonly FeedItemData $item,
        public readonly PublishPayload $payload,
    ) {
    }
}