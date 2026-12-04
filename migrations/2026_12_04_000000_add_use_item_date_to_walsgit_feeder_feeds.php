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

// true = discussions take the item's date instead of the time they are created.
return Migration::addColumns('walsgit_feeder_feeds', [
    'use_item_date' => ['boolean', 'default' => false],
]);
