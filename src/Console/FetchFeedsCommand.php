<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use Throwable;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\Job\FetchFeedJob;
use Walsgit\Feeder\Pipeline\FeedProcessor;
use Walsgit\Feeder\Pipeline\FeedSchedule;

class FetchFeedsCommand extends Command
{
    protected $signature = 'feeder:fetch
        {--feed= : Only this feed ID (even if not due; never a disabled feed)}
        {--force : Fetch every enabled feed now and ignore the HTTP cache (ETag / Last-Modified)}';

    protected $description = 'Fetch the RSS/Atom feeds that are due and publish their new items.';

    public function handle(Container $container, Queue $queue, FeedProcessor $processor, FeedSchedule $schedule): int
    {
        $force = (bool) $this->option('force');
        $feedId = $this->option('feed');

        if ($feedId !== null) {
            $feed = Feed::query()->find((int) $feedId);

            if ($feed === null) {
                $this->error("Feed $feedId not found.");

                return self::FAILURE;
            }

            if (! $feed->is_enabled) {
                $this->error("Feed $feedId is disabled.");

                return self::FAILURE;
            }

            $feeds = collect([$feed]);
        } else {
            $query = Feed::query()->where('is_enabled', true);

            if (! $force) {
                $query->where(fn ($q) => $q->whereNull('next_fetch_at')->orWhere('next_fetch_at', '<=', Carbon::now()));
            }

            $feeds = $query->orderBy('id')->get();
        }

        if ($feeds->isEmpty()) {
            $this->info('No feed to fetch.');

            return self::SUCCESS;
        }

        // With a real queue, one job per feed; without one, run them here.
        if (! $this->isSyncQueue($container)) {
            foreach ($feeds as $feed) {
                // Pushed back now, so the next scheduler run does not queue it again while it waits.
                $schedule->planNext($feed);
                $queue->push(new FetchFeedJob($feed->id, $force || $feedId !== null));
            }

            $this->info("{$feeds->count()} feed(s) queued.");

            return self::SUCCESS;
        }

        foreach ($feeds as $feed) {
            try {
                $result = $processor->process($feed, $force || $feedId !== null);
            } catch (Throwable $e) {
                // The processor records feed errors itself; this one could not even be saved.
                // One feed failing never stops the others.
                $this->error("#$feed->id $feed->url: error: {$e->getMessage()}");

                continue;
            }

            $line = "#$feed->id $feed->url: ";
            $line .= match (true) {
                $result->error !== null => "error: $result->error",
                $result->notModified => 'not modified',
                default => "$result->published published, $result->filtered filtered, $result->failed failed".($result->pending > 0 ? ", $result->pending pending" : '').($result->remaining > 0 ? ", $result->remaining left for the next run" : ''),
            };

            $result->error !== null ? $this->error($line) : $this->line($line);
        }

        return self::SUCCESS;
    }

    private function isSyncQueue(Container $container): bool
    {
        $queue = $container->make('flarum.queue.connection');

        if (method_exists($queue, 'getDriver')) {
            $queue = $queue->getDriver();
        }

        return $queue instanceof SyncQueue;
    }
}