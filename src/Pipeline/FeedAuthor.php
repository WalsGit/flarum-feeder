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

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Walsgit\Feeder\Feed;

/**
 * Who publishes a feed's items: its own author, else the default author.
 */
class FeedAuthor
{
    public const SETTING = 'walsgit-feeder.default_user_id';

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
    ) {
    }

    public function for(Feed $feed): ?User
    {
        return $feed->user ?? $this->default();
    }

    /**
     * The member chosen in the settings, else the main admin (the oldest administrator account).
     */
    public function default(): ?User
    {
        $id = (int) $this->settings->get(self::SETTING);
        $user = $id > 0 ? User::query()->find($id) : null;

        return $user ?? $this->mainAdmin();
    }

    public function mainAdmin(): ?User
    {
        return User::query()
            ->whereHas('groups', fn ($query) => $query->where('groups.id', Group::ADMINISTRATOR_ID))
            ->orderBy('id')
            ->first();
    }
}
