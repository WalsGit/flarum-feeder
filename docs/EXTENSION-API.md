# Feeder extension API

Status: **partly stable**. The `stable` parts follow the versioning rules below. The `draft` parts may still change in any release. Every change is made here first.

`walsgit/flarum-feeder` exposes a small public contract so other extensions can filter, transform and publish feed items without patching it. Anything not listed here is internal and may change at any time.

Namespace prefix below: `Walsgit\Feeder`.

## Versioning rules

- Additive changes (new event, new optional property, new extender method) are allowed in minor versions.
- Renaming or removing a hook, changing a signature, or changing when a hook fires is a **breaking change**: major version, changelog entry, and an update of this file in the same commit.
- Each part below lists its stability: `draft`, `stable` or `planned`. It applies to the whole section unless a line says otherwise.
- A `draft` type in a `stable` signature (such as `FeedItem` in `Publisher::publish()`) does not make that signature draft: it keeps receiving that type, only the type's own members may change.
- When a `draft` section also mentions a `stable` hook (such as `ChecksFeed` in the pipeline), the hook's own section applies.

## Processing pipeline (draft)

For each feed run:

```
ChecksFeed::check()            (automatic feeds, if the publisher implements it)
  → fetch (conditional GET) → parse → normalize to FeedItemData
  → skip known guid_hash
  → hide the unpublished items no longer in the feed, show again those that came back (gone_at)
  → first run only: keep the newest first_run_max_items (automatic feeds: at most initial_items of them); store the older ones as skipped (no events)
  → FeedItemFetched
  → FeedItemFiltering          (cancellable)
  → store feed item (status pending, or filtered if cancelled)
  → manual feed (auto_publish off): stop here, the item stays pending
  → FeedItemScheduling         (deferrable: the item stays pending until its date)
  → build PublishPayload
  → BeforePublish              (mutable payload)
  → Publisher::publish()        (inside PublishingContext)
  → store result (status published, or failed)
  → ItemPublished
  → once all the items are done: for each published item whose content changed: FeedItemFiltering, then FeedItemChanged unless cancelled
```

Only the first 500 entries of the document are read, at every run (feeds list the newest first): the others never reach the pipeline. A document that still holds more than 30,000 XML elements is refused (run error).

A feed's first run is the one with no item stored yet. Only its newest `walsgit-feeder.first_run_max_items` entries (default `50`) are kept. Of these, an automatic feed publishes none when `future_items_only` is on (the default), else only the newest `initial_items`. All the others are stored with status `skipped` and never reach the events, so later runs do not take them for new items.

