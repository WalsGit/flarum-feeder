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

/**
 * Counts of one feed run. $error is set when the whole run failed (fetch, parse, setup).
 */
final class FeedRunResult
{
    public int $published = 0;
    public int $filtered = 0;
    public int $failed = 0;
    /** New items waiting for an admin (manual publishing). */
    public int $pending = 0;
    /** Items to publish that are no longer in the feed (manual publishing). */
    public int $gone = 0;
    /** Items an extension deferred (FeedItemScheduling). */
    public int $deferred = 0;
    /** Items let through to publication by FeedItemScheduling in this run. */
    public int $scheduled = 0;
    /** New items left for the next run (per-run limit). */
    public int $remaining = 0;
    public bool $notModified = false;
    public ?string $error = null;
}