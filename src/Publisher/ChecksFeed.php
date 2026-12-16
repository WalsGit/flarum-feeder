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

use Flarum\User\User;
use Walsgit\Feeder\Feed;

/**
 * Optional, next to Publisher: refuses a whole run when the publisher's target cannot be used,
 * instead of letting every item fail. Must not create or change anything.
 */
interface ChecksFeed
{
    /**
     * @param User $actor the author the items would be published as
     *
     * @throws PublishException to stop the run before the feed is read
     */
    public function check(Feed $feed, User $actor): void;
}
