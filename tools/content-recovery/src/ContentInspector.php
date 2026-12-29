<?php

declare(strict_types=1);

namespace ProgerBlog\Recovery;

/**
 * Checks and sanitizes article markup with the WordPress block parser and KSES.
 *
 * Source code samples survive: in "proger-blog/code" they are a JSON string that
 * the theme prints through esc_html(), elsewhere they are HTML entities. Neither
 * is live markup, so neither matches the patterns below.
 */
final class ContentInspector
{
    /** Markup that has no place in an article. A match blocks the automatic import. */
    private const LIVE_CODE = [
        'script element' => '/<script[\s>\/]/i',
        'PHP open tag' => '/<\?(?:php|=)/i',
        'embedded document' => '/<(?:iframe|object|embed|frame|frameset|applet)[\s>\/]/i',
        'form element' => '/<(?:form|input|textarea|select)[\s>\/]/i',
        'document-level element' => '/<(?:base|meta|link|style|svg|math|template|noscript)[\s>\/]/i',
        'event handler attribute' => '/<[a-z][^>]*[\s"\'\/]on[a-z]{3,}\s*=/i',
        'script URL' => '/(?:href|src|action|formaction|srcdoc|xlink:href)\s*=\s*["\']?\s*(?:javascript|vbscript|data:(?!image\/(?:png|jpe?g|gif|webp)))/i',
        'hidden content' => '/style\s*=\s*["\'][^"\']*(?:display\s*:\s*none|visibility\s*:\s*hidden|font-size\s*:\s*0(?![.\d])|(?:left|top|text-indent)\s*:\s*-\d{3,})/i',
    ];

    private const CODE_BLOCK_ATTRIBUTES = [
        'content' => 'is_string', 'language' => 'is_string', 'filename' => 'is_string',
        'showLineNumbers' => 'is_bool', 'align' => 'is_string', 'className' => 'is_string',
    ];

    private const REVIEW_BLOCKS = ['core/html', 'core/shortcode', 'core/legacy-widget'];

    /**
     * @return array{content: string, blocking: list<string>, notes: list<string>, hosts: list<string>}
     */
    public function inspect(string $content): array
    {
        $findings = ['blocking' => [], 'notes' => []];

        if (!mb_check_encoding($content, 'UTF-8')) {
            return ['content' => '', 'blocking' => ['invalid UTF-8'], 'notes' => [], 'hosts' => []];
        }

        $changed = false;
        $blocks = array_map(
            function (array $block) use (&$findings, &$changed): array {
                return $this->cleanBlock($block, $findings, $changed);
            },
            parse_blocks($content),
        );

        // Untouched articles keep their exact original bytes.
        $clean = $changed ? serialize_blocks($blocks) : $content;
        if ($changed) {
            $findings['notes'][] = 'sanitizer changed the markup';
        }

        if (preg_match_all('/^\[(\/?[a-z][\w-]*)/mi', wp_strip_all_tags($content), $m) > 0) {
            $findings['notes'][] = 'possible shortcodes: ' . implode(', ', array_slice(array_unique($m[1]), 0, 10));
        }

        return [
            'content' => $clean,
            'blocking' => array_values(array_unique($findings['blocking'])),
            'notes' => array_values(array_unique($findings['notes'])),
            'hosts' => $this->externalHosts($clean),
        ];
    }

    public function plainText(string $value): string
    {
        return trim(wp_kses(wp_check_invalid_utf8($value), []));
    }

    /**
     * @param array<string, mixed> $block
     * @param array{blocking: list<string>, notes: list<string>} $findings
     * @return array<string, mixed>
     */
    private function cleanBlock(array $block, array &$findings, bool &$changed): array
    {
        $name = $block['blockName'];

        if ($name === 'proger-blog/code') {
            return $this->cleanCodeBlock($block, $findings, $changed);
        }

        if ($name !== null && $name !== 'proger-blog/toc' && !str_starts_with($name, 'core/')) {
            $findings['blocking'][] = "unknown block $name";
        } elseif (in_array($name, self::REVIEW_BLOCKS, true)) {
            $findings['blocking'][] = "block $name requires review";
        }

        foreach ($block['innerContent'] as $i => $html) {
            if (!is_string($html)) {
                continue;
            }
            foreach (self::LIVE_CODE as $label => $pattern) {
                if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) === 1) {
                    $findings['blocking'][] = $label . ': ' . $this->excerpt($html, $m[0][1]);
                }
            }

            $clean = wp_kses_post($html);
            if (!$this->sameMarkup($html, $clean)) {
                $block['innerContent'][$i] = $clean;
                $changed = true;
            }
        }

        $attributes = (array) $block['attrs'];
        $cleanAttributes = filter_block_kses_value($attributes, 'post');
        if ($cleanAttributes !== $attributes) {
            $encoded = (string) wp_json_encode($attributes, JSON_UNESCAPED_SLASHES);
            foreach (self::LIVE_CODE as $label => $pattern) {
                if (preg_match($pattern, stripslashes($encoded)) === 1) {
                    $findings['blocking'][] = "$label in attributes of " . ($name ?? 'classic content');
                }
            }
            $block['attrs'] = $cleanAttributes;
            $changed = true;
        }

        foreach ($block['innerBlocks'] as $i => $inner) {
            $block['innerBlocks'][$i] = $this->cleanBlock($inner, $findings, $changed);
        }

        return $block;
    }

    /**
     * @param array<string, mixed> $block
     * @param array{blocking: list<string>, notes: list<string>} $findings
     * @return array<string, mixed>
     */
    private function cleanCodeBlock(array $block, array &$findings, bool &$changed): array
    {
        $attributes = [];
        foreach ((array) $block['attrs'] as $key => $value) {
            if (isset(self::CODE_BLOCK_ATTRIBUTES[$key]) && (self::CODE_BLOCK_ATTRIBUTES[$key])($value)) {
                // "content" is the sample itself and is kept byte for byte.
                $attributes[$key] = is_string($value) && $key !== 'content' ? sanitize_text_field($value) : $value;
            }
        }

        if ($attributes !== $block['attrs']) {
            $findings['notes'][] = 'unexpected attributes removed from a code block';
            $block['attrs'] = $attributes;
            $changed = true;
        }
        if (trim((string) $block['innerHTML']) !== '' || $block['innerBlocks'] !== []) {
            $findings['blocking'][] = 'code block carries extra markup';
            $block = array_merge($block, ['innerHTML' => '', 'innerContent' => [], 'innerBlocks' => []]);
            $changed = true;
        }

        return $block;
    }

    /** KSES also normalizes entities, quotes and spacing: that is not a change. */
    private function sameMarkup(string $before, string $after): bool
    {
        $normalize = static function (string $html): string {
            $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $html = str_replace("'", '"', $html);
            $html = (string) preg_replace('/;?\s*"/', '"', $html);

            return (string) preg_replace('/\s+|\s*\/(?=>)/', '', $html);
        };

        return $before === $after || $normalize($before) === $normalize($after);
    }

    /** @return list<string> */
    private function externalHosts(string $content): array
    {
        preg_match_all('#(?:href|src)\s*=\s*["\'](?:https?:)?//([^/"\'?\#\s]+)#i', $content, $m);
        $hosts = array_unique(array_map('strtolower', $m[1]));
        sort($hosts);

        return $hosts;
    }

    private function excerpt(string $html, int $offset): string
    {
        $part = mb_strcut($html, max(0, $offset - 20), 120, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $part));
    }
}
