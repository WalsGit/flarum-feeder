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

use Carbon\Carbon;
use DateTimeImmutable;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;
use Walsgit\Feeder\Content\ContentConverter;
use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Data\PublishPayload;
use Walsgit\Feeder\Event\BeforePublish;
use Walsgit\Feeder\Event\FeedItemChanged;
use Walsgit\Feeder\Event\FeedItemFetched;
use Walsgit\Feeder\Event\FeedItemFiltering;
use Walsgit\Feeder\Event\FeedItemScheduling;
use Walsgit\Feeder\Event\ItemPublished;
use Walsgit\Feeder\Feed;
use Walsgit\Feeder\FeedItem;
use Walsgit\Feeder\Http\FeedFetcher;
use Walsgit\Feeder\Log\FeedLogger;
use Walsgit\Feeder\Parser\FeedParser;
use Walsgit\Feeder\Publisher\ChecksFeed;
use Walsgit\Feeder\Publisher\ErrorMessage;
use Walsgit\Feeder\Publisher\PublisherRegistry;
use Walsgit\Feeder\Publisher\PublishingContext;

/**
 * Runs one feed through the pipeline described in docs/EXTENSION-API.md:
 * fetch → parse → skip known items → events → store → schedule → build payload → publish → report changed items.
 *
 * A failing item never stops the others; a failing feed is recorded on the feed row.
 */
class FeedProcessor
{
    public const DEFAULT_EXCERPT_LENGTH = 500;
    public const DEFAULT_MAX_ITEMS_PER_RUN = 20;
    public const DEFAULT_FIRST_RUN_MAX_ITEMS = 50;
    public const DEFAULT_DISABLE_AFTER_ERRORS = 0; // never
    public const TITLE_MAX_LENGTH = 80; // Flarum's discussion title limit

    public function __construct(
        private readonly FeedFetcher $fetcher,
        private readonly FeedParser $parser,
        private readonly ContentConverter $converter,
        private readonly PublisherRegistry $publishers,
        private readonly Dispatcher $events,
        private readonly SettingsRepositoryInterface $settings,
        private readonly TranslatorInterface $translator,
        private readonly FeedSchedule $schedule,
        private readonly FeedLogger $log,
        private readonly FeedAuthor $author,
        private readonly PublishingContext $publishing,
    ) {
    }

    /**
     * @param bool $force ignore the cached ETag / Last-Modified (always download)
     * @param HasMany<FeedItem, Feed>|null $retry failed items to import again: forgotten once the feed is read, kept if it cannot be
     */
    public function process(Feed $feed, bool $force = false, ?HasMany $retry = null): FeedRunResult
    {
        $result = new FeedRunResult();

        try {
            // Before reading the feed: items stay unread and are picked up once fixed.
            // A manual feed only stores its items: its publisher is checked when they are published.
            $actor = $this->prepare($feed, $feed->auto_publish);

            // Deferred items whose time has come: their content is not stored, so the feed must be read again (no 304).
            $due = $feed->auto_publish
                ? $feed->currentItems()->where('status', FeedItem::STATUS_PENDING)->where('publish_after', '<=', Carbon::now())->get()->keyBy('guid_hash')
                : null;
            $force = $force || $due?->isNotEmpty();

            $fetched = $this->fetcher->fetch($feed->url, $force ? null : $feed->etag, $force ? null : $feed->last_modified);

            if ($fetched->isNotModified()) {
                $result->notModified = true;
                $this->recordSuccess($feed);

                return $result;
            }

            $items = $this->parser->parse((string) $fetched->body, $feed->url);

            $firstRun = ! $feed->items()->exists();
            $retry?->delete(); // after $firstRun: a feed whose items all failed is not a new one
            $new = $this->newItems($feed, $items);
            $this->updateGoneItems($feed, $items);

            if ($firstRun) {
                $new = $this->skipOldItems($feed, $new);
            }

            $max = (int) $this->settings->get('walsgit-feeder.max_items_per_run', self::DEFAULT_MAX_ITEMS_PER_RUN);
            // The limit spares publishing work: manual feeds only store their items.
            $max = ! $feed->auto_publish ? PHP_INT_MAX : ($max > 0 ? $max : self::DEFAULT_MAX_ITEMS_PER_RUN);

            // Due deferred items go first, and count in the limit: those left over stay due for the next run.
            foreach ($due?->isNotEmpty() ? $this->oldestFirst($items) : [] as $item) {
                $feedItem = $due->pull($item->guidHash);

                if ($feedItem !== null && $max > 0) {
                    $max--;

                    if ($this->passesFilters($feed, $feedItem, $item, $result) && $this->scheduled($feed, $feedItem, $item, $result)) {
                        $this->publish($feed, $feedItem, $item, $actor, $result);
                    }
                }
            }

            $result->remaining = max(0, count($new) - $max);

            foreach (array_slice($new, 0, $max) as $item) {
                $this->processItem($feed, $item, $result, $actor);
            }

            $this->reportChangedItems($feed, $items, $actor, $result);

            // With items left over, keep the old validators: a 304 next time would hide them.
            if ($result->remaining === 0) {
                $feed->etag = $fetched->etag;
                $feed->last_modified = $fetched->lastModified;
            }

            $this->recordSuccess($feed, $result->remaining > 0);
        } catch (Throwable $e) {
            $result->error = ErrorMessage::from($e);
            $feed->discardChanges(); // an unsaved value may be what the database refused
            $this->recordError($feed, $result->error);
        }

        return $result;
    }

