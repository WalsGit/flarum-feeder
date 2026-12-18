<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Api;

use Flarum\Api\Context as FlarumContext;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tobyz\JsonApiServer\Context;
use Walsgit\Feeder\Event\FeedSaving;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Pipeline\FeedProcessor;
use Walsgit\Feeder\Pipeline\FeedRunResult;
use Walsgit\Feeder\Pipeline\FeedSchedule;
use Walsgit\Feeder\Publisher\PublisherRegistry;
use Walsgit\Feeder\Settings\SettingsValidator;

/**
 * Admin-only JSON:API resource for feeds: /api/walsgit-feeder-feeds.
 *
 * @extends AbstractDatabaseResource<Feed>
 */
class FeedResource extends AbstractDatabaseResource
{
    public function __construct(
        private readonly Container $container,
        private readonly PublisherRegistry $publishers,
        private readonly ExtensionManager $extensions,
        private readonly ConnectionInterface $db,
        private readonly Cache $cache,
    ) {
    }

    public function type(): string
    {
        return 'walsgit-feeder-feeds';
    }

    public function model(): string
    {
        return Feed::class;
    }

    public function scope(Builder $query, Context $context): void
    {
        // Counts in the same query: no extra query per feed in the admin list.
        $query->withCount([
            'currentItems as items_count',
            'currentItems as failed_items_count' => fn (Builder $q) => $q->where('status', FeedItem::STATUS_FAILED),
            'items as published_items_count' => fn (Builder $q) => $q->where('status', FeedItem::STATUS_PUBLISHED),
            'currentItems as pending_items_count' => fn (Builder $q) => $q->where('status', FeedItem::STATUS_PENDING),
        ]);
        $query->withAggregate(
            'createdDiscussions as discussions_count',
            $this->db->raw('distinct '.$query->getGrammar()->wrap('discussions.id')),
            'count',
        );
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()->admin(),
            Endpoint\Show::make()->admin(),
            Endpoint\Create::make()->admin(),
            Endpoint\Update::make()->admin(),
            Endpoint\Delete::make()->admin(),
            Endpoint\Endpoint::make('fetch')
                ->route('POST', '/{id}/fetch')
                ->admin()
                ->action(fn (FlarumContext $context) => $this->runNow($context->model, $context)),
            // Runs the feed and forgets its failed items (or only `?itemId=ID`) once it is read: those still in it are imported again.
            Endpoint\Endpoint::make('retryFailed')
                ->route('POST', '/{id}/retry-failed')
                ->admin()
                ->action(function (FlarumContext $context) {
                    /** @var Feed $feed */
                    $feed = $context->model;

                    $failed = $feed->currentItems()->where('status', FeedItem::STATUS_FAILED);
                    $itemId = $context->queryParam('itemId');

                    if ($itemId !== null) {
                        $failed->whereKey((int) $itemId);

                        if (! $failed->exists()) {
                            throw new ValidationException(['item' => 'This item is not a failed item of this feed.']);
                        }
                    }

                    return $this->runNow($feed, $context, $failed);
                }),
            // Manual publishing: reads the feed again and publishes its pending items, or only `?itemId=ID` (pending or skipped).
            // `?useItemDate=1` dates the discussions with the items' dates.
            Endpoint\Endpoint::make('publishPending')
                ->route('POST', '/{id}/publish-pending')
                ->admin()
                ->action(function (FlarumContext $context) {
                    /** @var Feed $feed */
                    $feed = $context->model;
                    $itemId = $context->queryParam('itemId');

                    return $this->locked($feed, $context, function () use ($feed, $itemId, $context) {
                        $result = $this->container->make(FeedProcessor::class)->publishPending(
                            $feed,
                            $itemId !== null ? (int) $itemId : null,
                            (bool) $context->queryParam('useItemDate'),
                        );

                        if ($result->error !== null) {
                            throw new ValidationException(['feed' => "Nothing was published: $result->error"]);
                        }

                        return $result;
                    });
                }),
            // Manual publishing: the pending items (or only `?itemId=ID`) will not be published (unless one by one later).
            Endpoint\Endpoint::make('skipPending')
                ->route('POST', '/{id}/skip-pending')
                ->admin()
                ->action(function (FlarumContext $context) {
                    /** @var Feed $feed */
                    $feed = $context->model;
                    $itemId = $context->queryParam('itemId');
                    $skipped = $feed->currentItems()
                        ->where('status', FeedItem::STATUS_PENDING)
                        ->when($itemId !== null, fn ($query) => $query->whereKey((int) $itemId))
                        ->update(['status' => FeedItem::STATUS_SKIPPED]);

                    if ($skipped === 0 && $itemId !== null) {
                        throw new ValidationException(['item' => 'This item is not a pending item of this feed.']);
                    }

                    return $this->query($context)->findOrFail($feed->id);
                }),
        ];
    }

    /**
     * `DELETE /{id}?deleteDiscussions=1` also deletes, for good, the discussions the feed created.
     *
     * @param Feed $model
     */
    public function deleting(object $model, Context $context): void
    {
        if (! $context instanceof FlarumContext || ! $context->queryParam('deleteDiscussions')) {
            return;
        }

        /** @var DiscussionResource $discussions */
        $discussions = $context->api->getResource(DiscussionResource::class);
        $actor = $context->getActor();
        $ids = $model->createdDiscussions()->pluck('discussions.id');

        // The discussion resource's own delete action: other extensions, the search index and the counters follow.
        foreach (Discussion::query()->whereIn('id', $ids)->get() as $discussion) {
            $actor->assertCan('delete', $discussion);
            $discussions->deleteAction($discussion, $context);
        }
    }

    /**
     * Runs the feed in this request (no sub-process), ignoring its schedule and HTTP cache.
     *
     * @param HasMany<FeedItem, Feed>|null $retry failed items to import again
     */
    private function runNow(Feed $feed, FlarumContext $context, ?HasMany $retry = null): Feed
    {
        return $this->locked($feed, $context, fn () => $this->container->make(FeedProcessor::class)->process($feed, true, $retry));
    }

    /**
     * Runs $work on an enabled feed while no other request works on it, then returns the feed with fresh
     * counts and the result of the run (`run` attribute).
     *
     * @param callable(): FeedRunResult $work
     */
    private function locked(Feed $feed, FlarumContext $context, callable $work): Feed
    {
        $this->assertEnabled($feed);

        $lock = $this->cache->lock("walsgit-feeder.fetch.$feed->id", 300);

        if (! $lock->get()) {
            throw new ValidationException(['feed' => 'This feed is already being fetched.']);
        }

        try {
            $result = $work();
        } finally {
            $lock->release();
        }

        /** @var Feed $fresh */
        $fresh = $this->query($context)->findOrFail($feed->id);

        return $fresh->setAttribute('run_result', $result);
    }

    /**
     * A disabled feed never publishes, not even on demand.
     */
    private function assertEnabled(Feed $feed): void
    {
        if (! $feed->is_enabled) {
            throw new ValidationException(['feed' => 'This feed is disabled. Enable it first.']);
        }
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('url')
                ->requiredOnCreate()
                ->writable()
                ->maxLength(2048)
                // The fetcher refuses anything else anyway; this gives the admin a clear error.
                ->regex('#^https?://[^\s/]+#i'),
            Schema\Str::make('title')
                ->writable()
                ->nullable()
                ->maxLength(255),
            Schema\Arr::make('tagIds')
                ->property('tag_ids')
                ->writable()
                ->nullable()
                ->get(fn (Feed $feed) => array_values($feed->tag_ids ?? []))
                // Flarum evaluates a callable rule with the context: it returns the Laravel closure rule.
                ->rule(fn () => function (string $attribute, mixed $value, callable $fail) {
                    $this->validateTagIds($value, $fail);
                })
                ->set(function (Feed $feed, ?array $value) {
                    $feed->tag_ids = $value === null ? null : array_values(array_unique(array_map('intval', $value)));
                }),
            Schema\Str::make('publisher')
                ->writable()
                ->in($this->publishers->keys()),
            Schema\Boolean::make('isEnabled')
                ->property('is_enabled')
                ->writable()
                ->set(function (Feed $feed, bool $value) {
                    // Enabling a feed again starts it afresh: errors forgotten, fetched at the next scheduler run.
                    if ($value && $feed->exists && ! $feed->is_enabled) {
                        $feed->error_count = 0;
                        $feed->last_error = null;
                        $feed->next_fetch_at = null;
                    }

                    $feed->is_enabled = $value;
                }),
            Schema\Boolean::make('useItemDate')
                ->property('use_item_date')
                ->writable(),
            Schema\Boolean::make('autoPublish')
                ->property('auto_publish')
                ->writable(),
            Schema\Boolean::make('futureItemsOnly')
                ->property('future_items_only')
                ->writable(),
            Schema\Integer::make('initialItems')
                ->property('initial_items')
                ->writable()
                ->min(0)
                ->max(100),
            Schema\Boolean::make('fullContent')
                ->property('full_content')
                ->writable(),
            Schema\Integer::make('intervalMinutes')
                ->property('interval_minutes')
                ->writable()
                ->nullable()
                ->min(FeedSchedule::MIN_INTERVAL_MINUTES)
                ->max(60 * 24 * 7),
            Schema\Arr::make('settings')
                ->writable()
                ->nullable()
                ->get(fn (Feed $feed) => (object) ($feed->settings ?? []))
                ->set(function (Feed $feed, ?array $value) {
                    $feed->settings = $this->validateSettings($value ?? [], $feed);
                }),

            Schema\DateTime::make('lastFetchedAt')->property('last_fetched_at'),
            Schema\DateTime::make('nextFetchAt')->property('next_fetch_at'),
            Schema\Str::make('lastError')->property('last_error')->nullable(),
            Schema\Integer::make('errorCount')->property('error_count'),
            Schema\Integer::make('itemCount')
                ->get(fn (Feed $feed) => (int) ($feed->getAttribute('items_count') ?? $feed->currentItems()->count())),
            Schema\Integer::make('failedItemCount')
                ->get(fn (Feed $feed) => (int) ($feed->getAttribute('failed_items_count') ?? $feed->currentItems()->where('status', FeedItem::STATUS_FAILED)->count())),
            Schema\Integer::make('publishedItemCount')
                ->get(fn (Feed $feed) => (int) ($feed->getAttribute('published_items_count') ?? $feed->items()->where('status', FeedItem::STATUS_PUBLISHED)->count())),
            Schema\Integer::make('pendingItemCount')
                ->get(fn (Feed $feed) => (int) ($feed->getAttribute('pending_items_count') ?? $feed->currentItems()->where('status', FeedItem::STATUS_PENDING)->count())),
            Schema\Integer::make('discussionCount')
                ->get(fn (Feed $feed) => (int) ($feed->getAttribute('discussions_count') ?? $feed->createdDiscussions()->distinct()->count('discussions.id'))),
            Schema\DateTime::make('createdAt')->property('created_at'),
            // What the run just did, in the responses of `fetch`, `retry-failed` and `publish-pending` only.
            Schema\Arr::make('run')
                ->nullable()
                ->get(function (Feed $feed) {
                    $result = $feed->getAttribute('run_result');

                    return $result instanceof FeedRunResult ? [
                        'published' => $result->published,
                        'pending' => $result->pending,
                        'deferred' => $result->deferred,
                        'failed' => $result->failed,
                        'filtered' => $result->filtered,
                        'gone' => $result->gone,
                    ] : null;
                }),

            // The last 50 imported items, for the admin items page (include=latestItems.discussion).
            Schema\Relationship\ToMany::make('latestItems')
                ->type('walsgit-feeder-items')
                ->includable()
                ->get(fn (Feed $feed) => $feed->currentItems()->orderByDesc('id')->limit(50)->get()->all()),

            // Optional: a feed without an author publishes as the default author.
            Schema\Relationship\ToOne::make('user')
                ->type('users')
                ->includable()
                ->writable()
                ->nullable(),
        ];
    }

    public function creating(object $model, Context $context): ?object
    {
        // A new feed is fetched by the next scheduler run.
        $model->next_fetch_at = null;

        return $model;
    }

    public function saving(object $model, Context $context): ?object
    {
        $this->events->dispatch(new FeedSaving($model, $context->getActor()));

        return $model;
    }

    /**
     * @param callable(string): void $fail
     */
    private function validateTagIds(mixed $value, callable $fail): void
    {
        if ($value === null) {
            return;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            $fail('The tag IDs must be a list of integers.');

            return;
        }

        foreach ($value as $id) {
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                $fail('The tag IDs must be a list of integers.');

                return;
            }
        }

        // Tags are optional: without flarum/tags the IDs are kept but not used.
        if ($value !== [] && $this->extensions->isEnabled('flarum-tags')) {
            $ids = array_unique(array_map('intval', $value));
            $found = $this->db->table('tags')->whereIn('id', $ids)->count();

            if ($found !== count($ids)) {
                $fail('One of the tags does not exist.');
            }
        }
    }

    /**
     * Each namespace sent is validated by the validator registered for it and replaces the
     * stored one; namespaces not sent are kept. An unknown namespace is rejected.
     *
     * @param array<mixed> $value
     *
     * @return array<string, mixed>|null
     */
    private function validateSettings(array $value, Feed $feed): ?array
    {
        /** @var array<string, class-string<SettingsValidator>> $validators */
        $validators = $this->container->make('walsgit-feeder.settings_validators');
        $settings = $feed->settings ?? [];

        foreach ($value as $namespace => $values) {
            $namespace = (string) $namespace;

            if (! isset($validators[$namespace])) {
                throw new ValidationException(['settings' => "Unknown settings namespace \"$namespace\"."]);
            }

            if (! is_array($values)) {
                throw new ValidationException(['settings' => "Settings \"$namespace\" must be an object."]);
            }

            /** @var SettingsValidator $validator */
            $validator = $this->container->make($validators[$namespace]);
            $settings[$namespace] = $validator->validate($values, $feed);
        }

        return $settings === [] ? null : $settings;
    }
}
