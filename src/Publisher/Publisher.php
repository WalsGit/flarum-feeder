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

use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * Turns a feed item into forum content. Register implementations with the Feeder extender.
 *
 * Create content through Flarum's internal API (Flarum\Api\JsonApi) as $payload->actor,
 * never by writing to the database.
 */
interface Publisher
{
    /**
     * Unique key stored in walsgit_feeder_feeds.publisher, e.g. "discussion".
     */
    public static function key(): string;

    /**
     * @throws PublishException to mark the item as failed with a message (nothing was published)
     */
    public function publish(Feed $feed, FeedItem $feedItem, PublishPayload $payload): PublishResult;
}