    /**
     * The author to publish as, once the feed is known to be publishable.
     *
     * @throws Throwable when it is not: the feed must not be read
     */
    private function prepare(Feed $feed, bool $check): User
    {
        $publisher = $this->publishers->get($feed->publisher)
            ?? throw new FeedRunException("Unknown publisher \"$feed->publisher\" (is the extension that provides it enabled?)");
        $actor = $this->author->for($feed)
            ?? throw new FeedRunException('No author: the feed has none and no default author was found.');

        if ($check && $publisher instanceof ChecksFeed) {
            $publisher->check($feed, $actor);
        }

        return $actor;
    }

    /**
     * Items not imported yet for this feed, oldest first so discussions keep the feed's order.
     *
     * @param list<FeedItemData> $items
     *
     * @return list<FeedItemData>
     */
    private function newItems(Feed $feed, array $items): array
    {
        $known = FeedItem::query()
            ->where('feed_id', $feed->id)
            ->whereIn('guid_hash', array_map(fn (FeedItemData $item) => $item->guidHash, $items))
            ->pluck('guid_hash')
            ->all();

        $new = [];

        foreach ($items as $item) {
            if (! in_array($item->guidHash, $known, true) && ! isset($new[$item->guidHash])) {
                $new[$item->guidHash] = $item;
            }
        }

        return $this->oldestFirst(array_values($new));
    }

    /**
     * Hides the unpublished items no longer in the feed (they cannot be published: their content is
     * not stored), and shows again those that came back.
     *
     * @param list<FeedItemData> $items
     */
    private function updateGoneItems(Feed $feed, array $items): void
    {
        if ($items === []) {
            return; // more likely a glitch of the source than a feed emptied on purpose
        }

        $hashes = array_map(fn (FeedItemData $item) => $item->guidHash, $items);

        $feed->items()->whereNotNull('gone_at')->whereIn('guid_hash', $hashes)->update(['gone_at' => null]);
        $feed->currentItems()
            ->whereIn('status', [FeedItem::STATUS_PENDING, FeedItem::STATUS_SKIPPED, FeedItem::STATUS_FAILED])
            ->whereNotIn('guid_hash', $hashes)
            ->update(['gone_at' => Carbon::now()]);
    }

    /**
     * @param list<FeedItemData> $items as listed by the feed
     *
     * @return list<FeedItemData>
     */
    private function oldestFirst(array $items): array
    {
        // Feeds list the newest first: reverse, then sort by date (stable sort, undated items keep that order).
        $items = array_reverse($items);
        $date = fn (FeedItemData $item) => ($item->publishedAt ?? $item->updatedAt)?->getTimestamp() ?? 0;
        usort($items, fn (FeedItemData $a, FeedItemData $b) => $date($a) <=> $date($b));

        return $items;
    }

    /**
     * First run only: keeps the newest `first_run_max_items`, and for an automatic feed at most
     * `initial_items` of them (none when it publishes future items only). The others are stored as
     * `skipped`: left out of the table, the next run would take them for new items.
     *
     * shortcut: "first run" = no item stored yet, so a feed empty at its first run treats its first items as old; add a flag on the feed if that matters.
     *
     * @param list<FeedItemData> $new oldest first
     *
     * @return list<FeedItemData> the items to import
     */
    private function skipOldItems(Feed $feed, array $new): array
    {
        $cap = (int) $this->settings->get('walsgit-feeder.first_run_max_items', self::DEFAULT_FIRST_RUN_MAX_ITEMS);
        $keep = $cap > 0 ? $cap : self::DEFAULT_FIRST_RUN_MAX_ITEMS;

        // Manual feeds keep them all pending: the admin chooses what to publish.
        if ($feed->auto_publish) {
            $keep = $feed->future_items_only ? 0 : min($keep, max(0, $feed->initial_items));
        }

        $skipped = array_slice($new, 0, max(0, count($new) - $keep));

        foreach ($skipped as $item) {
            $this->store($feed, $item, null, FeedItem::STATUS_SKIPPED);
        }

        return array_slice($new, count($skipped));
    }

