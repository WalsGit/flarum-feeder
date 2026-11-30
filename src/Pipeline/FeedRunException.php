<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Pipeline;

use RuntimeException;

/**
 * The feed cannot be processed (misconfiguration). The message is stored as the feed's last error.
 */
class FeedRunException extends RuntimeException
{
}