<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_keeps_allowed_formatting_and_renames_like_the_frontend(): void
    {
        $this->assertSame('<p>a <strong>b</strong> <em>c</em> <u>d</u></p><p>e</p>', HtmlSanitizer::clean('<p>a <b>b</b> <i>c</i> <u>d</u></p><div>e</div>'));
        $this->assertSame('<ul><li>one</li></ul><h3>T</h3><blockquote>q</blockquote>', HtmlSanitizer::clean('<ul><li>one</li></ul><h3>T</h3><blockquote>q</blockquote>'));
    }

    public function test_strips_scripts_handlers_and_unsafe_links(): void
    {
        $out = HtmlSanitizer::clean('<p style="x" onmouseover="y">t<script>evil()</script><iframe src="//x"></iframe></p><a href=" JaVaScRiPt:alert(1)">x</a><a href="mailto:a@b.c">m</a>');
        $this->assertSame('<p>t</p><a>x</a><a href="mailto:a@b.c" target="_blank" rel="noopener noreferrer">m</a>', $out);
    }

    public function test_unknown_elements_keep_their_text_and_text_is_escaped(): void
    {
        $this->assertSame('<p>hello world &lt;tag&gt;</p>', HtmlSanitizer::clean('<p><span class="x">hello</span> <font>world</font> &lt;tag&gt;</p>'));
        $this->assertSame('', HtmlSanitizer::clean('   '));
        $this->assertSame('ünïcødé ✓', HtmlSanitizer::clean('ünïcødé ✓'));
    }
}
