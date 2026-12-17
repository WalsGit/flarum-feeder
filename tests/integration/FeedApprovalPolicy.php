<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\integration;

use Flarum\Discussion\Discussion;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use Walsgit\Feeder\Publisher\PublishingContext;

/**
 * The documented example: content published from a feed with test.require_approval needs approval.
 */
class FeedApprovalPolicy extends AbstractPolicy
{
    public function __construct(
        private readonly PublishingContext $publishing,
    ) {
    }

    public function startWithoutApproval(User $actor, Discussion $discussion): ?string
    {
        return $this->publishing->feed()?->setting('test.require_approval') ? $this->forceDeny() : null;
    }
}
