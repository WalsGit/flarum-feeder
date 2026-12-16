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

/**
 * An image, video, sound or other file of a feed entry (see docs/EXTENSION-API.md).
 *
 * The URL is untrusted feed content: http(s) only, but never fetched nor checked.
 */
final class FeedItemMedia
{
    public const KIND_IMAGE = 'image';
    public const KIND_VIDEO = 'video';
    public const KIND_AUDIO = 'audio';
    public const KIND_FILE = 'file';

    /**
     * @param self::KIND_* $kind
     * @param string|null $mimeType as announced by the feed: rely on $kind instead
     */
    public function __construct(
        public readonly string $url,
        public readonly ?string $mimeType,
        public readonly string $kind,
    ) {
    }
}
