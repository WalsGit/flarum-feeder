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

use Carbon\Carbon;
use DateTimeInterface;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Post\Post;
use Throwable;
use Walsgit\Feeder\Content\ContentConverter;
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;

/**
 * Default publisher: one discussion per item, created through Flarum's API as the
 * feed's author, so permissions, tags, approval, notifications and search all apply.
 */
class DiscussionPublisher implements Publisher
{
    public function __construct(
        private readonly JsonApi $api,
        private readonly ExtensionManager $extensions,
        private readonly ContentConverter $converter,
        private readonly DiscussionTracker $tracker,
    ) {
    }

    public static function key(): string
    {
        return 'discussion';
    }

    public function publish(Feed $feed, FeedItem $feedItem, PublishPayload $payload): PublishResult
    {
        $relationships = [];

        if ($payload->tagIds !== [] && $this->extensions->isEnabled('flarum-tags')) {
            $relationships['tags'] = [
                'data' => array_map(fn (int $id) => ['type' => 'tags', 'id' => (string) $id], $payload->tagIds),
            ];
        }

        $error = null;
        $this->tracker->start();

        try {
            /** @var Discussion $discussion */
            $discussion = $this->api->forResource(DiscussionResource::class)
                ->forEndpoint('create')
                ->process([
                    'data' => [
                        'attributes' => [
                            'title' => $payload->title,
                            // An item with nothing but a title has that plain text as its content.
                            'content' => $payload->content === $payload->title ? $this->converter->escapeMarkdown($payload->title) : $payload->content,
                        ],
                        'relationships' => $relationships,
                    ],
                ], [], ['actor' => $payload->actor]);
        } catch (Throwable $e) {
            $error = $e;
        }

        $id = $this->tracker->stop();

        if ($error !== null) {
            // Already saved: failing the item would publish it twice when it is retried.
            $discussion = ($id !== null ? Discussion::query()->find($id) : null)
                ?? throw new PublishException(ErrorMessage::from($error), 0, $error);
        }

        if ($payload->date !== null) {
            try {
                $this->backdate($discussion, $payload->date);
            } catch (Throwable $e) {
                $error ??= $e;
            }
        }

        return new PublishResult($discussion->id, $discussion->first_post_id, $error);
    }

    /**
     * The API cannot set a creation date: once created, the discussion and its first post get the item's date.
     */
    private function backdate(Discussion $discussion, DateTimeInterface $date): void
    {
        $date = Carbon::instance($date);

        Post::query()->whereKey($discussion->first_post_id)->update(['created_at' => $date]);

        $discussion->created_at = $date;
        $discussion->last_posted_at = $date;
        $discussion->save();
    }
}