    private function processItem(Feed $feed, FeedItemData $item, FeedRunResult $result, User $actor): void
    {
        $feedItem = null;

        try {
            $this->events->dispatch(new FeedItemFetched($feed, $item));

            $filtering = new FeedItemFiltering($feed, $item);
            $this->events->dispatch($filtering);

            $feedItem = $this->store($feed, $item, $filtering->getReason());

            if ($feedItem === null) {
                return; // imported meanwhile by another run
            }

            if ($filtering->isCancelled()) {
                $result->filtered++;

                return;
            }
        } catch (Throwable $e) {
            $this->fail($feed, $item, $feedItem, $e, $result);

            return;
        }

        if (! $feed->auto_publish) {
            $result->pending++; // waits for an admin: see publishPending()

            return;
        }

        if ($this->scheduled($feed, $feedItem, $item, $result)) {
            $this->publish($feed, $feedItem, $item, $actor, $result);
        }
    }

    /**
     * Fires FeedItemChanged for the published items whose content is not the one last seen, unless
     * the filters refuse the new content (the item stays published, with what was published).
     *
     * @param list<FeedItemData> $items as listed by the feed
     */
    private function reportChangedItems(Feed $feed, array $items, User $actor, FeedRunResult $result): void
    {
        $published = $feed->items()
            ->where('status', FeedItem::STATUS_PUBLISHED)
            ->whereIn('guid_hash', array_map(fn (FeedItemData $item) => $item->guidHash, $items))
            ->get()
            ->keyBy('guid_hash');

        foreach ($items as $item) {
            // pull(): when a feed lists a guid twice, only the first one counts, as in newItems().
            $feedItem = $published->pull($item->guidHash);

            if ($feedItem === null || $feedItem->content_hash === $item->contentHash) {
                continue;
            }

            try {
                // Saved first, and only over the hash read above: one change is reported once, even with
                // two runs at the same time or a listener that throws.
                $claimed = FeedItem::query()
                    ->whereKey($feedItem->id)
                    ->where('content_hash', $feedItem->content_hash)
                    ->update(['content_hash' => $item->contentHash]);

                if ($claimed === 0) {
                    continue;
                }

                $feedItem->content_hash = $item->contentHash;
                $feedItem->syncOriginalAttribute('content_hash');

                $filtering = new FeedItemFiltering($feed, $item);
                $this->events->dispatch($filtering);

                if ($filtering->isCancelled()) {
                    continue;
                }

                $this->events->dispatch(new FeedItemChanged($feed, $feedItem, $item, function () use ($feed, $feedItem, $item, $actor) {
                    $payload = $this->payload($feed, $item, $actor, $feed->use_item_date);
                    $this->events->dispatch(new BeforePublish($feed, $feedItem, $item, $payload, isUpdate: true));

                    return $payload;
                }));
            } catch (Throwable $e) {
                $this->fail($feed, $item, $feedItem, $e, $result);
            }
        }
    }

    /**
     * Automatic publishing: extensions may defer the item (FeedItemScheduling). A deferred item stays
     * pending with its `publish_after` date, and is published by the first run after it.
     *
     * @return bool true to publish it now
     */
    private function scheduled(Feed $feed, FeedItem $feedItem, FeedItemData $item, FeedRunResult $result): bool
    {
        try {
            $scheduling = new FeedItemScheduling($feed, $feedItem, $item, $result->scheduled);
            $this->events->dispatch($scheduling);
            $until = $scheduling->deferredUntil();

            if ($until === null) {
                $result->scheduled++;

                return true;
            }

            // In the app's timezone: the database stores dates as written.
            $feedItem->publish_after = Carbon::instance($until)->setTimezone(Carbon::now()->getTimezone());
            $feedItem->save();
            $result->deferred++;
        } catch (Throwable $e) {
            $this->fail($feed, $item, $feedItem, $e, $result);
        }

        return false;
    }

