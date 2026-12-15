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


// Set while an unpublished item is no longer in the feed: hidden, not deleted, so it is not new if it comes back.
return Migration::addColumns('walsgit_feeder_items', [
    'gone_at' => ['dateTime', 'nullable' => true],
]);
