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

// false = import an excerpt and the source link (default, safer for copyright).
return Migration::addColumns('walsgit_feeder_feeds', [
    'full_content' => ['boolean', 'default' => false],
]);