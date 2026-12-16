<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Data;

use DateTimeImmutable;

/**
 * A normalized feed entry, independent of the parsing library (see docs/EXTENSION-API.md).
 *
 * The HTML properties are raw feed content: untrusted, never output them as is.
 */
final class FeedItemData
{
    /**
     * @param list<string> $categories
     * @param list<FeedItemMedia> $media
     */
    public function __construct(
        public readonly string $guid,
        public readonly string $guidHash,
        public readonly ?string $url,
        public readonly string $title,
        public readonly ?string $author,
        public readonly ?string $contentHtml,
        public readonly ?string $summaryHtml,
        public readonly ?string $imageUrl,
        public readonly array $categories,
        public readonly ?DateTimeImmutable $publishedAt,
        public readonly ?DateTimeImmutable $updatedAt,
        public readonly string $contentHash,
        public readonly array $media = [],
    ) {
    }
}
