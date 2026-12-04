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

// First run of a feed: publish no current item (future_items_only), or only the newest initial_items.
return Migration::addColumns('walsgit_feeder_feeds', [
    'future_items_only' => ['boolean', 'default' => true],
    'initial_items' => ['smallInteger', 'unsigned' => true, 'default' => 5],
]);
