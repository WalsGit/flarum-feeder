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
 * When a feed is fetched next: its own interval, or the global default,
 * stretched after repeated errors (backoff).
 */
class FeedSchedule
{
    public const DEFAULT_INTERVAL_MINUTES = 60;
    public const MIN_INTERVAL_MINUTES = 5; // the scheduler runs every 5 minutes
    public const DEFAULT_BACKOFF_MAX_HOURS = 24;

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function intervalMinutes(Feed $feed): int
    {
        $minutes = $feed->interval_minutes ?? (int) $this->settings->get('walsgit-feeder.default_interval_minutes', self::DEFAULT_INTERVAL_MINUTES);

        return max(self::MIN_INTERVAL_MINUTES, $minutes > 0 ? $minutes : self::DEFAULT_INTERVAL_MINUTES);
    }

    /**
     * The interval doubled for each error after the first one, up to the backoff cap
     * (`walsgit-feeder.backoff_max_hours`, 0 = no backoff). Never shorter than the interval.
     */
    public function delayAfterErrorsMinutes(Feed $feed): int
    {
        $interval = $this->intervalMinutes($feed);
        $maxMinutes = max(0, (int) $this->settings->get('walsgit-feeder.backoff_max_hours', self::DEFAULT_BACKOFF_MAX_HOURS)) * 60;

        if ($feed->error_count <= 1 || $maxMinutes <= $interval) {
            return $interval;
        }

        // The exponent is capped so the multiplication cannot overflow.
        return min($maxMinutes, $interval * 2 ** min($feed->error_count - 1, 20));
    }

    public function planNext(Feed $feed): void
    {
        $feed->next_fetch_at = Carbon::now()->addMinutes($this->intervalMinutes($feed));
        $feed->save();
    }
}