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
use Walsgit\Feeder\Data\FeedItemMedia;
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

    /**
     * @return list<array{string, string, ?string}> kind, url, MIME type
     */
    private function media(FeedItemData $item): array
    {
        return array_map(fn (FeedItemMedia $media) => [$media->kind, $media->url, $media->mimeType], $item->media);
    }

    /**
     * @param list<array{string, string, ?string}> $expected
     */
    #[DataProvider('mediaSources')]
    public function test_media_are_read_from_each_source(string $guid, array $expected): void
    {
        $items = array_column($this->parse('media.xml'), null, 'guid');

        $this->assertSame($expected, $this->media($items[$guid]));
    }

    /**
     * @return iterable<string, array{string, list<array{string, string, ?string}>}>
     */
    public static function mediaSources(): iterable
    {
        yield 'all the enclosures' => ['enclosures', [
            ['audio', 'https://example.com/episode', 'audio/mpeg'],
            ['video', 'https://example.com/clip.MP4?x=1', 'application/octet-stream'],
            ['image', 'https://example.com/photo.jpg', null],
            ['file', 'https://example.com/doc.pdf', 'application/pdf'],
        ]];
        yield 'Media RSS, in a group or not' => ['media-rss', [
            ['video', 'https://example.com/stream', null],
            ['audio', 'https://example.com/sound', 'audio/ogg'],
            ['image', 'https://example.com/small.jpg?width=140', null],
            ['image', 'https://example.com/thumb', null],
            ['image', 'https://example.com/group-thumb.jpg', null],
        ]];
        yield 'media:player of a media:content without URL (Vimeo)' => ['player', [
            ['video', 'https://player.vimeo.com/video/123?h=abc', null],
            ['image', 'https://example.com/vimeo.jpg', null],
        ]];
        yield 'a thumbnail is always an image' => ['thumbnail', [
            ['image', 'https://example.com/preview.mp4', null],
        ]];
        yield 'HTML tags' => ['html', [
            ['image', 'https://example.com/inline.png', null],
            ['video', 'https://example.com/movie', null],
            ['image', 'https://example.com/poster.jpg', null],
            ['video', 'https://example.com/a.webm', 'video/webm'],
            ['video', 'https://example.com/a.mp4', 'video/mp4'],
            ['audio', 'https://example.com/a.ogg', null],
            ['image', 'https://example.com/picture.jpg', null],
        ]];
        yield 'iframes of known video players only' => ['iframes', [
            ['video', 'https://www.youtube.com/embed/abc?rel=0', null],
            ['video', 'https://www.youtube-nocookie.com/embed/def', null],
            ['video', 'https://player.vimeo.com/video/123', null],
            ['video', 'https://www.dailymotion.com/embed/video/x1', null],
        ]];
        yield 'duplicates: the first wins, unless its kind was unknown' => ['duplicates', [
            ['video', 'https://example.com/v/1#t=10', null],
            ['image', 'https://example.com/a.jpg', 'image/jpeg'],
        ]];
        yield 'only http(s) URLs' => ['unsafe', []];
        yield 'no media' => ['none', []];
    }

    public function test_atom_enclosures_content_and_summary_give_media(): void
    {
        [$item] = $this->parse('media-atom.xml');

        $this->assertSame([
            ['audio', 'https://example.com/episode.mp3', 'audio/mpeg'],
            ['file', 'https://example.com/notes.pdf', 'application/pdf'],
            ['image', 'https://example.com/content.jpg', null],
            ['image', 'https://example.com/summary.jpg', null],
        ], $this->media($item));
    }

    public function test_a_youtube_entry_is_a_video_although_announced_as_flash(): void
    {
        [$item] = $this->parse('youtube.xml');

        $this->assertSame([
            ['video', 'https://www.youtube.com/v/abcdefghijk?version=3', 'application/x-shockwave-flash'],
            ['image', 'https://i2.ytimg.com/vi/abcdefghijk/hqdefault.jpg', null],
        ], $this->media($item));
        $this->assertSame('https://i2.ytimg.com/vi/abcdefghijk/hqdefault.jpg', $item->imageUrl);
    }

    public function test_the_media_cap_of_a_kind_never_hides_another_kind(): void
    {
        $images = implode('', array_map(fn (int $i) => "<img src=\"/$i.jpg\">", range(1, 30)));
        $xml = '<rss version="2.0"><channel><title>t</title><item><title>i</title><guid>g</guid>'
            ."<description><![CDATA[$images<video src=\"/v.mp4\"></video>]]></description></item></channel></rss>";

        [$item] = (new FeedParser())->parse($xml, 'https://example.com/feed');

        $kinds = array_count_values(array_column($item->media, 'kind'));
        $this->assertSame(['image' => FeedParser::MAX_MEDIA_PER_KIND, 'video' => 1], $kinds);
        $this->assertSame('https://example.com/1.jpg', $item->media[0]->url);
    }

    public function test_media_do_not_change_the_content_hash(): void
    {
        $item = array_column($this->parse('media.xml'), null, 'guid')['enclosures'];

        $this->assertSame(hash('sha256', "Enclosures\n"), $item->contentHash);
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

    public function test_the_content_hash_changes_with_the_summary_alone(): void
    {
        $xml = (string) file_get_contents(__DIR__.'/../../fixtures/feeds/rss2.xml');
        $changed = str_replace('Short &lt;em&gt;summary', 'New &lt;em&gt;summary', $xml);
        $parser = new FeedParser();

        $before = $parser->parse($xml, 'https://example.com/feed.xml');
        $after = $parser->parse($changed, 'https://example.com/feed.xml');

        $this->assertSame($before[0]->contentHtml, $after[0]->contentHtml);
        $this->assertNotSame($before[0]->contentHash, $after[0]->contentHash);
        $this->assertSame($before[1]->contentHash, $after[1]->contentHash);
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
