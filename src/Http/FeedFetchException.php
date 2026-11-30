<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Http;

use RuntimeException;

/**
 * A feed could not be downloaded. The message is safe to store as the feed's last error.
 */
class FeedFetchException extends RuntimeException
{
}
