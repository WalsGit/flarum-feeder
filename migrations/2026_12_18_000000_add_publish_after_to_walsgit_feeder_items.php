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

// Set when an extension deferred the item's publication (FeedItemScheduling): published by the first run after it.
return Migration::addColumns('walsgit_feeder_items', [
    'publish_after' => ['dateTime', 'nullable' => true],
]);
