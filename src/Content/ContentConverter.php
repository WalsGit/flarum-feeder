<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Content;

use DOMDocument;
use DOMElement;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use League\HTMLToMarkdown\HtmlConverter;
use Throwable;

/**
 * Turns untrusted feed HTML into safe Markdown or plain text.
 *
 * Dangerous elements are removed and only http(s) links and images are kept before
 * any conversion. Raw HTML never reaches the forum.
 */
class ContentConverter
{
    public const MAX_MARKDOWN_LENGTH = 50000;

    /** HTML read per item: converting it takes several seconds per megabyte. */
    public const MAX_HTML_BYTES = 256 * 1024;

    /** Removed with their content. */
    private const REMOVED_ELEMENTS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input',
        'button', 'textarea', 'select', 'option', 'noscript', 'template', 'svg', 'math', 'link', 'meta',
        'base', 'head', 'title', 'audio', 'video', 'canvas', 'dialog',
    ];

    /** Private-use character standing for "@" in text during the HTML → Markdown conversion. */
    private const AT_PLACEHOLDER = "\u{E000}";

    /** The only attributes kept; everything else (on*, style, class...) is dropped. */
    private const KEPT_ATTRIBUTES = ['href', 'src', 'alt', 'title'];

    /**
     * Sanitized Markdown, capped at MAX_MARKDOWN_LENGTH.
     *
     * @param string|null $baseUrl used to resolve relative links and images
     */
    public function toMarkdown(string $html, ?string $baseUrl = null): string
    {
        $clean = $this->sanitize($html, $baseUrl, true);

        if ($clean === '') {
            return '';
        }

        $converter = new HtmlConverter([
            'strip_tags' => true,
            'remove_nodes' => implode(' ', self::REMOVED_ELEMENTS),
            'strip_placeholder_links' => true,
            'header_style' => 'atx',
            'hard_break' => true,
        ]);

        // "@" were replaced by a placeholder in text and attributes (see sanitize()), so the
        // escaping below never touches link destinations and cannot be undone by the converter.
        // The backslashes the converter left before each placeholder are counted: the "@" must
        // end up after an odd number of them (escaped), whatever context it came from.
        $markdown = (string) preg_replace_callback(
            '/(\\\\*)\x{E000}/u',
            fn (array $m) => $m[1].(strlen($m[1]) % 2 === 0 ? '\\' : '').'@',
            trim($converter->convert($clean))
        );

        return mb_strlen($markdown) > self::MAX_MARKDOWN_LENGTH ? mb_substr($markdown, 0, self::MAX_MARKDOWN_LENGTH).'…' : $markdown;
    }

    /**
     * Plain text on one line, entities decoded.
     */
    public function toPlainText(string $html): string
    {
        $html = $this->sanitize($html, null);
        // Keep words of consecutive blocks apart.
        $html = (string) preg_replace('#<(br|/p|/div|/li|/h[1-6]|/blockquote|/tr|/td|/th)\b[^>]*>#i', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Plain text cut at a word boundary, escaped for Markdown.
     */
    public function excerpt(string $html, int $length): string
    {
        $text = $this->toPlainText($html);

        if (mb_strlen($text) > $length) {
            $cut = mb_substr($text, 0, $length);
            $space = mb_strrpos($cut, ' ');

            if ($space !== false && $space > $length * 0.6) {
                $cut = mb_substr($cut, 0, $space);
            }

            $text = rtrim($cut, " \t\n\r\0\x0B.,;:!?-").'…';
        }

        return $this->escapeMarkdown($text);
    }

    /**
     * Escapes plain text so it renders literally in Markdown.
     */
    public function escapeMarkdown(string $text): string
    {
        $text = (string) preg_replace('/([\\\\`*_\[\]<>~|])/', '\\\\$1', $text);
        $text = $this->neutralizeMentions($text);

        // Block syntax only matters at the start of the text (headings, lists, quotes are escaped above).
        return (string) preg_replace('/^(\s*)(#|\+|-|\d+\.)/', '$1\\\\$2', $text);
    }

    /**
     * Escapes "@" in Markdown text so Flarum's mentions extension never reads a user or
     * group mention (its pattern is \B@): imported text must not notify forum members.
     * An "@" right after an ASCII letter, digit or "_" (an email address) cannot be a mention
     * (the mentions pattern has no Unicode flag, so its \\B is ASCII only).
     * The backslash run before each "@" is counted, so "\\@" (an escaped backslash) is handled.
     */
    public function neutralizeMentions(string $text): string
    {
        return (string) preg_replace_callback('/(\\\\*)@/u', function (array $match) use ($text): string {
            [$whole, $offset] = $match[0];
            $backslashes = strlen($match[1][0]);

            if ($backslashes % 2 === 1) {
                return $whole; // already escaped
            }

            $before = $offset > 0 ? substr($text, 0, $offset) : '';

            if ($backslashes === 0 && preg_match('/[A-Za-z0-9_]$/', $before)) {
                return $whole; // email address
            }

            return $match[1][0].'\\@';
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
    }

    /**
     * A Markdown link to $url, or null if the URL is not http(s).
     */
    /**
     * A Markdown image (null unless the URL is http/https).
     */
    public function image(string $alt, ?string $url): ?string
    {
        $link = $this->link($alt, $url);

        return $link !== null ? '!'.$link : null;
    }

    public function link(string $text, ?string $url): ?string
    {
        if ($url === null || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $url = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);

        return '['.$this->escapeMarkdown($text).']('.$url.')';
    }

    private function sanitize(string $html, ?string $baseUrl, bool $markMentions = false): string
    {
        $html = str_replace(self::AT_PLACEHOLDER, '', mb_strcut($html, 0, self::MAX_HTML_BYTES, 'UTF-8'));

        if (trim($html) === '') {
            return '';
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The XML declaration makes libxml read the string as UTF-8. No network access.
        $loaded = $dom->loadHTML('<?xml encoding="UTF-8"?><div id="wfd-root">'.$html.'</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementById('wfd-root');

        if (! $loaded || $root === null) {
            return '';
        }

        $xpath = new DOMXPath($dom);

        foreach (self::REMOVED_ELEMENTS as $tag) {
            foreach (iterator_to_array($xpath->query("//$tag", $root) ?: []) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        foreach (iterator_to_array($xpath->query('.//*', $root) ?: []) as $element) {
            if (! $element instanceof DOMElement) {
                continue;
            }

            foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
                $name = strtolower($attribute->nodeName);

                if (! in_array($name, self::KEPT_ATTRIBUTES, true)) {
                    $element->removeAttribute($attribute->nodeName);
                } elseif ($name === 'href' || $name === 'src') {
                    $url = $this->safeUrl($attribute->nodeValue ?? '', $baseUrl);
                    $url === null ? $element->removeAttribute($attribute->nodeName) : $element->setAttribute($name, $url);
                }
            }

            // An image without a usable source is dropped.
            if (strtolower($element->nodeName) === 'img' && ! $element->hasAttribute('src')) {
                $element->parentNode?->removeChild($element);
            }
        }

        if ($markMentions) {
            foreach (iterator_to_array($xpath->query('.//text()', $root) ?: []) as $textNode) {
                $textNode->nodeValue = $this->markAts((string) $textNode->nodeValue);
            }

            foreach (iterator_to_array($xpath->query('.//@alt | .//@title', $root) ?: []) as $attribute) {
                $attribute->nodeValue = $this->markAts((string) $attribute->nodeValue);
            }
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
    }

    /**
     * Replaces each "@" that could start a mention (not right after a letter or digit).
     */
    private function markAts(string $text): string
    {
        return (string) preg_replace('/(?<![A-Za-z0-9_])@/', self::AT_PLACEHOLDER, $text);
    }

    private function safeUrl(string $url, ?string $baseUrl): ?string
    {
        $url = trim($url);

        if ($url === '') {
            return null;
        }

        try {
            $uri = new Uri($url);

            if ($baseUrl !== null) {
                $uri = UriResolver::resolve(new Uri($baseUrl), $uri);
            }
        } catch (Throwable) {
            return null;
        }

        return in_array(strtolower($uri->getScheme()), ['http', 'https'], true) && $uri->getHost() !== '' ? (string) $uri : null;
    }
}