A feed with `auto_publish` off (manual publishing) stores its new items as `pending` and goes no further. An admin later publishes them (`publish-pending`, see the admin API): the feed is read again, and each pending item still in it goes through the rest of the pipeline, from `build PublishPayload`, inside that admin request. `FeedItemFiltering` is dispatched again first, with the item's current content (the source may have changed it since): a cancelled item is stored as `filtered` and not published. `FeedItemFetched` is not dispatched again. A manual feed's first run stores the items it keeps as `pending` (`future_items_only` and `initial_items` do not apply). The admin picks the date for each publication (now, or the item's date), whatever `use_item_date` says. An admin may also skip a pending item (status `skipped`), and still publish a skipped item later.

An automatic feed may defer an item (`FeedItemScheduling`, see below): it stays `pending` with a `publish_after` date. The first run of the feed after that date reads the feed again (without `ETag` / `Last-Modified`, so never a 304) and takes the item through the pipeline again, before the new items: `FeedItemFiltering` (with its current content), `FeedItemScheduling` (it may be deferred again), then `BeforePublish` with a new payload, `Publisher::publish()` and `ItemPublished`. `FeedItemFetched` is not dispatched again. A feed is run at its earliest `publish_after` when that comes before its next planned run, so a deferred item is published within 5 minutes of its date (the scheduler's pace), unless the run fails (the backoff applies) or the feed is disabled. A deferred item that left the feed is hidden (`gone_at`) and not published. If it comes back, the run that sees it shows it again, and the following one (within 5 minutes) publishes it once its date has come.

Item content is not stored, so an unpublished item that left the feed cannot be published. Each time the feed is read (a run, or `publish-pending`), its `pending`, `skipped` and `failed` items no longer in it get a `gone_at` date: the admin API leaves them out of its counts, lists and actions. Their row and status are kept; `gone_at` goes back to `null` if they come back, so they are never imported as new items. Nothing is hidden when the feed could not be read, did not change (304) or holds no item. `published` and `filtered` items are never hidden.

Listeners run synchronously inside the feed run. A listener that throws marks the **item** as failed (error stored), unless it is already published: it then stays `published`. It never stops the other items or feeds. Any other unexpected error ends the run and is recorded on the feed. Keep listeners fast and side-effect free until `ItemPublished`.

## Data objects

### `Data\FeedItemData` (immutable, stable)

Normalized feed entry, independent of the parsing library.

| Property | Type | Notes |
|---|---|---|
| `guid` | `string` | Item guid, or normalized URL when the feed has none. |
| `guidHash` | `string` | sha256 of `guid`, 64 chars. |
| `url` | `?string` | Link to the source (`http`/`https` only). |
| `title` | `string` | Plain text, trimmed, length-capped. |
| `author` | `?string` | Plain text. |
| `contentHtml` | `?string` | Raw HTML from the feed. **Untrusted**: never output it as is. |
| `summaryHtml` | `?string` | Raw summary/description HTML. Untrusted. |
| `imageUrl` | `?string` | An image enclosure, else Media RSS (`media:content` image, `media:thumbnail`), else the first image of the content or summary. Absolute http/https URL, or `null`. |
| `categories` | `string[]` | Feed categories. |
| `publishedAt` | `?DateTimeImmutable` | |
| `updatedAt` | `?DateTimeImmutable` | |
| `contentHash` | `string` | sha256 of the title, the content and the summary, for update detection (`FeedItemChanged`). The image, media, link, categories and dates do not count. |
| `media` | `FeedItemMedia[]` | Every image, video, sound or other file found in the item (see below). Empty when there is none. |

### `Data\FeedItemMedia` (immutable, stable)

One media of a feed item. For example, to know whether an item has a video, look for `kind === FeedItemMedia::KIND_VIDEO` in `$item->media`.

| Property | Type | Notes |
|---|---|---|
| `url` | `string` | Absolute `http`/`https` URL. **Untrusted**: it comes from the feed and is never fetched nor checked. |
| `mimeType` | `?string` | Type announced by the feed, lowercase and without parameters, or `null`. It may be wrong (YouTube announces its videos as `application/x-shockwave-flash`): rely on `kind`. |
| `kind` | `string` | `FeedItemMedia::KIND_IMAGE` (`image`), `KIND_VIDEO` (`video`), `KIND_AUDIO` (`audio`) or `KIND_FILE` (`file`: anything else, or unknown). |

- Sources, in this order: all the RSS and Atom enclosures; Media RSS `media:content`, then `media:thumbnail`, in a `media:group` or not; then the `img`, `video` (with its `poster`) and `audio` tags of the content and of the summary, with their `source` tags.
- `kind` comes from the tag, else the `medium` attribute, else the MIME type, else the file extension. A thumbnail or a `poster` is always an `image`: alone, it does not make the item a video.
- The URL of a `video` may be a player page instead of a file: a `media:content` without URL gives the one of its `media:player` (Vimeo), and the iframes of YouTube, Vimeo and Dailymotion players count as videos. All other iframes are ignored.
- Duplicates (same URL, fragment aside) are removed, and at most 10 media of each `kind` are kept (a later one can be missed when an item holds more than 50 URLs of a kind). The same image in several sizes has several URLs, so several entries.
- `imageUrl` is chosen separately: do not expect it to be in `media`.
- Media are not stored: they are only available where a `FeedItemData` is.

### `Data\PublishPayload` (mutable, stable; `meta` is draft)

What a publisher will publish. Built by the free extension from the feed and the item (the item's image on top, linked from the source site and skipped when the full content already shows it; then an excerpt of the summary, or the full content when the feed's `full_content` is on; then a link to the source), then passed to `BeforePublish`.

| Property | Type | Notes |
|---|---|---|
| `title` | `string` | Discussion title. |
| `content` | `string` | **Markdown**, already sanitized. If you set it from feed HTML, run it through `Content\ContentConverter` first. Exception: when the item has no text, no image and no link, `content` is equal to `title`, which is plain text. A publisher must then escape it (`ContentConverter::escapeMarkdown()`), as `DiscussionPublisher` does: a `@name` in it could notify a member. |
| `tagIds` | `int[]` | From the feed. Ignored when `flarum/tags` is disabled. |
| `actor` | `User` | The feed's author, or the default author when the feed has none (`Pipeline\FeedAuthor`). Permission checks run as this user. |
| `meta` | `array` | Free-form, namespaced keys (`pro.*`), for data passed between listeners and the publisher. Not persisted. |
| `date` | `?DateTimeInterface` | Date given to what is published; `null` = the time it is published. Set to the item's date (`publishedAt`, else `updatedAt`) when the feed's `use_item_date` is on and that date is not in the future. `DiscussionPublisher` applies it to the discussion (`created_at`, `last_posted_at`) and its first post after creating them through the API. |

An extension may build one itself, for example to call `DiscussionPublisher`. Use named arguments:

```php
new PublishPayload(
    title: $title,
    content: $markdown,
    tagIds: [1, 2],
    actor: $user,
    meta: [],   // optional
    date: null, // optional
);
```

## Content conversion

### `Content\ContentConverter` (stable)

Use it whenever you turn feed HTML into post content. Dangerous elements (`script`, `style`, `iframe`, forms, media embeds...) are removed with their content, every attribute except `href`, `src`, `alt`, `title` is dropped, and only `http`/`https` links and images are kept (relative ones resolved against the base URL).

- `toMarkdown(string $html, ?string $baseUrl = null): string`: sanitized Markdown, at most `ContentConverter::MAX_MARKDOWN_LENGTH` (50,000) characters plus a final `…` when cut. Stable: the signature and these guarantees (only the elements and links above, `@` escaped so no member is mentioned). Not stable: the exact Markdown text, which may change with escaping fixes or a new version of the conversion library. Compare rendered output, not strings.
- `toPlainText(string $html): string`: one line of plain text.
- `excerpt(string $html, int $length): string`: plain text cut at a word boundary (a final `…` when cut), escaped for Markdown. `http(s)` addresses in it become links, so the Markdown can be longer than `$length`.
- `escapeMarkdown(string $text): string`: plain text that renders as written, `@` escaped.
- `url(?string $url): ?string`: the address checked and encoded for a Markdown link or image, or `null` when it is not usable (not `http`/`https`, empty, relative, invalid host name). Accented host names are written in their `xn--` form; spaces and parentheses are percent-encoded. It is **not** escaped as text: use it only as a link or image destination, never in the text itself (an `@` in it could mention a member).
- `link(string $text, ?string $url): ?string`: exactly `'['.escapeMarkdown($text).']('.url($url).')'`, or `null` when `url($url)` is `null`.
- `image(string $alt, ?string $url): ?string`: exactly `'!'.link($alt, $url)`, or `null` when `url($url)` is `null`.

Public members not listed here (`neutralizeMentions()`, `MAX_HTML_BYTES`) are internal.

## Models

Events and publishers receive these Eloquent models. Read them freely; write only through the documented helpers (for example `setSetting()`), never add columns to their tables.

### `Feed` (stable; its relations, except `user` and `items()`, are draft)

Table `walsgit_feeder_feeds`. Main attributes: `url`, `title`, `user_id` (the author, `user` relation; `null` = the default author), `tag_ids` (`int[]`), `publisher`, `is_enabled`, `full_content` (`false` = excerpt + source link), `use_item_date` (`false` = discussions dated when created), `future_items_only` and `initial_items` (first run, see the pipeline), `auto_publish` (`false` = manual publishing, see the pipeline), `interval_minutes` (`null` = global default), `settings` (see below). Relations `items()` (all of them), `currentItems()` (without the hidden ones, see `gone_at`) and `createdDiscussions()` (the discussions whose first post is an item's post; one row per item, so use distinct IDs: `$feed->createdDiscussions()->distinct()->pluck('discussions.id')`).

- `setting(string $key, mixed $default = null): mixed` reads a namespaced setting with dot notation.
- `setSetting(string $key, mixed $value): static` writes one; call `save()` to persist (not in a `FeedSaving` listener: the feed is saved right after it).

A publisher may change and save the feed it receives during a run, for example to remember a discussion it created:

```php
$feed->refresh(); // an admin may have changed the feed since the run started
$feed->setSetting('pro.target_discussion_id', $id);
$feed->save();
```

- Call `refresh()` first: `setSetting()` rewrites the whole `settings` column, so an older copy would undo the admin's changes.
- Save at once: unsaved changes may be lost at the end of the run.
- Leave the columns the run manages alone (`etag`, `last_modified`, `last_fetched_at`, `next_fetch_at`, `last_error`, `error_count`).
- `FeedSaving` is not fired and the settings are not validated.

### `Pipeline\FeedAuthor` (stable: `for()` only)

`for(Feed $feed): ?User` returns the user a feed publishes as: its author, else the default author, else the main admin. `null` when there is none at all. Get the service from the container (constructor injection).

### `Pipeline\FeedSchedule` (stable: `intervalMinutes()` only)

`intervalMinutes(Feed $feed): int` returns the feed's fetch interval in minutes: its `interval_minutes`, else the `walsgit-feeder.default_interval_minutes` setting; a value of 0 or less means 60, and the result is never less than 5 (the scheduler's pace). Get the service from the container (constructor injection).

### `FeedItem` (draft; `status` and its `STATUS_*` constants, `guid_hash`, `discussion_id`, `post_id` and their relations `discussion` and `post` are stable)

Table `walsgit_feeder_items`, one row per imported entry. Main attributes: `feed_id` (`feed` relation), `guid`, `guid_hash`, `url`, `title`, `status`, `discussion_id` / `post_id` (`discussion` / `post` relations), `content_hash` (the `contentHash` last seen: when imported, then when published, then at each change seen while published, even one refused by a filter), `error`, `source_published_at`, `gone_at` (set while an unpublished item is no longer in the feed, see the pipeline), `publish_after` (set when an extension deferred it, see `FeedItemScheduling`; kept after the publication), `created_at`.

- `status` is one of these constants (use them, not their values):
  - `FeedItem::STATUS_PENDING`: stored, not published yet (being published, waiting for an admin, or deferred).
  - `FeedItem::STATUS_PUBLISHED`: published. It stays so when its source changes, or when its discussion or post is deleted.
  - `FeedItem::STATUS_FILTERED`: refused by `FeedItemFiltering`, the reason is in `error`.
  - `FeedItem::STATUS_FAILED`: its import or publication failed, the message is in `error`.
  - `FeedItem::STATUS_SKIPPED`: left out at the feed's first run, or skipped by an admin while pending. An admin can still publish it: it stays `skipped` until then.
- `discussion_id` / `post_id` are what the publisher returned (see `PublishResult`). They are `null` before the publication, when the publisher returned none, and once the discussion or the post is deleted for good. On SQLite, a deleted one leaves its ID there: check the `discussion` / `post` relation, which is `null` on every database.
- A unique index on `(feed_id, guid_hash)` guarantees an entry is imported at most once per feed.

## Events

All in `Walsgit\Feeder\Event`. Listen with Flarum's `Extend\Event`:

```php
(new Extend\Event())->listen(\Walsgit\Feeder\Event\FeedItemFiltering::class, MyFilter::class),
```

### `FeedItemFetched` (draft)

Fired once per **new** item (not already imported), before filtering. Informational: for statistics or logging.

- `Feed $feed`
- `FeedItemData $item`

### `FeedItemFiltering` (stable, cancellable)

Decide whether the item is imported.

- `Feed $feed`
- `FeedItemData $item`
- `cancel(string $reason): void`: the item is stored with status `filtered` and the reason, so it is never fetched again.
- `isCancelled(): bool`, `getReason(): ?string`

Several listeners may run; the first `cancel()` wins and later listeners still see `isCancelled()`.

For a manual feed it fires twice for a published item: when the item is fetched, then again when an admin publishes it (with the content read at that moment). Listeners must give the same answer for the same content.

It also fires when the source changes an item already **published**, before `FeedItemChanged`, with the new content. `cancel()` then only prevents `FeedItemChanged`: the item stays `published`, the reason is not stored and nothing changes on the forum. A listener that lets every stored item through (to respect an admin's choice, for example) must still check the published ones, or it lets refused content reach the forum through an update.

The item row is stored right after this event, so an item that fails later is never fetched again either (status `failed`, with its error).

### `FeedItemScheduling` (stable, deferrable)

Decide when an item of an **automatic** feed is published: now, or later. For rate limits, quiet hours, embargoes...

- `Feed $feed`
- `FeedItem $feedItem` (stored row, status `pending`)
- `FeedItemData $item`
- `int $runCount`: how many items this run already let through to publication (not deferred) before this one.
- `defer(DateTimeInterface $until): void`: the item is not published now. It stays `pending` with `publish_after = $until`, and the first run after that date publishes it (see the pipeline). A date that is not in the future is ignored.
- `deferredUntil(): ?DateTimeImmutable`: the date chosen so far, `null` = published now.

Several listeners may defer the item: the latest date wins.

When:

- for each new item of an automatic feed, once stored (after `FeedItemFiltering`);
- again for a deferred item when its date has come, so it can be deferred again. Recognize it with `$feedItem->publish_after !== null`, and do not defer it forever.

It is **not** fired for manual publishing: a manual feed's runs only store items. An admin can publish a deferred item at once (`publish-pending`, the admin's choice wins) or skip it (`skip-pending`).

Guarantees:

- Fired only during a run of an automatic feed (scheduler, `feeder:fetch`, queued job, admin `fetch` / `retry-failed`). Never for a manual feed, and never by `publish-pending`, which publishes at once, deferred items included.
- When deferred items are due (`publish_after` passed), the run reads the feed again without `ETag` / `Last-Modified`, so it is never a 304.
- Due items are offered before the new items of the run and share its item limit (`max_items_per_run`). Due items left over stay due, and the feed runs again at the next scheduler tick.
- `runCount` starts at 0 for each run and counts every item let through so far, due items included.
- After a successful run, `next_fetch_at` is the end of the feed's interval or the earliest `publish_after` of its pending items that are not hidden, whichever comes first. A deferred item is therefore published within 5 minutes of its date. A failed run applies the backoff instead, and a disabled feed never runs.
- A deferred item that left the feed is hidden (`gone_at`) and not published until it comes back.

A listener that throws marks the item as `failed`. If the feed is switched to manual publishing, its deferred items become ordinary pending items.

Example: at most one item every 30 minutes for the feeds whose `acme.spacing` setting is on. The next free slot is kept in the feed's settings (see `Feed` for saving a feed during a run):

```php
use Carbon\Carbon;
use Walsgit\Feeder\Event\FeedItemScheduling;

class SpreadPublications
{
    public function handle(FeedItemScheduling $event): void
    {
        if (! $event->feed->setting('acme.spacing') || $event->feedItem->publish_after !== null) {
            return; // not limited, or deferred before: its slot is already reserved
        }

        $feed = $event->feed->refresh();
        $slot = Carbon::parse($feed->setting('acme.next_slot', 'now'))->max(Carbon::now());

        if ($slot->isFuture()) {
            $event->defer($slot);
        }

        $feed->setSetting('acme.next_slot', $slot->addMinutes(30)->toIso8601String());
        $feed->save();
    }
}
```

At most N items per run of a feed: `if ($event->runCount >= N) $event->defer(Carbon::now()->addMinutes($this->schedule->intervalMinutes($event->feed)));`, with `Pipeline\FeedSchedule` injected as `$schedule`. Due items are offered first at the next run, so they take the N places before the new ones.

### `BeforePublish` (stable, mutable)

Last chance to change what gets published.

- `Feed $feed`
- `FeedItem $feedItem` (stored row, not published yet; status `published` when `$isUpdate` is `true`)
- `FeedItemData $item`
- `PublishPayload $payload`: modify it in place (title, content, tags, meta).
- `bool $isUpdate` (draft): `true` when nothing is about to be published: an extension asked for the current payload of an item already published, with `FeedItemChanged::payload()`. Most listeners apply the same changes in both cases and can ignore it; those that count or reserve something must check it.

For a manual feed, it fires when an admin publishes the item, in that request, possibly long after the item was fetched.

### `ItemPublished` (draft)

Fired after a successful publication and after the item row was updated.

- `Feed $feed`
- `FeedItem $feedItem` (status `published`, `discussion_id` / `post_id` set)
- `PublishResult $result`

It fires once per item, right after its publication and before the next item is published, for automatic and manual publishing. The discussion or post may still wait for approval. A listener that throws does not undo anything: the item stays `published`, the error goes to the error log (when `error_log` is on) and is counted as a failure of the run, and the event is not fired again.

### `FeedItemChanged` (stable)

Fired when an item already **published** comes back in the feed with another `contentHash`: the source changed its title, content or summary. Feeder changes nothing on the forum: updating the post, replying, or doing nothing is up to the extension.

- `Feed $feed`
- `FeedItem $feedItem` (status `published`; its `discussion` / `post` relation is `null` if the discussion or the post was deleted since)
- `FeedItemData $item`: the current content. The previous one is not stored.
- `payload(): PublishPayload`: what Feeder would publish today for this item, with the feed's current options, after the `BeforePublish` listeners (called with `$isUpdate = true`, a `draft` property). Nothing is published. It is built on the first call, then the same object is returned; without a call, `BeforePublish` is not fired.

When:

- During a feed run, automatic or manual feed, after the new items. Never by `publish-pending` (the next run sees the change), and not when the feed answers 304.
- Only for the items the feed still lists, however old. An item that left the feed and comes back changed is reported then.
- `pending`, `skipped`, `failed` and `filtered` items are never reported. A pending item is published with its content of that moment, which becomes the reference.

Guarantees:

- One change is reported once: the new hash is stored **before** the event, even when no extension listens. Changes seen before an extension was enabled are not replayed.
- A listener that throws stops the next listeners for this item, never the other items. The item stays `published`, the error goes to the error log (when `error_log` is on) and is counted as a failure of the run, and the event is **not** fired again until the source changes again.
- The new content went through `FeedItemFiltering` first. When a filter refuses it, `FeedItemChanged` is not fired, and the refused content is not offered again until the source changes again. The same goes for a filter that throws, which is also counted as a failure of the run.
- `FeedItemFetched`, `FeedItemScheduling` and `ItemPublished` are not fired, and `PublishingContext` is empty.

In a listener:

- Compare what you would write with what is there, and stop when it is the same: the change may be outside the excerpt. Some feeds also change at every read (a date, a tracking parameter): let the admin turn your feature off for them.
- `payload()` holds what goes to the publisher, not what the publisher adds itself. When `content` is equal to `title`, it is plain text to escape (see `PublishPayload`).
- Ignore `payload()->date`: it is the date for a new publication.
- The feed's author may not be allowed to edit the post any more (Flarum's `allow_post_editing` setting).
- Do not edit posts with a `PATCH` request through `Flarum\Api\Client`: Flarum allows one post or edit per author every 10 seconds there, so the next changed items of the run would be refused.

Example: rewrite the published post.

```php
use Flarum\Post\CommentPost;
use Illuminate\Contracts\Events\Dispatcher;
use Walsgit\Feeder\Event\FeedItemChanged;

class UpdatePublishedPost
{
    public function __construct(private Dispatcher $events)
    {
    }

    public function handle(FeedItemChanged $event): void
    {
        $post = $event->feedItem->post;

        if (! $event->feed->setting('acme.update_posts') || ! $post instanceof CommentPost) {
            return; // not wanted for this feed, or the post was deleted
        }

        $payload = $event->payload();

        if ($post->content === $payload->content || ! $payload->actor->can('edit', $post)) {
            return;
        }

        $post->revise($payload->content, $payload->actor)->save();

        // Flarum's own listeners (mentions, notifications...) react to the Revised event.
        foreach ($post->releaseEvents() as $revised) {
            $this->events->dispatch($revised);
        }
    }
}
```

### `FeedSaving` (stable)

Fired when an admin saves a feed (`POST` and `PATCH` on `walsgit-feeder-feeds`), whatever the attributes sent. Every attribute, `settings` and the author are applied and validated; nothing is written yet. Use it to check or complete a feed when all its values are needed: a `SettingsValidator` runs before the author is applied, and only when its namespace is sent. Not fired by feed runs, the other endpoints or any other `save()`.

- `Feed $feed`: the values about to be saved. On create, `$feed->exists` is `false` and `$feed->id` is `null`. `$feed->user` is the new author, or `null` for the default author (`Pipeline\FeedAuthor::for($feed)` resolves it).
- `User $actor`: the admin who saves the feed.

It is not part of a feed run. In a listener:

- Change the feed in place, for example with `$feed->setSetting()`, **without** calling `save()`: the values are saved and returned in the response. They are not validated again.
- Throw a `Flarum\Foundation\ValidationException` to refuse: the response is a 422 and the feed is not written.
- Content may be created through `Flarum\Api\JsonApi`. It is **not** rolled back if the feed is then refused (by another listener, for example): do every check first, create last.

## Configuration (draft)

- Flarum setting `walsgit-feeder.excerpt_length` (stable; default `500`): excerpt length in characters (`0` or less = the default), passed to `ContentConverter::excerpt()` when the feed's `full_content` is off.
- Flarum setting `walsgit-feeder.max_items_per_run` (default `20`): items published per feed run, due deferred items first, then new ones; the rest wait for the next run (planned 5 minutes later). Manual feeds are not limited (they only store items).
- Flarum setting `walsgit-feeder.first_run_max_items` (default `50`): entries kept at a feed's first run, newest first; older ones are stored as `skipped`.
- Flarum setting `walsgit-feeder.default_interval_minutes` (stable; default `60`): fetch interval in minutes of feeds whose `interval_minutes` is `null` (`0` or less = the default, never less than `5`). `Pipeline\FeedSchedule::intervalMinutes(Feed)` resolves a feed's interval.
- Flarum setting `walsgit-feeder.backoff_max_hours` (default `24`, `0` = no backoff): after a failed run, the next one waits the feed's interval × 2^(`error_count` − 1), capped at this delay (never less than the interval). A successful run resets `error_count` and the normal interval.
- Flarum setting `walsgit-feeder.disable_after_errors` (default `0` = never): a feed whose `error_count` reaches this value gets `is_enabled = false`. Only failed runs count (fetch, parse, unknown publisher, no author at all, run refused by the publisher), not failed items.
- Flarum setting `walsgit-feeder.default_user_id` (default empty = the main admin, the oldest member of the Admin group): publishes for feeds without an author, or whose author was deleted. `Pipeline\FeedAuthor::for(Feed)` resolves the author of a feed.
- Flarum setting `walsgit-feeder.error_log` (default `false`): writes one line per failed run and per failed item to `storage/logs/walsgit-feeder/feeder-errors-YYYY-MM-DD.log` (`Log\FeedLogger`); the 15 most recent files are kept.
- Runs are started by `php flarum feeder:fetch` (scheduled every 5 minutes; needs the `php flarum schedule:run` cron). With a queue configured, each feed runs in its own `Job\FetchFeedJob`.
- A disabled feed never runs: not by the scheduler, `feeder:fetch --feed=ID`, a queued job or the admin `fetch` / `retry-failed` / `publish-pending` endpoints.
- Items of a run are processed oldest first. A listener that throws marks only that item as `failed`.

## Publishers

### `Publisher\Publisher` interface (stable)

```php
interface Publisher
{
    /** Unique key stored in walsgit_feeder_feeds.publisher, e.g. "discussion". */
    public static function key(): string;

    /** Throw a PublishException to mark the item as failed with a message (nothing was published). */
    public function publish(Feed $feed, FeedItem $feedItem, PublishPayload $payload): PublishResult;
}
```

Publishers must create content through Flarum's internal API (`Flarum\Api\JsonApi`), as the given actor, never by direct database writes.

### `Publisher\PublishResult` (stable)

`new PublishResult(discussionId: $discussion->id, postId: $post->id)`: both are `?int`, `null` by default, and stored on the item. Return both:

- `discussionId`: the discussion the item was published in.
- `postId`: the post the publisher created for this item. That is the first post for a new discussion, and the **reply** for an existing one, never that discussion's own first post.

A third, optional argument reports an error that happened **after** the content was created, a notification email that could not be sent for example: `new PublishResult($discussion->id, $post->id, error: $exception)` (`?Throwable`, `null` by default). The item is `published` and `ItemPublished` is fired; the error goes to the error log (when `error_log` is on) and is counted as a failure of the run. Do not throw in that case: the item would be `failed`, and retrying it would publish it twice.

The two ids tell which discussions the feed created: those whose first post is `postId` are counted in `discussionCount` and deleted with the feed when the admin asks for it. Without `postId`, the discussion is neither counted nor deleted.

### `Publisher\PublishException` (stable)

Throw it from `publish()` to mark the item as failed, only when nothing was published (otherwise, see `PublishResult`'s `error`). Any exception works; this one is meant for readable messages: `new PublishException('The target discussion is locked.')`.

### `Publisher\ChecksFeed` interface (stable, optional)

Implement it next to `Publisher` to refuse a whole run when the target cannot be used (a locked discussion, for example), instead of letting every item fail:

```php
interface ChecksFeed
{
    /** Throw a PublishException to stop the run before the feed is read. */
    public function check(Feed $feed, User $actor): void;
}
```

It is called once the publisher and the author (`$actor`) are resolved, before the feed is read:

- on each run of an automatic feed, `retry-failed` included;
- on `publish-pending`, when there are items to publish.

The runs of a manual feed do not call it: they only store items.

- It must not create or change anything.
- `check()` and each `publish()` run on different instances of the publisher: keep no state between them.
- `publish()` must keep its own checks: the target may change during the run.

Any exception refuses the run:

- **Run:** no item is stored, `etag` and `last_modified` are kept, and the message goes to the feed's `last_error`. It counts in `error_count` (longer and longer delay, `disable_after_errors`), even when the feed has no new item. With `retry-failed`, the failed items are kept.
- **`publish-pending`:** the response is a 422 whose text contains the message, the items keep their status and nothing is recorded on the feed.

Once the target can be used again, the feed resumes at its next planned run, or with `fetch` (if `disable_after_errors` disabled it, an admin must enable it again first). Items that left the feed meanwhile are never imported. If the feed has no item stored yet, that run is its first one: `future_items_only` and `initial_items` apply to what the feed holds then.

### `Publisher\DiscussionPublisher` (stable)

Default publisher (key `discussion`): creates one discussion per item with the payload's title, content and tags.

Another extension may get it from the container and call it to create a discussion of its own. `publish()` only uses the payload: it neither reads nor changes the feed and the item, so an unsaved item will do. It throws a `PublishException` with a readable message when Flarum refuses the discussion. When something fails once the discussion is saved (another extension's listener, for example), it returns the result with its `error` instead.

```php
$result = $this->discussionPublisher->publish($feed, new FeedItem(), $payload);
```

### `Publisher\PublishingContext` (stable)

Tells which feed item is being published while a publisher's `publish()` runs, so code that only sees Flarum's own events or permission checks can recognize imported content: a policy, a `Flarum\Post\Event\Saving` listener, a notification blueprint... Get the shared service from the container (constructor injection).

- `feed(): ?Feed`: the feed being published.
- `feedItem(): ?FeedItem`: its stored item, with status `pending` (the result is stored after `publish()` returns).

Both are `null` outside a publication. Other public members are internal.

- It is set around every call to `Publisher::publish()` made by the pipeline, whatever the publisher: automatic runs (deferred items included), `fetch`, `retry-failed` and `publish-pending`. It is cleared when `publish()` returns or throws.
- It is `null` in `BeforePublish` and `ItemPublished`, which come before and after: use their own `$feed` and `$feedItem`.
- It is not set when an extension calls a publisher itself, such as `DiscussionPublisher` (unless that call happens during a publication: it then belongs to it).
- Nesting: if a publication starts another one, `feed()` and `feedItem()` give the innermost; the outer one is current again once the inner one ends, even after an exception.
- It is a value read on demand: it does not depend on the order of listeners or policies.

Example: content from the feeds whose `acme.require_approval` setting is on waits for approval with `flarum/approval`, which checks `startWithoutApproval` (new discussion) or `replyWithoutApproval` (reply) on the discussion when the post is saved:

```php
use Flarum\Discussion\Discussion;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use Walsgit\Feeder\Publisher\PublishingContext;

class FeedApprovalPolicy extends AbstractPolicy
{
    public function __construct(private PublishingContext $publishing)
    {
    }

    public function startWithoutApproval(User $actor, Discussion $discussion): ?string
    {
        return $this->publishing->feed()?->setting('acme.require_approval') ? $this->forceDeny() : null;
    }

    public function replyWithoutApproval(User $actor, Discussion $discussion): ?string
    {
        return $this->startWithoutApproval($actor, $discussion);
    }
}

// extend.php
(new Extend\Policy())->modelPolicy(Discussion::class, FeedApprovalPolicy::class),
```

- Return `null` when `feed()` is `null`: the feed's author may also post by hand, and the rule must not apply then.
- `forceDeny()` wins over every other policy, also for an admin author.
- The item is still stored as `published`: Feeder handed it to Flarum, and whether it is approved is Flarum's business (`$discussion->is_approved`, `$post->is_approved`). If a moderator deletes the discussion instead of approving it, the item keeps its status, with `discussion_id` / `post_id` set to `null`, and is never imported again.

### Registering a publisher: `Extend\Feeder` (stable)

Through the Feeder extender (resolved from the container, so constructor injection works):

```php
use Walsgit\Feeder\Extend\Feeder;

return [
    (new Feeder())->publisher(PostPublisher::class),
];
```

An unknown publisher key on a feed (for example the providing extension was disabled) marks the run as failed with a clear error; items are not lost and are retried once the publisher is back.

## Feed settings (`settings` JSON column and `Settings\SettingsValidator`) (stable)

`walsgit_feeder_feeds.settings` holds options owned by other extensions, so they never need a migration on the feeder tables.

- Keys are grouped by **namespace**: `{"pro": {"mode": "posts", "target_discussion_id": 12}}`.
- The free extension owns no namespace in this column (its own options are real columns).
- Writes through the API are validated. A namespace without a registered validator is rejected.
- Read with `$feed->setting('pro.mode', $default)`; write with `$feed->setSetting('pro.mode', 'posts')`.

Register a validator for your namespace:

```php
(new Feeder())->settings('pro', ProFeedSettingsValidator::class),
```

The validator implements `Settings\SettingsValidator`: `validate(array $settings, Feed $feed): array` receives the namespace's array and the feed, returns the cleaned array, and throws `Flarum\Foundation\ValidationException` on invalid input. The author sent in the same request is not applied to `$feed` yet: use `FeedSaving` for checks that need it. Unknown keys inside the namespace should be rejected (whitelist).

The `settings` attribute is exposed on the feed API resource, which is admin-only. On save, each namespace sent replaces the stored one after validation; namespaces not sent are kept.

## Admin API (draft; listing and creating feeds are stable)

JSON:API resource `walsgit-feeder-feeds` (`/api/walsgit-feeder-feeds`), **admins only** for every endpoint (403 otherwise).

### Listing and creating feeds (stable)

- `GET /api/walsgit-feeder-feeds` returns **every** feed, disabled ones included, in one response: the list is not paginated unless the request asks for a page (`page[...]` parameters). Stable attributes to read: `url` and `title` (`null` when the feed has none).
- `POST /api/walsgit-feeder-feeds` creates one feed and returns it (201). Only `url` is required. Stable attributes to write:

| Attribute | Value | Default |
|---|---|---|
| `url` | `http` or `https` address, 2048 characters at most | (required) |
| `title` | 255 characters at most, or `null` | `null` |
| `tagIds` | List of tag IDs, or `null`. They must exist if `flarum/tags` is enabled; without it they are kept but not used | No tags |
| `publisher` | A registered key | `discussion` |
| `isEnabled` | Boolean | `true` |
| `autoPublish` | Boolean, `false` = manual publishing | `true` |
| `futureItemsOnly` | Boolean, see the first run in the pipeline | `true` |
| `settings` | Object keyed by namespace, see Feed settings | Empty |

- A feed created without the other attributes gets these defaults, stable too: `fullContent` `false` (excerpt and source link), `useItemDate` `false`, `initialItems` `5` (not used while `futureItemsOnly` is on), `intervalMinutes` `null` (the global default), and no author (the default author publishes).
- **Two feeds may have the same `url`:** the API does not refuse it. Compare with the list first if you do not want duplicates.
- A refused feed (invalid attribute, `SettingsValidator`, `FeedSaving` listener) is a 422 with the reasons in `errors[].detail`, and the feed is not written.

### Other endpoints and attributes (draft)

- `GET /{id}`, `PATCH /{id}` update, `DELETE /{id}` (the discussions the feed created are kept; with `?deleteDiscussions=1` they are deleted for good first, with all their replies, one by one through the discussion resource's delete action as the admin (permission check, `Deleting` / `Deleted` events), then the feed). A discussion is created by the feed when its first post is the post of one of the feed's items (`discussions.first_post_id` = the item's `post_id`, see `PublishResult`). Discussions where the feed only replied are always kept, with the feed's replies.
- `POST /{id}/fetch`: runs the feed now in the request (ignores its schedule and HTTP cache), with a lock so two runs of the same feed cannot overlap; returns the updated feed. Refused (422) for a disabled feed.
- `POST /{id}/retry-failed`: runs the feed like `fetch` and, once it is read, forgets its failed items: the ones still in the feed are imported again. When the run is refused or the feed cannot be read, they are kept. With `?itemId=ID`, only that failed item is forgotten (422 if it is not a failed item of this feed); the run still imports the feed's other new items. Failed items are never retried automatically.
- `POST /{id}/publish-pending`: manual publishing. Reads the feed again and publishes its pending items still in it, or only `?itemId=ID` (a pending or skipped item); returns the feed. `?useItemDate=1` dates the discussions with the items' dates (else now). Items no longer in the feed keep their status and are hidden (`run.gone` tells how many). 422 if the publisher refuses the run (`ChecksFeed`), if the feed cannot be read or if it is disabled.
- `POST /{id}/skip-pending`: marks the feed's pending items `skipped`, or only `?itemId=ID` (422 if it is not a pending item of this feed). A skipped item is only published if an admin publishes it on its own.
- Writable attributes, besides those above: `fullContent`, `useItemDate`, `initialItems` (0 to 100), `intervalMinutes` (5 to 10080, `null` = default). Relationship `user` (the author, optional: `null` = the default author). On `PATCH`, setting `isEnabled` back to `true` resets `errorCount`, `lastError` and the next fetch time.
- Read-only: `lastFetchedAt`, `nextFetchAt`, `lastError`, `errorCount`, `itemCount`, `failedItemCount`, `publishedItemCount`, `pendingItemCount`, `discussionCount` (discussions created by the feed that still exist, same rule as `DELETE`: each one counted once, those where the feed only replied left out), `createdAt`, `run` (what the run just did: `published`, `pending`, `deferred`, `failed`, `filtered` and `gone` counts; `null` except in the responses of `fetch`, `retry-failed` and `publish-pending`). Hidden items (`gone_at`) are not counted.
- Relationship `latestItems` (read-only, includable): the last 50 imported items that are not hidden, type `walsgit-feeder-items` (`title`, `url`, `status`, `error`, `sourcePublishedAt`, `publishAfter`, `createdAt`, relationship `discussion`). Items have no endpoint of their own: request them with `GET /{id}?include=latestItems.discussion`.

## Admin feed form (`EditFeedPage`, ItemList) (stable)

The feed edit page (`EditFeedPage`, shown in the extension page) builds its fields from an `ItemList`, so other extensions add fields with `extend()`:

```ts
import { extend } from 'flarum/common/extend';
import EditFeedPage from 'ext:walsgit/flarum-feeder/admin/components/EditFeedPage';

extend(EditFeedPage.prototype, 'fields', function (items) {
  items.add('pro-mode', <ModeSelect state={this.settings('pro')} />, 50);
});
```

- `fields(): ItemList<Mithril.Children>`: the form fields, see [Core fields](#core-fields) for their keys and priorities.
- `settings(namespace): object`: a reactive object for that namespace, sent back as `settings[namespace]` on save. After a successful save it is **replaced** by a new object holding the settings returned by the server, including those changed by a `FeedSaving` listener: call `settings(namespace)` on every render and do not keep the reference. After a failed save the admin's input is kept. Keys added by the server are sent back on the next save, so the namespace's validator must accept them.
- `data(): object` returns the attributes of the save request, and may be extended to add some. It can also be read from `fields()`, for example to use the values typed so far. Never call `fields()` from `data()`: it would loop.
  - `data().settings` only holds the namespaces used in the form (those `settings(namespace)` was called for) and is missing when there are none. The server keeps the namespaces that are not sent.
  - It is the form's own state: to send other values, replace it with a new object, do not change it in place: `data.settings = { ...data.settings, pro: cleaned }`.
- Values an extension can read, **read-only** (do not write to them, even though some are streams):
  - `publisher(): string`: the key of the publisher currently selected in the form, even if not saved yet. `fields()` runs again on every render, so a field can depend on it: `if (this.publisher() === 'my-publisher') items.add(...)`.
  - `feedTitle(): string`: the title currently typed, untrimmed (`''` when empty).
  - `effectiveAuthor(): User | null`: the member who will publish with the form's current values, even if not saved yet: the author chosen in the form, else the default author (settings), else the main admin (same rule as `FeedAuthor::for()`). See [The author who will publish](#the-author-who-will-publish).
  - `feed: Feed`: the edited feed, with its last saved values. `feed.exists` is `false` for a new feed. After a new feed is saved, `feed` is another instance: do not keep the reference either.
- Only `settings` is read again after a save. If a `FeedSaving` listener changes another attribute, such as the title or the publisher, the open form keeps the admin's value and sends it back on the next save.
- The publisher select lists every registered publisher (labels from the locale key `<extension-id>.admin.publishers.<key>`). The option completes the field label "Publish feed items as", so write it in lower case: "a new discussion".

### The author who will publish

`effectiveAuthor()` lets an extension show a warning that depends on the member's groups:

```ts
extend(EditFeedPage.prototype, 'fields', function (items) {
  const author = this.effectiveAuthor();

  if (author && !(author.groups() || []).some((group) => group?.id() === '1')) {
    items.add('my-warning', <Alert type="warning" dismissible={false}>...</Alert>, 79);
  }
});
```

- It returns `null` until the member **and their groups** are loaded, or if they cannot be loaded. The form redraws once they are: call it on every render, do not keep the result.
- When it returns a member, `groups()` is always an array, empty for a member without groups (Flarum types it as possibly `false`, hence the `|| []`).
- `groups()` does not hold Flarum's implicit "Member" group (ID `3`), which every member with a confirmed email has: add it yourself when you compare the groups with permissions. A member whose email is not confirmed only has the rights of a guest, whatever their groups.
- It is only a hint for the admin: the default author may change after the feed is saved. Check permissions on the server when you act.

### Core fields

Keys of the items in `fields()`:

| Key | Priority | Shown |
|---|---|---|
| `url` | 100 | Always |
| `title` | 90 | Always |
| `author` | 80 | Always |
| `tags` | 70 | If `flarum/tags` is enabled |
| `publisher` | 60 | If more than one publisher is registered |
| `interval` | 50 | Always |
| `autoPublish` | 47 | Always |
| `futureItemsOnly` | 45 | If automatic publishing is on and the feed is new or has no items yet |
| `fullContent` | 40 | Always |
| `useItemDate` | 30 | If automatic publishing is on |
| `enabled` | 10 | Always |
| `submit` | -10 | Always (the form buttons) |

An extension can remove a field with `items.remove(key)`, which does nothing when the field is not there. Some fields are conditional: check `items.has(key)` before `get()`, `setContent()` or `setPriority()`, which throw an error on a missing key.

Removing a field **does not change the value sent on save**: the form still sends the value it holds (the saved one, or the default one for a new feed). To send another value, set it by extending `data()`:

```ts
extend(EditFeedPage.prototype, 'fields', function (items) {
  if (this.publisher() === 'my-publisher') items.remove('useItemDate');
});

extend(EditFeedPage.prototype, 'data', function (data) {
  if (this.publisher() === 'my-publisher') data.useItemDate = false;
});
```

## Publish window (ItemList) (stable)

The window in which an admin confirms a manual publication (`PublishItemsModal`, for one item or all pending ones) builds its content from an `ItemList` too. An extension whose publisher ignores `$payload->date` can remove the date choice, for example:

```ts
import { extend } from 'flarum/common/extend';
import PublishItemsModal from 'ext:walsgit/flarum-feeder/admin/components/PublishItemsModal';

extend(PublishItemsModal.prototype, 'fields', function (items) {
  if (this.attrs.feed.publisher() === 'my-publisher') items.remove('date');
});
```

`fields(): ItemList<Mithril.Children>` holds:

| Key | Priority | Content |
|---|---|---|
| `confirm` | 100 | What is about to be published |
| `date` | 50 | The choice between the current date (default) and the item's own date |
| `submit` | -10 | The publish button |

- Without the `date` field, the items are published with the current date (`$payload->date` is `null`).
- Values an extension can read, **read-only**: `attrs.feed` (the feed, with its saved values: `attrs.feed.publisher()` is its publisher's key) and `attrs.item` (the item to publish, `undefined` when all pending items are published). Other members of these two models are not part of the contract.
- A field added here is only displayed: its value is not sent with the publication.

## Admin tabs (`FeedsPage`, ItemList) (stable)

The extension page (`FeedsPage`) shows a menu of tabs built from an `ItemList`, so other extensions add their own tab:

```ts
import app from 'flarum/admin/app';
import { extend } from 'flarum/common/extend';
import FeedsPage from 'ext:walsgit/flarum-feeder/admin/components/FeedsPage';

extend(FeedsPage.prototype, 'tabs', function (items) {
  items.add('templates', {
    label: app.translator.trans('acme-templates.admin.templates_tab'),
    icon: 'fas fa-file-alt',
    content: () => <TemplatesTab templateId={m.route.param('template')} onopen={(id: string) => this.go('templates', { template: id })} />,
  });
});
```

- `tabs(): ItemList<FeederTab>`: the tabs, in the menu's order. The key is the tab's value in the URL (`?tab=<key>`). A `FeederTab` (type exported by the same module) holds:
  - `label: Mithril.Children`: the button's text, from your locale file.
  - `icon: string`: Font Awesome classes, such as `fas fa-file-alt`.
  - `content: () => Mithril.Children`: the tab's content, called on every render, only while the tab is selected.
- `go(tab: string, params: Record<string, string> = {})`: opens a tab, with extra URL parameters (`?tab=<tab>&<params>`). Read them back with `m.route.param(name)`. `id` and `tab` are set by `go()` and cannot be passed in `params`.
- `activeTab(): string`, **read-only**: the key of the selected tab.
- A tab whose key is not in `tabs()` (for example, the extension that added it was disabled) opens the `feeds` tab.

Keys of the items in `tabs()`:

| Key | Priority | Content |
|---|---|---|
| `feeds` | 100 | The feeds, with their own views (see below) |
| `settings` | -10 | The extension's settings |

A tab added with the default priority (0) sits between them.

- `edit` and `items` are reserved keys: they are views of the `feeds` tab (`?tab=edit` for a new feed, `?tab=edit&feed=ID` for a feed's form, `?tab=items&feed=ID` for its items), and keep that tab selected. Do not add tabs with these keys.
- Do not remove the `feeds` tab: it is the page's fallback.

### Adding settings to the `settings` tab

The `settings` tab shows the settings registered for `walsgit-feeder` with Flarum's own `Admin` extender, so another extension adds its global settings there from its `extend.ts`:

```ts
import app from 'flarum/admin/app';
import Extend from 'flarum/common/extenders';

export default [
  new Extend.Admin('walsgit-feeder').setting(
    () => ({
      setting: 'acme-templates.enabled',
      type: 'boolean',
      label: app.translator.trans('acme-templates.admin.settings.enabled_label'),
    }),
    -10
  ),
];
```

- The order in which the extensions are loaded does not matter. The tab's save button saves these settings with the others.
- Prefix the setting's key with your own extension's ID, and set its default value on the server with `Extend\Settings`: without one, the save button is active as soon as the tab opens.
- Feeder's settings use priority 100 (default author) and 0 (the others): use a negative priority to come after them.
- Only adding settings is part of the contract. Feeder's own settings are not: do not replace, move or remove them.

## Planned hooks (not implemented yet)

Needed by premium features. Each one is added here and in the free extension **before** the feature using it.

| Hook | For | Idea |
|---|---|---|
| `FeedRequesting` (mutable request options) | Authenticated feeds (basic auth, headers), presets | Add headers/credentials; the SSRF checks still apply. |
| `FeedIngestor` service | WebSub push | Public entry point to push parsed items into the pipeline without a fetch. |
