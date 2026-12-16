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

use Flarum\User\User;
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Publisher\ChecksFeed;
use Walsgit\Feeder\Publisher\DiscussionPublisher;
use Walsgit\Feeder\Publisher\Publisher;
use Walsgit\Feeder\Publisher\PublishException;
use Walsgit\Feeder\Publisher\PublishResult;

/**
 * A publisher like another extension would register, whose target can be unusable.
 */
class CheckedPublisher implements Publisher, ChecksFeed
{
    /** Why the target cannot be used (static: each call gets a new instance). */
    public static ?string $refusal = null;

    /** @var list<int> actor of each check */
    public static array $checkedAs = [];

    public function __construct(
        private readonly DiscussionPublisher $discussions,
    ) {
    }

    public static function key(): string
    {
        return 'checked';
    }

    public static function reset(?string $refusal = null): void
    {
        self::$refusal = $refusal;
        self::$checkedAs = [];
    }

    public function check(Feed $feed, User $actor): void
    {
        self::$checkedAs[] = $actor->id;

        if (self::$refusal !== null) {
            throw new PublishException(self::$refusal);
        }
    }

    public function publish(Feed $feed, FeedItem $feedItem, PublishPayload $payload): PublishResult
    {
        return $this->discussions->publish($feed, $feedItem, $payload);
    }
}
