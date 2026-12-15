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

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;

/**
 * An RSS/Atom feed whose items are imported into the forum.
 *
 * @property int $id
 * @property string $url
 * @property string|null $title
 * @property int|null $user_id
 * @property int[]|null $tag_ids
 * @property string $publisher
 * @property bool $is_enabled
 * @property bool $full_content
 * @property bool $use_item_date
 * @property bool $future_items_only
 * @property bool $auto_publish
 * @property int $initial_items
 * @property int|null $interval_minutes
 * @property string|null $etag
 * @property string|null $last_modified
 * @property Carbon|null $last_fetched_at
 * @property Carbon|null $next_fetch_at
 * @property string|null $last_error
 * @property int $error_count
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
class Feed extends AbstractModel
{
    public $timestamps = true;

    protected $table = 'walsgit_feeder_feeds';

    protected $casts = [
        'user_id' => 'integer',
        'tag_ids' => 'array',
        'is_enabled' => 'boolean',
        'full_content' => 'boolean',
        'use_item_date' => 'boolean',
        'future_items_only' => 'boolean',
        'auto_publish' => 'boolean',
        'initial_items' => 'integer',
        'interval_minutes' => 'integer',
        'last_fetched_at' => 'datetime',
        'next_fetch_at' => 'datetime',
        'error_count' => 'integer',
        'settings' => 'array',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<FeedItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(FeedItem::class);
    }

    /**
     * The items without the unpublished ones no longer in the feed: what the admin sees and acts on.
     *
     * @return HasMany<FeedItem, $this>
     */
    public function currentItems(): HasMany
    {
        return $this->items()->whereNull('gone_at');
    }

    /**
     * The discussions whose first post is one of the feed's items, not those where the feed only replied.
     * A discussion comes back once per item published in that post: count or select distinct IDs.
     *
     * @return BelongsToMany<Discussion, $this>
     */
    public function createdDiscussions(): BelongsToMany
    {
        return $this->belongsToMany(Discussion::class, 'walsgit_feeder_items', 'feed_id', 'discussion_id')
            ->whereColumn('discussions.first_post_id', 'walsgit_feeder_items.post_id');
    }

    /**
     * Read a namespaced setting with dot notation, e.g. `pro.mode`.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->settings ?? [], $key, $default);
    }

    /**
     * Write a namespaced setting with dot notation. Not saved until `save()`.
     */
    public function setSetting(string $key, mixed $value): static
    {
        $settings = $this->settings ?? [];
        Arr::set($settings, $key, $value);
        $this->settings = $settings;

        return $this;
    }
}
