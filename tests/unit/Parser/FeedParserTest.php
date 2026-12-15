<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\unit\Parser;

use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Walsgit\Feeder\Data\FeedItemData;
use Walsgit\Feeder\Parser\FeedParseException;
use Walsgit\Feeder\Parser\FeedParser;

class FeedParserTest extends TestCase
{
    /**
     * @return list<FeedItemData>
     */
    private function parse(string $fixture, string $feedUrl = 'https://example.com/feed.xml'): array
    {
        return (new FeedParser())->parse((string) file_get_contents(__DIR__."/../../fixtures/feeds/$fixture"), $feedUrl);
    }

    public function test_rss2_entries_are_normalized(): void
    {
        [$first, $second, $third] = $this->parse('rss2.xml');

        $this->assertSame('urn:example:1', $first->guid);
        $this->assertSame(hash('sha256', 'urn:example:1'), $first->guidHash);
        $this->assertSame('First & bold post', $first->title);
        $this->assertSame('https://example.com/posts/first#comments', $first->url);
        $this->assertSame('Jane Doe', $first->author);
        $this->assertStringContainsString('<script>', (string) $first->contentHtml, 'HTML stays raw: sanitizing is done at publication.');
        $this->assertSame('Short <em>summary</em>', $first->summaryHtml);
        $this->assertSame('https://example.com/images/first.jpg', $first->imageUrl);
        $this->assertSame(['News', 'Tech'], $first->categories);
        $this->assertSame('2026-11-30T10:00:00+00:00', $first->publishedAt?->format(DATE_ATOM));
        $this->assertSame(64, strlen($first->contentHash));

        $this->assertSame('https://example.com/posts/second', $second->url, 'Relative links are resolved against the feed URL.');
        $this->assertNull($second->publishedAt, 'An invalid date is treated as missing.');

        $this->assertNull($third->url, 'Only http(s) links are kept.');
    }

    public function test_item_images_come_from_media_rss_or_the_first_image_of_the_content(): void
    {
        [$media, $thumbnail, $inline, $none] = $this->parse('images.xml');

        $this->assertSame('https://example.com/images/media.jpg', $media->imageUrl, 'Media RSS wins over inline images; non-images are skipped.');
        $this->assertSame('https://example.com/thumb.jpg', $thumbnail->imageUrl);
        $this->assertSame('https://example.com/uploads/a.webp?w=1&h=2', $inline->imageUrl, 'The first http(s) image of the description.');
        $this->assertNull($none->imageUrl);
    }

    public function test_rss1_is_supported(): void
    {
        [$item] = $this->parse('rss1.xml', 'https://example.org/rss');

        $this->assertSame('RDF item', $item->title);
        $this->assertSame('https://example.org/a', $item->url);
        $this->assertSame('https://example.org/a', $item->guid);
        $this->assertSame('2026-11-29T08:30:00+00:00', $item->publishedAt?->format(DATE_ATOM));
    }

    public function test_atom_is_supported(): void
    {
        [$item] = $this->parse('atom.xml', 'https://example.net/atom');

        $this->assertSame('tag:example.net,2026:entry-1', $item->guid);
        $this->assertSame('Atom entry', $item->title);
        $this->assertSame('https://example.net/entry-1', $item->url);
        $this->assertSame('John Smith', $item->author);
        $this->assertSame('<p>Atom content</p>', $item->contentHtml);
        $this->assertSame('Atom summary', $item->summaryHtml);
        $this->assertSame(['php'], $item->categories);
        $this->assertSame('2026-11-28T09:00:00+00:00', $item->publishedAt?->format(DATE_ATOM));
        $this->assertSame('2026-11-30T11:00:00+00:00', $item->updatedAt?->format(DATE_ATOM));
    }

    public function test_undeclared_html_entities_are_accepted(): void
    {
        [$item] = $this->parse('html-entities.xml');

        $this->assertSame("L\u{2019}appel d\u{2019}offres & le \u{AB} match \u{BB}", $item->title);
        $this->assertSame('Café <b>ok</b>', $item->summaryHtml);
    }

    public function test_items_without_guid_fall_back_to_the_normalized_link(): void
    {
        $items = $this->parse('no-guid.xml');

        $this->assertCount(1, $items, 'An item with neither guid nor link is skipped.');
        $this->assertSame('https://example.com/Posts/Only', $items[0]->guid);
    }

    public function test_the_content_hash_changes_with_the_content(): void
    {
        [$first, $second] = $this->parse('rss2.xml');

        $this->assertNotSame($first->contentHash, $second->contentHash);
        $this->assertSame($first->contentHash, $this->parse('rss2.xml')[0]->contentHash);
    }

    public function test_long_titles_are_capped(): void
    {
        $xml = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title><link>https://example.com/</link><description>d</description>'
            .'<item><title>'.str_repeat('a', 400).'</title><guid>urn:long</guid></item></channel></rss>';

        [$item] = (new FeedParser())->parse($xml, 'https://example.com/');

        $this->assertSame(FeedParser::MAX_TITLE_LENGTH, mb_strlen($item->title));
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_documents_are_rejected(string $fixture): void
    {
        $this->expectException(FeedParseException::class);

        $this->parse($fixture);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDocuments(): array
    {
        return [
            'malformed XML' => ['malformed.xml'],
            'DOCTYPE with external entity (XXE)' => ['doctype-xxe.xml'],
        ];
    }

    public function test_non_feed_documents_are_rejected(): void
    {
        $this->expectException(FeedParseException::class);

        (new FeedParser())->parse('<html><body>Not a feed</body></html>', 'https://example.com/');
    }

    public function test_only_the_first_entries_of_a_huge_feed_are_read(): void
    {
        $entries = implode('', array_map(fn (int $i) => "<item><guid>id-$i</guid></item>", range(1, FeedParser::MAX_ITEMS + 50)));
        $xml = "<rss version=\"2.0\"><channel><title>t</title><link>https://example.com</link><description>d</description>$entries</channel></rss>";

        $items = (new FeedParser())->parse($xml, 'https://example.com/feed.xml');

        $this->assertCount(FeedParser::MAX_ITEMS, $items);
        $this->assertSame('id-1', $items[0]->guid);
    }

    public function test_a_document_with_too_many_elements_is_refused(): void
    {
        $xml = '<rss version="2.0"><channel><title>t</title><link>https://example.com</link><description>d</description>'
            .str_repeat('<x/>', 30001).'<item><guid>a</guid></item></channel></rss>';

        $this->expectException(FeedParseException::class);
        $this->expectExceptionMessage('Feed too complex');

        (new FeedParser())->parse($xml, 'https://example.com/feed.xml');
    }

    public function test_extra_atom_entries_are_dropped_and_the_text_is_kept(): void
    {
        $entries = str_repeat('<entry><id>urn:é</id><title>Été &rsquo;26</title></entry>', FeedParser::MAX_ITEMS + 1);
        $xml = "<feed xmlns=\"http://www.w3.org/2005/Atom\"><title>t</title><id>x</id><updated>2026-01-01T00:00:00Z</updated>$entries</feed>";

        $items = (new FeedParser())->parse($xml, 'https://example.com/feed.xml');

        $this->assertCount(FeedParser::MAX_ITEMS, $items);
        $this->assertSame('Été ’26', $items[0]->title);
    }
}
