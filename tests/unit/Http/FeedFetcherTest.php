<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\unit\Http;

use Flarum\Testing\unit\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Walsgit\Feeder\Http\FeedFetcher;
use Walsgit\Feeder\Http\FeedFetchException;

class FeedFetcherTest extends TestCase
{
    // A public IP literal: no DNS lookup, and the mock handler never touches the network.
    private const PUBLIC_URL = 'https://93.184.215.14/feed.xml';

    /**
     * @param list<Response> $responses
     */
    private function fetcher(array $responses, ?MockHandler &$mock = null): FeedFetcher
    {
        $mock = new MockHandler($responses);

        return new FeedFetcher(new Client(['handler' => HandlerStack::create($mock)]));
    }

    #[DataProvider('refusedUrls')]
    public function test_refused_urls_are_never_requested(string $url): void
    {
        $fetcher = $this->fetcher([new Response(200, [], '<rss/>')], $mock);

        try {
            $fetcher->fetch($url);
            $this->fail('The URL must be refused.');
        } catch (FeedFetchException) {
            $this->assertCount(1, $mock, 'The URL must not be requested.');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'loopback' => ['http://127.0.0.1/feed'],
            'localhost' => ['http://localhost/feed'],
            'private' => ['http://10.1.2.3/feed'],
            'private 192.168' => ['http://192.168.1.1/feed'],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data'],
            'ipv6 loopback' => ['http://[::1]/feed'],
            'ipv4 mapped ipv6' => ['http://[::ffff:127.0.0.1]/feed'],
            'nat64 private' => ['http://[64:ff9b::7f00:1]/feed'],
            'other port' => ['http://93.184.215.14:8080/feed'],
            'ftp' => ['ftp://93.184.215.14/feed'],
            'file' => ['file:///etc/passwd'],
            'credentials' => ['https://user:pass@93.184.215.14/feed'],
            'no host' => ['https:///feed'],
        ];
    }

    public function test_feed_is_downloaded_with_its_cache_headers(): void
    {
        $result = $this->fetcher([new Response(200, ['ETag' => '"v2"', 'Last-Modified' => 'Mon, 30 Nov 2026 10:00:00 GMT'], '<rss/>')])
            ->fetch(self::PUBLIC_URL);

        $this->assertFalse($result->isNotModified());
        $this->assertSame('<rss/>', $result->body);
        $this->assertSame('"v2"', $result->etag);
        $this->assertSame('Mon, 30 Nov 2026 10:00:00 GMT', $result->lastModified);
    }

    public function test_conditional_request_and_not_modified(): void
    {
        $fetcher = $this->fetcher([new Response(304)], $mock);
        $result = $fetcher->fetch(self::PUBLIC_URL, '"v1"', 'Sun, 29 Nov 2026 10:00:00 GMT');

        $request = $mock->getLastRequest();
        $this->assertSame('"v1"', $request?->getHeaderLine('If-None-Match'));
        $this->assertSame('Sun, 29 Nov 2026 10:00:00 GMT', $request?->getHeaderLine('If-Modified-Since'));

        $this->assertTrue($result->isNotModified());
        $this->assertSame('"v1"', $result->etag, 'The previous validators are kept on a 304.');
    }

    public function test_no_conditional_headers_on_first_fetch(): void
    {
        $this->fetcher([new Response(200, [], '<rss/>')], $mock)->fetch(self::PUBLIC_URL);

        $this->assertFalse($mock->getLastRequest()?->hasHeader('If-None-Match'));
        $this->assertFalse($mock->getLastRequest()?->hasHeader('If-Modified-Since'));
    }

    public function test_redirects_are_checked_at_every_hop(): void
    {
        $result = $this->fetcher([
            new Response(301, ['Location' => 'https://93.184.215.15/moved.xml']),
            new Response(200, [], '<rss/>'),
        ])->fetch(self::PUBLIC_URL);
        $this->assertSame('<rss/>', $result->body);

        $fetcher = $this->fetcher([
            new Response(302, ['Location' => 'http://127.0.0.1/admin']),
            new Response(200, [], 'secret'),
        ], $mock);

        try {
            $fetcher->fetch(self::PUBLIC_URL);
            $this->fail('The redirect target must be refused.');
        } catch (FeedFetchException) {
            $this->assertCount(1, $mock, 'The redirect target must not be requested.');
        }
    }

    public function test_too_many_redirects_fail(): void
    {
        $redirect = new Response(302, ['Location' => self::PUBLIC_URL]);

        $this->expectException(FeedFetchException::class);
        $this->expectExceptionMessage('Too many redirects');

        $this->fetcher([$redirect, $redirect, $redirect, $redirect, new Response(200, [], '<rss/>')])->fetch(self::PUBLIC_URL);
    }

    /**
     * @return array<string, array{Response}>
     */
    public static function failingResponses(): array
    {
        return [
            'not found' => [new Response(404, [], 'not found')],
            'server error' => [new Response(500)],
            'empty body' => [new Response(200, [], '  ')],
            'too large' => [new Response(200, ['Content-Length' => (string) (FeedFetcher::MAX_BYTES + 1)], 'x')],
        ];
    }

    public function test_http_errors_have_a_readable_message(): void
    {
        $this->expectExceptionMessage('HTTP error 404');

        $this->fetcher([new Response(404)])->fetch(self::PUBLIC_URL);
    }

    #[DataProvider('failingResponses')]
    public function test_failures_throw(Response $response): void
    {
        $this->expectException(FeedFetchException::class);

        $this->fetcher([$response])->fetch(self::PUBLIC_URL);
    }

    /**
     * curl decodes these spellings into another name than the one that was resolved and checked,
     * and would then connect without the IP pinning.
     */
    #[DataProvider('ambiguousHosts')]
    public function test_ambiguous_host_names_are_refused_before_any_lookup(string $host): void
    {
        $fetcher = $this->fetcher([new Response(302, ['Location' => "http://$host/feed"]), new Response(200, [], 'secret')], $mock);

        try {
            $fetcher->fetch(self::PUBLIC_URL);
            $this->fail('The host name must be refused.');
        } catch (FeedFetchException $e) {
            $this->assertSame('Invalid host name', $e->getMessage());
            $this->assertCount(1, $mock, 'The target must not be requested.');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ambiguousHosts(): array
    {
        return [
            'percent-encoded dot' => ['internal%2eexample.com'],
            'ideographic full stop' => ["internal\u{3002}example.com"],
            'full-width letters' => ["\u{FF49}nternal.example.com"],
        ];
    }

    public function test_oversized_cache_headers_are_ignored(): void
    {
        $result = $this->fetcher([new Response(200, ['ETag' => str_repeat('e', 256), 'Last-Modified' => str_repeat('m', 65)], '<rss/>')])
            ->fetch(self::PUBLIC_URL);

        $this->assertSame('<rss/>', $result->body);
        $this->assertNull($result->etag);
        $this->assertNull($result->lastModified);
    }
}
