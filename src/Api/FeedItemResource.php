<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Api;

use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Walsgit\Feeder\FeedItem;

/**
 * Imported items, only reachable as the `latestItems` of a feed (admin-only): no endpoint of its own.
 *
 * @extends AbstractDatabaseResource<FeedItem>
 */
class FeedItemResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'walsgit-feeder-items';
    }

    public function model(): string
    {
        return FeedItem::class;
    }

    public function endpoints(): array
    {
        return [];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('title')->nullable(),
            Schema\Str::make('url')->nullable(),
            Schema\Str::make('status'),
            Schema\Str::make('error')->nullable(),
            Schema\DateTime::make('sourcePublishedAt')->property('source_published_at')->nullable(),
            Schema\DateTime::make('publishAfter')->property('publish_after')->nullable(),
            Schema\DateTime::make('createdAt')->property('created_at')->nullable(),

            Schema\Relationship\ToOne::make('discussion')
                ->type('discussions')
                ->includable(),
        ];
    }
}
