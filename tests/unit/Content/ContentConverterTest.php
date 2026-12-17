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
use s9e\TextFormatter\Configurator;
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
        // Flarum would refuse this link and read the mention in it.
        $this->assertNull($converter->link('x', "https://a\u{E000}.com/@admin"));
        $this->assertSame('http:// [x](https://e.com/@admin)', $converter->toMarkdown('http://<a href="https://e.com/@admin">x</a>'));
    }

    public function test_url_is_the_address_used_by_links_and_images(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('https://xn--9ca.com/a%20b%281%29', $converter->url(' https://é.com/a b(1) '));
        $this->assertNull($converter->url('javascript:alert(1)'));
        $this->assertNull($converter->url('/relative'));
        $this->assertNull($converter->url(''));
        $this->assertNull($converter->url(null));
        $this->assertSame('[x](https://xn--9ca.com/a%20b%281%29)', $converter->link('x', 'https://é.com/a b(1)'));
        $this->assertSame('![x](https://xn--9ca.com/a%20b%281%29)', $converter->image('x', 'https://é.com/a b(1)'));
        $this->assertNull($converter->image('x', 'ftp://e.com/a.png'));
    }

    public function test_huge_html_is_cut_before_it_is_converted(): void
    {
        $html = '<p>start</p>'.str_repeat(' ', ContentConverter::MAX_HTML_BYTES).'<p>end</p>';

        $this->assertSame('start', (new ContentConverter())->toMarkdown($html));
        $this->assertSame('start', (new ContentConverter())->toPlainText($html));
    }

    public function test_special_characters_are_shown_as_written(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('a \\<b\\> & c &amp; \\`tick\\` "q" x\\|y', $converter->toMarkdown('<p>a &lt;b&gt; &amp; c &amp;amp; `tick` "q" x|y</p>'));
        $this->assertSame('`a < b && c`', $converter->toMarkdown('<p><code>a &lt; b &amp;&amp; c</code></p>'));
        $this->assertSame('[x](https://e.com/?a=1&b=2 "say \\"hi\\" & go")', $converter->toMarkdown('<a href="https://e.com/?a=1&amp;b=2" title="say &quot;hi&quot; &amp; go">x</a>'));
    }

    public function test_subscript_and_superscript_signs_are_escaped(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('\\~5 and x\\^2', $converter->toMarkdown('<p>~5 and x^2</p>'));
        $this->assertSame('\\~5 and x\\^2', $converter->excerpt('<p>~5 and x^2</p>', 50));
    }

    public function test_accented_hosts_use_their_ascii_form(): void
    {
        $converter = new ContentConverter();

        $this->assertSame('[x](https://xn--9ca.com/@user)', $converter->toMarkdown('<a href="https://é.com/@user">x</a>'));
        $this->assertSame('x', $converter->toMarkdown('<a href="https://a%22b.com/@user">x</a>'));
    }

    public function test_at_signs_are_not_escaped_in_code_only(): void
    {
        $converter = new ContentConverter();

        $this->assertSame("`@param` then \\@admin", $converter->toMarkdown('<p><code>@param</code> then @admin</p>'));
        $this->assertSame("```\n@Override\n```\n\n\\@admin", $converter->toMarkdown('<pre><code>@Override</code></pre><p>@admin</p>'));
        // Backticks written in the text never open a code block.
        $this->assertSame('\\`\\@admin\\`', $converter->toMarkdown('<p>`@admin`</p>'));
        // Code holding backticks: the delimiters are ambiguous, "@" stays escaped everywhere.
        $this->assertSame('``a`b`` `\\@admin`', $converter->toMarkdown('<p><code>a`b</code> <code>@admin</code></p>'));
        // A code block cut by the length limit is not closed: "@" stays escaped.
        $cut = $converter->toMarkdown('<pre><code>@admin '.str_repeat('x', ContentConverter::MAX_MARKDOWN_LENGTH).'</code></pre>');
        $this->assertStringStartsWith("```\n\\@admin", $cut);
    }

    public function test_addresses_written_as_text_become_links(): void
    {
        $converter = new ContentConverter();
        $expected = 'See [https://x.com/\\@user/a\\_b?c=1&d=2](https://x.com/@user/a_b?c=1&d=2), ok.';

        $this->assertSame($expected, $converter->toMarkdown('<p>See https://x.com/@user/a_b?c=1&amp;d=2, ok.</p>'));
        $this->assertSame($expected, $converter->excerpt('<p>See https://x.com/@user/a_b?c=1&amp;d=2, ok.</p>', 200));
        $this->assertSame('[https://x.com/\\@user](https://x.com/@user)', $converter->toMarkdown('<a href="https://x.com/@user">https://x.com/@user</a>'));
        $this->assertSame('`https://x.com/a_b`', $converter->toMarkdown('<code>https://x.com/a_b</code>'));
        $this->assertStringNotContainsString('](', $converter->excerpt('<p>Read https://x.com/a/very/long/address now</p>', 20), 'A cut address is not linked.');
    }

    public function test_only_the_text_of_code_is_kept(): void
    {
        $converter = new ContentConverter();

        $this->assertSame("```\necho 1;\necho 2;\n```", $converter->toMarkdown('<pre><code><span class="k">echo</span> 1;<br>echo 2;</code></pre>'));
        // An attribute must not bring a backtick that closes the code, letting a mention out.
        $this->assertSame('`x @admin`', $converter->toMarkdown('<code>x<a href="https://x.com" title="`"> @admin</a></code>'));
        // Nor may a placeholder of the converter hidden in the feed.
        $this->assertSame('`x @admin`', $converter->toMarkdown('<code>x&#xE004; @admin</code>'));
        // Not an address: it would not be read as a link, so neither must "@" be left as it is.
        $this->assertSame('http:///\\@admin', $converter->excerpt('http:///@admin', 50));
    }

    public function test_block_syntax_at_the_start_is_shown_as_written(): void
    {
        $converter = new ContentConverter();

        // The plugins Flarum uses for Markdown.
        $configurator = new Configurator();
        $configurator->rootRules->enableAutoLineBreaks();
        $configurator->Escaper;
        $configurator->Litedown;
        ['parser' => $parser, 'renderer' => $renderer] = $configurator->finalize();
        $render = fn (string $markdown): string => $renderer->render($parser->parse($markdown));

        foreach (['10. Dix astuces', '3.5 millions', '# Title', '+ plus', '- minus'] as $text) {
            $this->assertSame("<p>$text</p>", $render($converter->escapeMarkdown($text)));
            $this->assertSame("<p><a href=\"https://e.com/\">$text</a></p>", $render((string) $converter->link($text, 'https://e.com/')));
        }
    }
}
