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

// false = new items wait as `pending` until an admin publishes (or skips) them.
return Migration::addColumns('walsgit_feeder_feeds', [
    'auto_publish' => ['boolean', 'default' => true],
]);
