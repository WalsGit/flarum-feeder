<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Job;

use Flarum\Queue\AbstractJob;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\Pipeline\FeedProcessor;

/**
 * Runs one feed in a queue worker, so a slow feed never holds the scheduler.
 */
class FetchFeedJob extends AbstractJob
{
    public function __construct(
        public readonly int $feedId,
        public readonly bool $force = false,
    ) {
        parent::__construct();
    }

    public function handle(FeedProcessor $processor): void
    {
        $feed = Feed::query()->find($this->feedId);

        // Deleted or disabled since it was queued: nothing to do.
        if ($feed !== null && ($feed->is_enabled || $this->force)) {
            $processor->process($feed, $this->force);
        }
    }
}