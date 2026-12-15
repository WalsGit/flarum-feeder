<?php

/*
 * This file is part of walsgit/flarum-feeder.
 *
 * Copyright (c) 2026 Wa!id.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace Walsgit\Feeder\Tests\unit\Content;

use Flarum\Testing\unit\TestCase;
use Walsgit\Feeder\Content\ContentConverter;

class ContentConverterTest extends TestCase
{
    public function test_markdown_is_sanitized(): void
    {
        $markdown = (new ContentConverter())->toMarkdown(
            '<h2 onclick="steal()">Title</h2><p style="color:red">Text <b>bold</b> <a href="javascript:alert(1)">bad</a> '
            .'<a href="/rel">good</a><script>alert(2)</script><img src="data:image/png;base64,AA"><img src="/i.png" alt="pic"></p>'
            .'<iframe src="https://evil.test"></iframe><form><input value="x"></form><div><span>kept</span></div>',
            'https://example.com/post'
        );

        $this->assertStringContainsString('## Title', $markdown);
        $this->assertStringContainsString('**bold**', $markdown);
        $this->assertStringContainsString('[good](https://example.com/rel)', $markdown);
        $this->assertStringContainsString('![pic](https://example.com/i.png)', $markdown);
        $this->assertStringContainsString('kept', $markdown);

        foreach (['javascript', 'alert', 'steal', 'data:', 'evil.test', 'color:red', '<'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $markdown);
        }
    }

    public function test_excerpt_is_plain_cut_and_escaped(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('One two', $converter->excerpt('<p>One</p><p>two</p>', 50));
        $this->assertSame('\# Title \*star\* \[x\]…', $converter->excerpt('<p># Title *star* [x]</p><p>second paragraph</p>', 20));
        $this->assertSame('', $converter->excerpt('<script>alert(1)</script>', 50));
    }

    public function test_mentions_are_neutralized_but_links_and_emails_kept(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('hi \\@admin, mail a@b.com', $converter->escapeMarkdown('hi @admin, mail a@b.com'));
        $this->assertSame('é\\@x', $converter->escapeMarkdown('é@x'), 'Mentions match after any non-ASCII-word character.');
        // An escaped backslash before "@" must not count as escaping the "@".
        $this->assertSame('x\\\\\\@admin', $converter->escapeMarkdown('x\\@admin'));
        $this->assertSame(
            'Ping \\@"Staff"#g4 and [\\@user](https://x.com/@user) ![\\@alt](https://x.com/i.png)',
            $converter->toMarkdown('<p>Ping @"Staff"#g4 and <a href="https://x.com/@user">@user</a> <img src="https://x.com/i.png" alt="@alt"></p>')
        );
    }

    public function test_links_are_http_only(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('[A \[b\]](https://ex.com/a%20b%281%29)', $converter->link('A [b]', 'https://ex.com/a b(1)'));
        $this->assertNull($converter->link('x', 'javascript:alert(1)'));
        $this->assertNull($converter->link('x', null));
    }

    public function test_huge_html_is_cut_before_it_is_converted(): void
    {
        $html = '<p>start</p>'.str_repeat(' ', ContentConverter::MAX_HTML_BYTES).'<p>end</p>';

        $this->assertSame('start', (new ContentConverter())->toMarkdown($html));
        $this->assertSame('start', (new ContentConverter())->toPlainText($html));
    }
}
