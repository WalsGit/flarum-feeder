<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder;

use Flarum\Api\Context;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Event\Saving as DiscussionSaving;
use Flarum\Extend;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use Illuminate\Console\Scheduling\Event;
use Walsgit\Feeder\Api\FeedItemResource;
use Walsgit\Feeder\Api\FeedResource;
use Walsgit\Feeder\Console\FetchFeedsCommand;
use Walsgit\Feeder\Pipeline\FeedAuthor;
use Walsgit\Feeder\Pipeline\FeedProcessor;
use Walsgit\Feeder\Pipeline\FeedSchedule;
use Walsgit\Feeder\Publisher\DiscussionTracker;
use Walsgit\Feeder\Publisher\PublisherRegistry;
use Walsgit\Feeder\Providers\FeederServiceProvider;

return [
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),
    new Extend\Locales(__DIR__.'/locale'),

    // Admin-only API: /api/walsgit-feeder-feeds
    new Extend\ApiResource(FeedResource::class),
    new Extend\ApiResource(FeedItemResource::class),

    // The publisher keys, for the admin feed form only.
    (new Extend\ApiResource(ForumResource::class))
        ->fields(fn () => [
            Schema\Arr::make('walsgitFeederPublishers')
                ->visible(fn ($forum, Context $context) => $context->getActor()->isAdmin())
                ->get(fn () => resolve(PublisherRegistry::class)->keys()),
            // The author used when no default author is chosen (shown in the admin).
            Schema\Str::make('walsgitFeederMainAdminId')
                ->nullable()
                ->visible(fn ($forum, Context $context) => $context->getActor()->isAdmin())
                ->get(fn () => ($id = resolve(FeedAuthor::class)->mainAdmin()?->id) ? (string) $id : null),
            // Same rule as the admin dashboard's scheduler status: `schedule:run` ran in the last 5 minutes.
            // shortcut: reads Flarum's internal cache key, update if core renames `flarum:schedule:last_run`.
            Schema\Boolean::make('walsgitFeederSchedulerActive')
                ->visible(fn ($forum, Context $context) => $context->getActor()->isAdmin())
                ->get(fn () => ($lastRun = resolve(Cache::class)->get('flarum:schedule:last_run'))
                    && Carbon::parse($lastRun)->greaterThan(Carbon::now()->subMinutes(5))),
        ]),

    (new Extend\ServiceProvider())
        ->register(FeederServiceProvider::class),

    (new Extend\Event())
        ->listen(DiscussionSaving::class, DiscussionTracker::class),

    // Flarum models ignore $attributes: in-memory defaults are registered here.
    (new Extend\Model(Feed::class))
        ->default('publisher', 'discussion')
        ->default('is_enabled', true)
        ->default('full_content', false)
        ->default('use_item_date', false)
        ->default('future_items_only', true)
        ->default('auto_publish', true)
        ->default('initial_items', 5)
        ->default('error_count', 0),

    (new Extend\Model(FeedItem::class))
        ->default('status', FeedItem::STATUS_PENDING),

    (new Extend\Settings())
        ->default('walsgit-feeder.excerpt_length', FeedProcessor::DEFAULT_EXCERPT_LENGTH)
        ->default('walsgit-feeder.max_items_per_run', FeedProcessor::DEFAULT_MAX_ITEMS_PER_RUN)
        ->default('walsgit-feeder.first_run_max_items', FeedProcessor::DEFAULT_FIRST_RUN_MAX_ITEMS)
        ->default('walsgit-feeder.default_interval_minutes', FeedSchedule::DEFAULT_INTERVAL_MINUTES)
        ->default('walsgit-feeder.backoff_max_hours', FeedSchedule::DEFAULT_BACKOFF_MAX_HOURS)
        ->default('walsgit-feeder.disable_after_errors', FeedProcessor::DEFAULT_DISABLE_AFTER_ERRORS)
        ->default(Log\FeedLogger::SETTING, false),

    // Needs the host cron: * * * * * php flarum schedule:run
    (new Extend\Console())
        ->command(FetchFeedsCommand::class)
        ->schedule(FetchFeedsCommand::class, function (Event $event): void {
            $event->everyFiveMinutes()->withoutOverlapping();
        }),
];
