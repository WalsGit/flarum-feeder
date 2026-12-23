<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Publisher;

use Throwable;

final class PublishResult
{
    public function __construct(
        public readonly ?int $discussionId = null,
        public readonly ?int $postId = null,
        /** What went wrong once the content was created: the item is published, the error only reported. */
        public readonly ?Throwable $error = null,
    ) {
    }
}