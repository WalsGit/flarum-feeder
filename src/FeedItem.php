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
use Flarum\Post\Post;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One imported feed entry. The unique index on (feed_id, guid_hash) prevents duplicates.
 *
 * @property int $id
 * @property int $feed_id
 * @property string $guid_hash
 * @property string $guid
 * @property string|null $url
 * @property string|null $title
 * @property string $status
 * @property int|null $discussion_id
 * @property int|null $post_id
 * @property string|null $content_hash
 * @property string|null $error
 * @property Carbon|null $source_published_at
 * @property Carbon|null $gone_at
 * @property Carbon|null $publish_after
 * @property Carbon|null $created_at
 * @property-read Feed $feed
 * @property-read Discussion|null $discussion
 * @property-read Post|null $post
 */
class FeedItem extends AbstractModel
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_FILTERED = 'filtered';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    public const UPDATED_AT = null;

    public $timestamps = true;

    protected $table = 'walsgit_feeder_items';

    protected $casts = [
        'feed_id' => 'integer',
        'discussion_id' => 'integer',
        'post_id' => 'integer',
        'source_published_at' => 'datetime',
        'gone_at' => 'datetime',
        'publish_after' => 'datetime',
    ];

    /**
     * @return BelongsTo<Feed, $this>
     */
    public function feed(): BelongsTo
    {
        return $this->belongsTo(Feed::class);
    }

    /**
     * @return BelongsTo<Discussion, $this>
     */
    public function discussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class);
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
