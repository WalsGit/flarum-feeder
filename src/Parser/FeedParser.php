<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Parser;

use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Laminas\Feed\Reader\Entry\EntryInterface;
use Laminas\Feed\Reader\Feed\AbstractFeed;
use Laminas\Feed\Reader\Reader;
use Throwable;
use Walsgit\Feeder\Data\FeedItemData;

/**
 * Parses RSS 2.0, RSS 1.0 and Atom documents into normalized FeedItemData.
 *
 * Only parses a string: downloading is the FeedFetcher's job, never the library's.
 * Laminas refuses documents with a DOCTYPE, so XML entities (XXE) cannot be used.
 */
class FeedParser
{
    /** Entries read per document, in feed order. */
    public const MAX_ITEMS = 500;

    /** XML elements allowed once the extra entries are dropped: reading time grows with entries × elements. */
    private const MAX_ELEMENTS = 30000;

    public const MAX_TITLE_LENGTH = 255;
    public const MAX_URL_LENGTH = 2048;
    private const MEDIA_NS = 'http://search.yahoo.com/mrss/';

    /**
     * @param string $feedUrl used to resolve relative links
     *
     * @return list<FeedItemData> at most MAX_ITEMS; entries without a guid nor a usable link are skipped
     *
     * @throws FeedParseException
     */
    public function parse(string $xml, string $feedUrl): array
    {
        try {
            $feed = Reader::importString($this->numericEntities($xml));

            if ($feed instanceof AbstractFeed && $this->dropExtraEntries($feed->getDomDocument())) {
                $feed = Reader::importString((string) $feed->getDomDocument()->saveXML());
            }
        } catch (Throwable $e) {
            throw new FeedParseException('Not a valid RSS or Atom feed: '.$e->getMessage(), 0, $e);
        }

        if (! $feed instanceof AbstractFeed) {
            throw new FeedParseException('Not a valid RSS or Atom feed');
        }

        if ($feed->getDomDocument()->getElementsByTagName('*')->length > self::MAX_ELEMENTS) {
            throw new FeedParseException('Feed too complex: it holds too many XML elements');
        }

        $items = [];

        foreach ($feed as $entry) {
            $item = $this->normalize($entry, $feedUrl);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Many feeds (WordPress…) use HTML named entities such as &rsquo; without declaring them,
     * which is invalid XML: browsers and feed readers tolerate it, libxml does not.
     * They are turned into numeric references; the five XML entities are left alone.
     */
    private function numericEntities(string $xml): string
    {
        static $map = null;

        if ($map === null) {
            $map = [];

            foreach (get_html_translation_table(HTML_ENTITIES, ENT_QUOTES | ENT_HTML5, 'UTF-8') as $char => $entity) {
                $codepoints = array_map(fn (string $c) => '&#'.mb_ord($c, 'UTF-8').';', mb_str_split($char, 1, 'UTF-8'));
                $map[substr($entity, 1, -1)] = implode('', $codepoints);
            }

            unset($map['amp'], $map['lt'], $map['gt'], $map['quot'], $map['apos']);
        }

        return (string) preg_replace_callback(
            '/&([A-Za-z][A-Za-z0-9]*);/',
            fn (array $m) => $map[$m[1]] ?? $m[0],
            $xml
        );
    }

    /**
     * Keeps the first MAX_ITEMS entries. They are removed from the document, not just left unread:
     * the library searches the whole document again for each field of each entry.
     */
    private function dropExtraEntries(DOMDocument $doc): bool
    {
        $entries = [];

        foreach (['item', 'entry'] as $name) {
            foreach ($doc->getElementsByTagNameNS('*', $name) as $element) {
                $entries[] = $element;
            }
        }

        $extra = array_slice($entries, self::MAX_ITEMS);

        foreach ($extra as $element) {
            $element->parentNode?->removeChild($element);
        }

        return $extra !== [];
    }

    private function normalize(EntryInterface $entry, string $feedUrl): ?FeedItemData
    {
        $url = $this->safeUrl($this->read(fn () => $entry->getLink()), $feedUrl);
        $rawId = $this->read(fn () => $entry->getId());
        $rawLink = $this->read(fn () => $entry->getLink());
        $guid = $this->plainText($rawId);

        // Laminas falls back to the link, then to the title, when there is no id.
        // A title is not a stable key, and a link is normalized below.
        if ($rawId === $rawLink || $rawId === $this->read(fn () => $entry->getTitle())) {
            $guid = '';
        }

        // The guid is the duplicate key: fall back to the link, skip the entry if there is neither.
        if ($guid === '') {
            if ($url === null) {
                return null;
            }

            $guid = $this->normalizeUrl($url);
        }

        $title = $this->truncate($this->plainText($this->read(fn () => $entry->getTitle())), self::MAX_TITLE_LENGTH);
        $content = $this->html($this->read(fn () => $entry->getContent()));
        $summary = $this->html($this->read(fn () => $entry->getDescription()));

        $author = $this->read(fn () => $entry->getAuthor());
        $author = is_array($author) ? $this->plainText($author['name'] ?? $author['email'] ?? null) : '';

        $imageUrl = $this->imageUrl($entry, $content, $summary, $feedUrl);

        $categories = [];
        $collection = $this->read(fn () => $entry->getCategories());

        if (is_object($collection) && method_exists($collection, 'getValues')) {
            foreach ($collection->getValues() as $category) {
                $category = $this->plainText($category);

                if ($category !== '') {
                    $categories[] = $category;
                }
            }
        }

        return new FeedItemData(
            guid: $guid,
            guidHash: hash('sha256', $guid),
            url: $url,
            title: $title,
            author: $author !== '' ? $this->truncate($author, 255) : null,
            contentHtml: $content,
            summaryHtml: $summary,
            imageUrl: $imageUrl,
            categories: array_values(array_unique($categories)),
            publishedAt: $this->date($this->read(fn () => $entry->getDateCreated())),
            updatedAt: $this->date($this->read(fn () => $entry->getDateModified())),
            contentHash: hash('sha256', $title."\n".($content ?? $summary ?? '')),
        );
    }

    /**
     * Laminas getters may throw on malformed values (dates...): a broken field is treated as missing.
     */
    /**
     * The item's image: an image enclosure, else Media RSS (`media:content` / `media:thumbnail`),
     * else the first image of the content or summary. Only http(s) URLs.
     */
    private function imageUrl(EntryInterface $entry, ?string $content, ?string $summary, string $feedUrl): ?string
    {
        $enclosure = $this->read(fn () => $entry->getEnclosure());

        if (is_object($enclosure) && str_starts_with((string) ($enclosure->type ?? ''), 'image/')) {
            if ($url = $this->safeUrl($enclosure->url ?? null, $feedUrl)) {
                return $url;
            }
        }

        $element = method_exists($entry, 'getElement') ? $this->read(fn () => $entry->getElement()) : null;

        if ($element instanceof DOMElement) {
            foreach (['content', 'thumbnail'] as $name) {
                foreach ($element->getElementsByTagNameNS(self::MEDIA_NS, $name) as $media) {
                    $type = $media->getAttribute('type');
                    $isImage = $name === 'thumbnail' || $media->getAttribute('medium') === 'image' || str_starts_with($type, 'image/');

                    if ($isImage && ($url = $this->safeUrl($media->getAttribute('url'), $feedUrl))) {
                        return $url;
                    }
                }
            }
        }

        foreach ([$content, $summary] as $html) {
            foreach ($html !== null ? $this->imageSources($html) : [] as $src) {
                if ($url = $this->safeUrl($src, $feedUrl)) {
                    return $url;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function imageSources(string $html): array
    {
        if (stripos($html, '<img') === false) {
            return [];
        }

        $doc = new DOMDocument();
        // No LIBXML_NOENT: entities are never expanded. The XML declaration makes libxml read UTF-8.
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        $sources = [];

        foreach ($doc->getElementsByTagName('img') as $img) {
            $sources[] = $img->getAttribute('src');
        }

        return $sources;
    }

    private function read(callable $getter): mixed
    {
        try {
            return $getter();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Absolute http(s) URL, or null. Relative links are resolved against the feed URL.
     */
    private function safeUrl(mixed $url, string $base): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        try {
            $uri = UriResolver::resolve(new Uri($base), new Uri(trim($url)));
        } catch (Throwable) {
            return null;
        }

        if (! in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || $uri->getHost() === '') {
            return null;
        }

        $url = (string) $uri;

        return strlen($url) <= self::MAX_URL_LENGTH ? $url : null;
    }

    /**
     * Lowercase scheme and host, no fragment: the same article gets the same key.
     */
    private function normalizeUrl(string $url): string
    {
        $uri = new Uri($url);

        return (string) $uri->withScheme(strtolower($uri->getScheme()))->withHost(strtolower($uri->getHost()))->withFragment('');
    }

    private function plainText(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function html(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private function truncate(string $text, int $length): string
    {
        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length - 1)).'…' : $text;
    }

    private function date(mixed $date): ?DateTimeImmutable
    {
        return $date instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($date) : null;
    }
}
