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
use DOMText;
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

    /**
     * Private-use characters standing for special characters of the text during the HTML → Markdown
     * conversion (the library turns them into entities, which Flarum shows as they are).
     * restore() puts the characters back, escaped.
     */
    private const PLACEHOLDERS = [
        '@' => "\u{E000}",
        '<' => "\u{E001}",
        '>' => "\u{E002}",
        '&' => "\u{E003}",
        '`' => "\u{E004}",
        '|' => "\u{E005}",
        '"' => "\u{E006}",
        // Subscript and superscript in Flarum: "~" could even swallow the code block that follows.
        '~' => "\u{E008}",
        '^' => "\u{E009}",
    ];

    /** Stands for "@" in code, where a backslash would be shown. */
    private const CODE_AT_PLACEHOLDER = "\u{E007}";

    /** An http(s) address in text: parentheses only in pairs, no final punctuation. */
    private const URL_PATTERN = 'https?://(?=[\pL\pN])(?:[^\s<>"\'`{}|\\\\^\[\]()…]|\([^\s<>"\'`{}|\\\\^\[\]()…]*\))+(?<![.,;:!?])';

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
            // Always [text](url): an "@" in <url> could be read as a mention.
            'use_autolinks' => false,
        ]);

        $markdown = trim($converter->convert($clean));

        // Cut first: restore() must see whether a code block is still closed.
        if (mb_strlen($markdown) > self::MAX_MARKDOWN_LENGTH) {
            $markdown = mb_substr($markdown, 0, self::MAX_MARKDOWN_LENGTH).'…';
        }

        return $this->restore($markdown);
    }

    /**
     * Puts the characters replaced by placeholders back: as they are in code, escaped elsewhere.
     *
     * Every backtick still in $markdown delimits code (see markText()). An "@" that is not
     * strictly between two of them is escaped: it could be read as a mention.
     */
    private function restore(string $markdown): string
    {
        $markdown = (string) preg_replace_callback(
            '/^```\n[^`]*\n```$|(?<!`)`[^`\n]+`(?!`)/m',
            fn (array $m) => str_replace(self::CODE_AT_PLACEHOLDER, '@', $m[0]),
            $markdown
        );

        // The backslashes the converter left before each placeholder are counted: the character must
        // end up after an odd number of them (escaped), whatever context it came from.
        $characters = array_flip(self::PLACEHOLDERS) + [self::CODE_AT_PLACEHOLDER => '@'];

        return (string) preg_replace_callback(
            '/(\\\\*)([\x{E000}-\x{E009}])/u',
            // "&" needs no escaping in Flarum's Markdown: a backslash would be shown.
            fn (array $m) => $m[1].($characters[$m[2]] !== '&' && strlen($m[1]) % 2 === 0 ? '\\' : '').$characters[$m[2]],
            $markdown
        );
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

        // Addresses become links: escaping them as text would break them.
        $parts = $this->splitAddresses($text);

        foreach ($parts as $i => $part) {
            $parts[$i] = $i % 2 === 1 ? $this->link($part, $part) ?? $this->escapeMarkdown($part) : $this->escapeMarkdown($part);
        }

        return rtrim(implode('', $parts));
    }

    /**
     * Escapes plain text so it renders literally in Markdown.
     */
    public function escapeMarkdown(string $text): string
    {
        $text = (string) preg_replace('/([\\\\`*_\[\]<>~^|])/', '\\\\$1', $text);
        $text = $this->neutralizeMentions($text);

        // Block syntax only matters at the start of the text (headings, lists, quotes are escaped above).
        // In "10." the dot is escaped: a backslash before a digit would be shown.
        return (string) preg_replace('/^\s*(?:\K[#+-]|\d+\K\.)/', '\\\\$0', $text);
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
     * A Markdown image: "!" followed by link($alt, $url), or null when url($url) is null.
     */
    public function image(string $alt, ?string $url): ?string
    {
        $link = $this->link($alt, $url);

        return $link !== null ? '!'.$link : null;
    }

    /**
     * A Markdown link: "[" escapeMarkdown($text) "](" url($url) ")", or null when url($url) is null.
     */
    public function link(string $text, ?string $url): ?string
    {
        $url = $this->url($url);

        return $url === null ? null : '['.$this->escapeMarkdown($text).']('.$url.')';
    }

    /**
     * The address checked and encoded for a Markdown link or image, or null if it is not usable
     * (not http/https, invalid host). Not escaped as text: an "@" in it could be read as a mention.
     */
    public function url(?string $url): ?string
    {
        $url = $url === null ? null : $this->safeUrl($url, null);

        return $url === null ? null : str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }

    private function sanitize(string $html, ?string $baseUrl, bool $forMarkdown = false): string
    {
        $html = mb_strcut($html, 0, self::MAX_HTML_BYTES, 'UTF-8');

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

        if ($forMarkdown) {
            $this->flattenCode($xpath, $root);
            $this->linkAddresses($dom, $xpath, $root);
            $this->markText($xpath, $root);
        }

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }

        return trim($out);
    }

    /**
     * Keeps only the text of code blocks: the library would show the tags inside them
     * (syntax highlighting...), attributes included.
     */
    private function flattenCode(DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//br[ancestor::pre]', $root) ?: []) as $br) {
            $br->parentNode?->replaceChild(new DOMText("\n"), $br);
        }

        foreach (iterator_to_array($xpath->query('.//pre[not(ancestor::pre or ancestor::code)] | .//code[not(ancestor::pre or ancestor::code)]', $root) ?: []) as $code) {
            $code->textContent = $code->textContent;
        }
    }

    /**
     * Splits a text around its http(s) addresses: the odd entries are the addresses.
     * An address cut by "…" leads nowhere: it stays text.
     * At most 499 are linked: thousands of links in one text are very slow to convert.
     *
     * @return list<string>
     */
    private function splitAddresses(string $text): array
    {
        $parts = preg_split('~((?>'.self::URL_PATTERN.')(?!\S{0,100}…))~iu', $text, 500, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        foreach ($parts as $i => $part) {
            // "http://" left in the text would become a link running into what follows, a space stops it.
            if ($i % 2 === 0 && preg_match('~://\S*$~D', $part)) {
                $parts[$i] .= ' ';
            }
        }

        return $parts;
    }

    /**
     * Makes links of the addresses written as plain text: escaping them as text would break them.
     */
    private function linkAddresses(DOMDocument $dom, DOMXPath $xpath, DOMElement $root): void
    {
        foreach (iterator_to_array($xpath->query('.//text()[contains(., "://") and not(ancestor::a or ancestor::code or ancestor::pre)]', $root) ?: []) as $node) {
            $parts = $this->splitAddresses((string) $node->nodeValue);

            if ($parts === [$node->nodeValue]) {
                continue;
            }

            foreach ($parts as $i => $part) {
                $new = $dom->createTextNode($part);

                if ($i % 2 === 1 && ($url = $this->safeUrl($part, null)) !== null) {
                    $link = $dom->createElement('a');
                    $link->setAttribute('href', $url);
                    $link->appendChild($new);
                    $new = $link;
                }

                $node->parentNode?->insertBefore($new, $node);
            }

            $node->parentNode?->removeChild($node);
        }
    }

    /**
     * Replaces the special characters of the text by placeholders (see PLACEHOLDERS).
     */
    private function markText(DOMXPath $xpath, DOMElement $root): void
    {
        $isCode = 'ancestor::code or ancestor::pre';
        // restore() relies on backticks to find code: code that holds some gets no special treatment.
        $hasBackticks = $xpath->evaluate("count(.//text()[($isCode) and contains(., '`')])", $root) > 0;

        foreach (iterator_to_array($xpath->query(".//text()[$isCode]", $root) ?: []) as $node) {
            $node->nodeValue = $this->markAts((string) $node->nodeValue, $hasBackticks ? self::PLACEHOLDERS['@'] : self::CODE_AT_PLACEHOLDER);
        }

        foreach (iterator_to_array($xpath->query(".//text()[not($isCode)] | .//@alt | .//@title", $root) ?: []) as $node) {
            // Quotes only matter in attributes: [text](url "title"). The "@" that remain belong to email addresses.
            $keep = ['@' => '@'] + ($node instanceof DOMText ? ['"' => '"'] : []);
            $node->nodeValue = strtr($this->markAts((string) $node->nodeValue, self::PLACEHOLDERS['@']), $keep + self::PLACEHOLDERS);
        }
    }

    /**
     * Replaces each "@" that could start a mention (not right after a letter or digit).
     */
    private function markAts(string $text, string $placeholder): string
    {
        // A placeholder already in the feed could bring back any character.
        $text = (string) preg_replace('/[\x{E000}-\x{E009}]/u', '', $text);

        return (string) preg_replace('/(?<![A-Za-z0-9_])@/', $placeholder, $text);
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

        // Flarum refuses a percent-encoded host and shows the link as text: "é.com" needs its ASCII form.
        $host = rawurldecode($uri->getHost());
        $host = preg_match('/^[\x21-\x7E]*$/D', $host) ? $host : (string) idn_to_ascii($host);

        if (! in_array(strtolower($uri->getScheme()), ['http', 'https'], true) || ! preg_match('/^[a-z0-9._-]+$/iD', $host)) {
            return null;
        }

        return (string) $uri->withHost($host);
    }
}
