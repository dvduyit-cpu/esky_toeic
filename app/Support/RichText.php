<?php

namespace App\Support;

class RichText
{
    public static function render(?string $value): string
    {
        // Escape everything first; only formatting tags and allowlisted alignment values become markup.
        return preg_replace_callback(
            '~&lt;(/?)(p|br|div|strong|b|em|i|u|s|ul|ol|li|blockquote|h2|h3|table|thead|tbody|tr|th|td|sub|sup)(?:\s+align=&quot;(left|center|right|justify)&quot;)?\s*/?&gt;~i',
            fn ($match) => '<'.$match[1].strtolower($match[2]).(!empty($match[3]) ? ' align="'.strtolower($match[3]).'"' : '').'>',
            e($value ?? '')
        );
    }
}
