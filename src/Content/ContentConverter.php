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

    /** Removed with their content. */
    private const REMOVED_ELEMENTS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input',
        'button', 'textarea', 'select', 'option', 'noscript', 'template', 'svg', 'math', 'link', 'meta',
        'base', 'head', 'title', 'audio', 'video', 'canvas', 'dialog',
    ];

    /** The only attributes kept; everything else (on*, style, class...) is dropped. */
    private const KEPT_ATTRIBUTES = ['href', 'src', 'alt', 'title'];

    /**
     * Sanitized Markdown, capped at MAX_MARKDOWN_LENGTH.
     *
     * @param string|null $baseUrl used to resolve relative links and images
     */
    public function toMarkdown(string $html, ?string $baseUrl = null): string
    {
        $clean = $this->sanitize($html, $baseUrl);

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

        $markdown = $this->neutralizeMentions(trim($converter->convert($clean)));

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
     * Escapes "@" where Flarum's mentions extension would read a user or group mention
     * (\B@), so imported text never notifies forum members. Link destinations are left intact.
     */
    public function neutralizeMentions(string $markdown): string
    {
        $parts = preg_split('/(\]\([^)]*\)|<https?:\/\/[^>]*>)/', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$markdown];

        foreach ($parts as $i => $part) {
            // Odd indexes are the captured link destinations.
            if ($i % 2 === 0) {
                $parts[$i] = (string) preg_replace('/(?<![\w\\\\])@/u', '\\\\@', $part);
            }
        }

        return implode('', $parts);
    }

    /**
     * A Markdown link to $url, or null if the URL is not http(s).
     */
    public function link(string $text, ?string $url): ?string
    {
        if ($url === null || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $url = str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);

        return '['.$this->escapeMarkdown($text).']('.$url.')';
    }

    private function sanitize(string $html, ?string $baseUrl): string
    {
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

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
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
