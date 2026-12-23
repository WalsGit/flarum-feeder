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

use Closure;
use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * A published item came back in the feed with another content hash. Nothing is changed on the
 * forum: it is up to the listeners. Fired once per change, never again after an error.
 */
class FeedItemChanged
{
    private ?PublishPayload $payload = null;

    /**
     * @param Closure(): PublishPayload $buildPayload
     */
    public function __construct(
        public readonly Feed $feed,
        public readonly FeedItem $feedItem,
        public readonly FeedItemData $item,
        private readonly Closure $buildPayload,
    ) {
    }

    /**
     * What would be published today for this item, after BeforePublish. Built on the first call, then shared.
     */
    public function payload(): PublishPayload
    {
        return $this->payload ??= ($this->buildPayload)();
    }
}
