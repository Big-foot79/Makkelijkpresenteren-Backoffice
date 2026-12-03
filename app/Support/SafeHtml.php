<?php

namespace App\Support;

/** HTML that goes to the shop: only the given tags, no attributes except a safe href on links. */
class SafeHtml
{
    public static function clean(string $html, array $tags = ['h2', 'h3', 'p', 'ul', 'ol', 'li', 'strong', 'em', 'a', 'br']): string
    {
        $html = strip_tags($html, '<'.implode('><', $tags).'>');

        // Every attribute goes; a link keeps an http(s) href and always opens in a new tab.
        return preg_replace_callback('/<([a-z0-9]+)(\s[^>]*)?>/i', function ($m) {
            $tag = strtolower($m[1]);

            if ($tag !== 'a') {
                return "<{$tag}>";
            }

            return preg_match('/href\s*=\s*"(https?:\/\/[^"]*)"/i', $m[2] ?? '', $href)
                ? '<a href="'.e(html_entity_decode($href[1])).'" target="_blank" rel="noopener">'
                : '<a>';
        }, $html);
    }
}
