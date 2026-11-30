<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Pipeline;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Walsgit\Feeder\Feed;

/**
 * When a feed is fetched next: its own interval, or the global default.
 */
class FeedSchedule
{
    public const DEFAULT_INTERVAL_MINUTES = 60;
    public const MIN_INTERVAL_MINUTES = 5; // the scheduler runs every 5 minutes

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function intervalMinutes(Feed $feed): int
    {
        $minutes = $feed->interval_minutes ?? (int) $this->settings->get('walsgit-feeder.default_interval_minutes', self::DEFAULT_INTERVAL_MINUTES);

        return max(self::MIN_INTERVAL_MINUTES, $minutes > 0 ? $minutes : self::DEFAULT_INTERVAL_MINUTES);
    }

    public function planNext(Feed $feed): void
    {
        $feed->next_fetch_at = Carbon::now()->addMinutes($this->intervalMinutes($feed));
        $feed->save();
    }
}