<?php

namespace Tests\Unit;

use App\Support\RichText;
use PHPUnit\Framework\TestCase;

class RichTextTest extends TestCase
{
    public function test_formatting_survives_without_enabling_scripts_or_attributes(): void
    {
        $this->assertSame('<p><strong>Question</strong></p>', RichText::render('<p><strong>Question</strong></p>'));
        $this->assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', RichText::render('<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<img', RichText::render('<img src=x onerror=alert(1)>'));
        $this->assertStringNotContainsString('<p onclick', RichText::render('<p onclick=alert(1)>Text</p>'));
        $this->assertSame('<p align="center">Title</p>', RichText::render('<p align="center">Title</p>'));
        $this->assertStringNotContainsString('<p align=', RichText::render('<p align="center" onclick="alert(1)">Title</p>'));
        $this->assertSame('A &amp; B &lt; C', RichText::render('A & B < C'));
    }
}
