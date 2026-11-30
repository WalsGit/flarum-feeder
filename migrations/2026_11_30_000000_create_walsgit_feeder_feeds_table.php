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

return Migration::createTable('walsgit_feeder_feeds', function (Blueprint $table) {
    $table->increments('id');
    // No index on URL columns: long URLs exceed index length limits.
    $table->string('url', 2048);
    $table->string('title', 255)->nullable();
    $table->unsignedInteger('user_id')->nullable();
    $table->json('tag_ids')->nullable();
    $table->string('publisher', 64)->default('discussion');
    $table->boolean('is_enabled')->default(true);
    // NULL = use the global default interval.
    $table->unsignedInteger('interval_minutes')->nullable();
    $table->string('etag', 255)->nullable();
    $table->string('last_modified', 64)->nullable();
    $table->dateTime('last_fetched_at')->nullable();
    $table->dateTime('next_fetch_at')->nullable();
    $table->text('last_error')->nullable();
    $table->unsignedInteger('error_count')->default(0);
    // Reserved for other extensions, keyed by namespace (see docs/EXTENSION-API.md).
    $table->json('settings')->nullable();
    $table->timestamps();

    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
    // The scheduler picks enabled feeds that are due.
    $table->index(['is_enabled', 'next_fetch_at']);
});