    /**
     * Manual publishing: reads the feed again and publishes its pending items, or only $itemId
     * (pending or skipped), after filtering them again. Items no longer in the feed are counted as
     * `gone` and hidden.
     *
     * @param bool $useItemDate date the discussions with the item's date instead of now
     */
    public function publishPending(Feed $feed, ?int $itemId = null, bool $useItemDate = false): FeedRunResult
    {
        $result = new FeedRunResult();

        $pending = $feed->currentItems()
            ->when(
                $itemId !== null,
                fn ($query) => $query->whereKey($itemId)->whereIn('status', [FeedItem::STATUS_PENDING, FeedItem::STATUS_SKIPPED]),
                fn ($query) => $query->where('status', FeedItem::STATUS_PENDING)
            )
            ->get()
            ->keyBy('guid_hash');

        if ($pending->isEmpty()) {
            return $result;
        }

        try {
            $actor = $this->prepare($feed, true);
            $items = $this->parser->parse((string) $this->fetcher->fetch($feed->url)->body, $feed->url);
        } catch (Throwable $e) {
            $result->error = ErrorMessage::from($e);

            return $result;
        }

        foreach ($this->oldestFirst($items) as $item) {
            $feedItem = $pending->pull($item->guidHash);

            if ($feedItem !== null && $this->passesFilters($feed, $feedItem, $item, $result)) {
                $this->publish($feed, $feedItem, $item, $actor, $result, $useItemDate);
            }
        }

        $result->gone = $pending->count();
        $this->updateGoneItems($feed, $items);

        return $result;
    }

    /**
     * Manual publishing: the item may have changed since it was fetched, so it is filtered again
     * with its current content. A cancelled item is stored as filtered (with the reason).
     */
    private function passesFilters(Feed $feed, FeedItem $feedItem, FeedItemData $item, FeedRunResult $result): bool
    {
        try {
            $filtering = new FeedItemFiltering($feed, $item);
            $this->events->dispatch($filtering);

            if (! $filtering->isCancelled()) {
                return true;
            }

            $feedItem->status = FeedItem::STATUS_FILTERED;
            $feedItem->error = mb_substr((string) $filtering->getReason(), 0, 2000);
            $feedItem->save();
            $result->filtered++;
        } catch (Throwable $e) {
            $this->fail($feed, $item, $feedItem, $e, $result);
        }

        return false;
    }

    /**
     * Builds the payload and publishes a stored item, then marks it published (or failed).
     */
    private function publish(Feed $feed, FeedItem $feedItem, FeedItemData $item, User $actor, FeedRunResult $result, ?bool $useItemDate = null): void
    {
        try {
            $payload = $this->payload($feed, $item, $actor, $useItemDate ?? $feed->use_item_date);
            $this->events->dispatch(new BeforePublish($feed, $feedItem, $item, $payload));

            $publisher = $this->publishers->get($feed->publisher);

            if ($publisher === null) {
                throw new FeedRunException("Unknown publisher \"$feed->publisher\"");
            }

            $published = $this->publishing->run($feed, $feedItem, fn () => $publisher->publish($feed, $feedItem, $payload));

            $feedItem->status = FeedItem::STATUS_PUBLISHED;
            $feedItem->discussion_id = $published->discussionId;
            $feedItem->post_id = $published->postId;
            $feedItem->content_hash = $item->contentHash; // may have changed since the item was stored
            $feedItem->error = null;
            $feedItem->save();
            $result->published++;

            if ($published->error !== null) {
                $this->fail($feed, $item, $feedItem, $published->error, $result); // counted and logged: the item stays published
            }

            $this->events->dispatch(new ItemPublished($feed, $feedItem, $published));
        } catch (Throwable $e) {
            $this->fail($feed, $item, $feedItem, $e, $result);
        }
    }

    private function fail(Feed $feed, FeedItemData $item, ?FeedItem $feedItem, Throwable $e, FeedRunResult $result): void
    {
        $result->failed++;
        $this->log->itemFailed($feed, $item, ErrorMessage::from($e));

        try {
            // A listener may throw before the row exists: store it as failed too.
            $feedItem ??= $this->store($feed, $item, null);

            if ($feedItem !== null && $feedItem->status !== FeedItem::STATUS_PUBLISHED) {
                $feedItem->status = FeedItem::STATUS_FAILED;
                $feedItem->error = mb_substr(ErrorMessage::from($e), 0, 2000);
                $feedItem->save();
            }
        } catch (Throwable) {
            // The database refuses the row: the item will simply be read again next run.
        }
    }

