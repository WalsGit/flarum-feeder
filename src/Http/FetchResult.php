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

/**
 * Outcome of a feed download. A null body means "not modified" (HTTP 304).
 */
final class FetchResult
{
    public function __construct(
        public readonly ?string $body,
        public readonly ?string $etag,
        public readonly ?string $lastModified,
    ) {
    }

    public function isNotModified(): bool
    {
        return $this->body === null;
    }
}
