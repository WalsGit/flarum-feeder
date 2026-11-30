<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Parser;

use RuntimeException;

/**
 * The downloaded document is not a readable RSS or Atom feed.
 */
class FeedParseException extends RuntimeException
{
}
