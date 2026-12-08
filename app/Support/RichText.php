<?php

namespace App\Support;

class RichText
{
    public static function render(?string $value): string
    {
        // Escape everything first; only attribute-free formatting tags become markup.
        return preg_replace_callback(
            '~&lt;(/?)(p|br|div|strong|b|em|i|u|s|ul|ol|li|blockquote|h2|h3|table|thead|tbody|tr|th|td|sub|sup)\s*/?&gt;~i',
            fn ($match) => '<'.$match[1].strtolower($match[2]).'>',
            e($value ?? '')
        );
    }
}
