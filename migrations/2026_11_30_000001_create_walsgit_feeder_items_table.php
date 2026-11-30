<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('walsgit_feeder_items', function (Blueprint $table) {
    $table->increments('id');
    $table->unsignedInteger('feed_id');
    // sha256 of the guid (or of the normalized URL when the item has no guid).
    $table->char('guid_hash', 64);
    $table->text('guid');
    $table->string('url', 2048)->nullable();
    $table->string('title', 255)->nullable();
    $table->string('status', 16)->default('pending');
    $table->unsignedInteger('discussion_id')->nullable();
    $table->unsignedInteger('post_id')->nullable();
    $table->char('content_hash', 64)->nullable();
    $table->text('error')->nullable();
    $table->dateTime('source_published_at')->nullable();
    $table->dateTime('created_at')->nullable();

    $table->foreign('feed_id')->references('id')->on('walsgit_feeder_feeds')->cascadeOnDelete();
    $table->foreign('discussion_id')->references('id')->on('discussions')->nullOnDelete();
    $table->foreign('post_id')->references('id')->on('posts')->nullOnDelete();
    // The duplicate guarantee: an item is imported at most once per feed.
    $table->unique(['feed_id', 'guid_hash']);
    $table->index(['feed_id', 'status']);
});