    /**
     * Stores the item row. The unique index is the duplicate guarantee: a violation means
     * another run imported it first.
     */
    private function store(Feed $feed, FeedItemData $item, ?string $filterReason, ?string $status = null): ?FeedItem
    {
        $feedItem = new FeedItem();
        $feedItem->feed_id = $feed->id;
        $feedItem->guid = $item->guid;
        $feedItem->guid_hash = $item->guidHash;
        $feedItem->url = $item->url;
        $feedItem->title = $item->title !== '' ? $item->title : null;
        $feedItem->content_hash = $item->contentHash;
        $feedItem->source_published_at = $item->publishedAt !== null ? Carbon::instance($item->publishedAt) : null;

        if ($status !== null) {
            $feedItem->status = $status;
        }

        if ($filterReason !== null) {
            $feedItem->status = FeedItem::STATUS_FILTERED;
            $feedItem->error = mb_substr($filterReason, 0, 2000);
        }

        try {
            $feedItem->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $feedItem;
    }

    private function payload(Feed $feed, FeedItemData $item, User $actor, bool $useItemDate): PublishPayload
    {
        $title = $item->title !== '' ? $item->title : $this->translator->trans('walsgit-feeder.lib.untitled');

        if (mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            $title = rtrim(mb_substr($title, 0, self::TITLE_MAX_LENGTH - 1)).'…';
        }

        $html = $item->contentHtml ?? $item->summaryHtml ?? '';

        if ($feed->full_content) {
            $body = $this->converter->toMarkdown($html, $item->url ?? $feed->url);
        } else {
            $length = (int) $this->settings->get('walsgit-feeder.excerpt_length', self::DEFAULT_EXCERPT_LENGTH);
            // Prefer the feed's own summary for an excerpt: it is what the author chose to show.
            $body = $this->converter->excerpt($item->summaryHtml ?? $html, $length > 0 ? $length : self::DEFAULT_EXCERPT_LENGTH);
        }

        // The item's image on top, unless the full content already shows it (linked to the source site, not copied).
        if ($item->imageUrl !== null && ! str_contains($body, $item->imageUrl)) {
            $image = $this->converter->image($title, $item->imageUrl);
            $body = $image !== null ? trim($image."\n\n".$body) : $body;
        }

        $link = $this->converter->link($item->title !== '' ? $item->title : (string) $item->url, $item->url);

        if ($link !== null) {
            $body = trim($body."\n\n".$this->translator->trans('walsgit-feeder.lib.source_link', ['link' => $link]));
        }

        return new PublishPayload(
            title: $title,
            content: $body !== '' ? $body : $title,
            tagIds: array_values(array_map('intval', $feed->tag_ids ?? [])),
            actor: $actor,
            date: $useItemDate ? $this->itemDate($item) : null,
        );
    }

    /**
     * The item's own date, or null (= now) when it has none or claims to be in the future.
     */
    private function itemDate(FeedItemData $item): ?DateTimeImmutable
    {
        $date = $item->publishedAt ?? $item->updatedAt;

        return $date !== null && $date->getTimestamp() <= time() ? $date : null;
    }

    private function recordSuccess(Feed $feed, bool $hasRemaining = false): void
    {
        $feed->last_error = null;
        $feed->error_count = 0;
        $this->recordRun($feed, $hasRemaining);
    }

    private function recordError(Feed $feed, string $error): void
    {
        $feed->last_error = mb_substr($error, 0, 2000);
        $feed->error_count++;

        $disableAfter = (int) $this->settings->get('walsgit-feeder.disable_after_errors', self::DEFAULT_DISABLE_AFTER_ERRORS);

        if ($disableAfter > 0 && $feed->error_count >= $disableAfter) {
            $feed->is_enabled = false;
        }

        $feed->last_fetched_at = Carbon::now();
        $feed->next_fetch_at = Carbon::now()->addMinutes($this->schedule->delayAfterErrorsMinutes($feed));
        $feed->save();

        $this->log->runFailed($feed, $error);
    }

    /**
     * Saves the run time and plans the next one (soon if items were left over, or when a deferred item is due).
     */
    private function recordRun(Feed $feed, bool $soon = false): void
    {
        $next = Carbon::now()->addMinutes($soon ? FeedSchedule::MIN_INTERVAL_MINUTES : $this->schedule->intervalMinutes($feed));
        $deferred = $feed->auto_publish ? $feed->currentItems()->where('status', FeedItem::STATUS_PENDING)->min('publish_after') : null;

        $feed->last_fetched_at = Carbon::now();
        $feed->next_fetch_at = $deferred !== null ? $next->min(Carbon::parse($deferred)) : $next;
        $feed->save();
    }
}