<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Providers;

use Flarum\Foundation\AbstractServiceProvider;
use Illuminate\Contracts\Container\Container;
use Walsgit\Feeder\Log\FeedLogger;
use Walsgit\Feeder\Publisher\DiscussionPublisher;
use Walsgit\Feeder\Publisher\DiscussionTracker;
use Walsgit\Feeder\Publisher\PublisherRegistry;
use Walsgit\Feeder\Publisher\PublishingContext;

class FeederServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('walsgit-feeder.publishers', fn () => [DiscussionPublisher::class]);
        $this->container->singleton('walsgit-feeder.settings_validators', fn () => []);
        $this->container->singleton(FeedLogger::class);
        $this->container->singleton(PublishingContext::class);
        $this->container->singleton(DiscussionTracker::class);

        $this->container->singleton(PublisherRegistry::class, function (Container $container) {
            return new PublisherRegistry($container, array_values(array_unique($container->make('walsgit-feeder.publishers'))));
        });
    }
}