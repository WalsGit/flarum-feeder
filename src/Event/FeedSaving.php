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

use Flarum\User\User;
use Walsgit\Feeder\Feed;

/**
 * An admin is saving a feed: every value is applied and validated, nothing is written yet.
 * Change $feed in place (no `save()`), or throw a ValidationException to refuse.
 */
class FeedSaving
{
    public function __construct(
        public readonly Feed $feed,
        public readonly User $actor,
    ) {
    }
}
