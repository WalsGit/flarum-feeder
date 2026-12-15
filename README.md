# Feeder

![License](https://img.shields.io/badge/license-MIT-blue.svg) [![Latest Stable Version](https://img.shields.io/packagist/v/walsgit/flarum-feeder.svg)](https://packagist.org/packages/walsgit/flarum-feeder) [![Total Downloads](https://img.shields.io/packagist/dt/walsgit/flarum-feeder.svg)](https://packagist.org/packages/walsgit/flarum-feeder)

A [Flarum](https://flarum.org) extension. Import RSS and Atom feeds into your Flarum forum: each new feed item becomes a new discussion.

## 🖼️ Screenshots

![Forum home page with the discussions created from the feed items](https://raw.githubusercontent.com/WalsGit/flarum-feeder/main/.github/screenshots/discussions.webp)

![List of the feeds in the admin panel, with their tags, status and number of items](https://raw.githubusercontent.com/WalsGit/flarum-feeder/main/.github/screenshots/feeds.webp)

![Items of a feed in the admin panel, with their status and the publish buttons](https://raw.githubusercontent.com/WalsGit/flarum-feeder/main/.github/screenshots/items.webp)

## ✨ Features

- Import RSS 2.0, RSS 1.0 and Atom feeds.
- Enable or disable feeds.
- Create a discussion per feed item with its title, an excerpt or the full content, its image and a link to the source.
- Set (per feed) the default user who publishes, the tags, and the fetch interval.
- Set automatic or manual publishing of feed items.
- When adding a new feed, set how many old items you want to publish or only future ones.
- Set which date to use for the discussions created (forum's publishing date or item original date).
- No duplicates: an item is imported once per feed.
- Delete feeds, with the option to also delete the discussions they created.
- Error tracking: feeds that keep failing are checked less often, and can be disabled automatically. Optional error log file.

## 📋 Requirements

- Flarum 2.x and PHP 8.3+, with the `curl` extension.
- Flarum's scheduler, which needs a cron job on the server (see Scheduler section below).
- Optional: [Tags](https://github.com/flarum/tags), to give tags to the discussions of each feed.

## 📥 Installation

Install with composer:

```sh
composer require walsgit/flarum-feeder:"*"
```

Then enable the extension in the admin panel.

### ⏰ Scheduler

Feeds are fetched by Flarum's scheduler: Feeder checks every 5 minutes which feeds are due, according to their fetch interval. The scheduler only runs if the cron job described in the [Flarum docs](https://docs.flarum.org/scheduler/#ok-lets-get-this-setup) is set up on the server. The feeds page of the extension shows a warning when the scheduler is not active.

## 🚀 Usage

### ➕ Adding a feed

In the admin panel, open **Feeder** and click **Add a feed**. Only the URL is required; the other options have defaults. **Save & fetch items** saves the feed, fetches it right away and shows its items.

On the first fetch of a feed:

- With automatic publishing (the default) and **Publish future items only** (the default) selected, the items already in the feed are not published; only the next ones will be. Turn that option off to also publish a select number of the newest current items.
- With manual publishing selected, the items wait in the feed's item list, pending your action to publish or skip them. Unpublished items that leave the source feed can no longer be published: they are hidden, and shown again if they come back.

You can set a specific user as author of the discussions created for that feed, but if none is provided, the general default author set in the **Settings** tab will be used (the main admin will be the ultimate fallback). The author's permissions apply: they must be allowed to start discussions in the feed's selected tags, and approval rules apply to their discussions.

> 💡 **Tip:** it is recommended to create a dedicated user as the default author for your feeds (or even several, one per feed if you prefer).

By default, Feeder imports an **excerpt** of each item (500 characters, configurable) with a link to the source. Importing the full content is an option of each feed.

### ⚙️ Settings

The **Settings** tab holds the defaults used by every feed: default author, excerpt length, fetch interval, number of items read on a feed's first fetch, items published per feed and per run, slowdown and automatic disabling after repeated errors, and the error log file (written and found in `storage/logs/walsgit-feeder/`).

### 🖥️ Console command

```sh
php flarum feeder:fetch              # fetch the feeds that are due
php flarum feeder:fetch --feed=ID    # fetch one feed now, even if it is not due
php flarum feeder:fetch --force      # fetch every enabled feed now, ignoring the HTTP cache
```

The admin panel also has a **Fetch now** button on each feed.

### 📬 Queue

When a queue is configured on the forum, each due feed is fetched in its own job, so a queue worker must be running. Without a queue, feeds are fetched one after the other by the scheduler; one feed failing never stops the others.

## 🔒 Security

- **Admin only.** Feeds are managed only by administrators; no forum-side endpoint touches them.
- **Outgoing requests (SSRF).** Every feed request goes through one hardened fetcher: `http` and `https` only, on ports 80 and 443; private, loopback, link-local, reserved and NAT64-mapped addresses are refused, and the connection is pinned to the address that was checked (no DNS rebinding); every redirect is checked again (3 at most); 5 s to connect, 15 s in total, 5 MB at most.
- **Untrusted content.** Feed content is sanitized before it is converted to Markdown: scripts, styles, frames, forms, media players and every attribute except `href`, `src`, `alt` and `title` are removed, and only `http`/`https` links are kept. Raw HTML is never posted. Titles and content are capped in length. XML is parsed without external entities.
- **Images.** The image of an item is a link to the image on the source site, not a copy: your visitors' browsers load it from that site.

## ↕️ Updating

```sh
composer update walsgit/flarum-feeder:"*"
php flarum migrate
php flarum cache:clear
```

## 🧩 Extending

Other extensions can hook into the import pipeline (events, publishers, per-feed settings, admin form fields). See [docs/EXTENSION-API.md](docs/EXTENSION-API.md). The hooks are still marked as **draft** and may change before they are declared stable.

## 🔗 Links

- [Packagist](https://packagist.org/packages/walsgit/flarum-feeder)
- [GitHub](https://github.com/WalsGit/flarum-feeder)
