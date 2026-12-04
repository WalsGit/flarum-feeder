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

use DateTimeInterface;
use Flarum\User\User;

/**
 * What a publisher will publish. Mutable: BeforePublish listeners change it in place.
 */
class PublishPayload
{
    /**
     * @param string               $content Markdown, already sanitized (use Content\ContentConverter for feed HTML)
     * @param list<int>            $tagIds  ignored when flarum/tags is disabled
     * @param array<string, mixed> $meta    namespaced keys (`pro.*`), not persisted
     * @param DateTimeInterface|null $date  date given to what is published; null = the time it is published
     */
    public function __construct(
        public string $title,
        public string $content,
        public array $tagIds,
        public User $actor,
        public array $meta = [],
        public ?DateTimeInterface $date = null,
    ) {
    }
}