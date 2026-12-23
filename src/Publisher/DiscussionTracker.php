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

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving;

/**
 * Remembers the discussion that DiscussionPublisher is creating: when an extension throws after it was
 * saved, Flarum's API only gives the exception back, not the discussion.
 *
 * It listens to Saving, fired before anything is written: a listener that throws earlier leaves no discussion.
 *
 * @internal
 */
final class DiscussionTracker
{
    private bool $tracking = false;

    private ?Discussion $discussion = null;

    public function start(): void
    {
        $this->tracking = true;
        $this->discussion = null;
    }

    /**
     * @return int|null the id the discussion was given, even if its creation was rolled back since: look it up
     */
    public function stop(): ?int
    {
        $id = $this->discussion?->id;
        $this->tracking = false;
        $this->discussion = null;

        return $id;
    }

    public function handle(Saving $event): void
    {
        // Only the first one: a listener may create other discussions.
        if ($this->tracking && $this->discussion === null && ! $event->discussion->exists) {
            $this->discussion = $event->discussion;
        }
    }
}
