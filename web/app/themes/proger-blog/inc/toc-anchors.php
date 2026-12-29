<?php
/**
 * TOC anchor injection + slug helper.
 *
 * Adds id="…" to h1–h4 in post content so TOC links resolve. The same
 * slug algorithm is reused by blocks/toc/render.php so the two stay in sync.
 *
 * @package ProgerBlog
 */

declare(strict_types=1);

namespace ProgerBlog\Toc;

/**
 * Convert heading text to a safe anchor slug (supports Cyrillic via sanitize_title).
 *
 * @param string             $text
 * @param array<string, int> $used Tracks seen slugs to disambiguate duplicates.
 */
function generate_slug(string $text, array &$used): string {
	$slug = sanitize_title($text);
	if ('' === $slug) {
		$slug = 'section';
	}

	if (! isset($used[$slug])) {
		$used[$slug] = 1;
		return $slug;
	}

	$used[$slug]++;
	return $slug . '-' . $used[$slug];
}

/**
 * Extract headings from HTML content.
 *
 * @return array<int, array{level:int, text:string, slug:string}>
 */
function extract_headings(string $html, int $max_level = 4): array {
	if ('' === trim($html)) {
		return [];
	}

	$headings = [];
	$used     = [];
	$pattern  = '#<h([1-' . max(1, min(6, $max_level)) . '])\b[^>]*>(.*?)</h\1>#is';

	if (! preg_match_all($pattern, $html, $matches, PREG_SET_ORDER)) {
		return $headings;
	}

	foreach ($matches as $m) {
		$level = (int) $m[1];
		$text  = trim(wp_strip_all_tags($m[2]));
		if ('' === $text) {
			continue;
		}
		$headings[] = [
			'level' => $level,
			'text'  => $text,
			'slug'  => generate_slug($text, $used),
		];
	}

	return $headings;
}

/**
 * Inject deterministic id="…" into h1–h4, overriding stale/manual anchors.
 */
function inject_ids(string $content): string {
	if ('' === trim($content)) {
		return $content;
	}

	$used = [];
	return preg_replace_callback(
		'#<(h[1-4])([^>]*)>(.*?)</\1>#is',
		static function (array $m) use (&$used): string {
			$attrs = preg_replace('/\s+\bid\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $m[2]) ?? $m[2];
			$text = trim(wp_strip_all_tags($m[3]));
			if ('' === $text) {
				return $m[0];
			}
			$slug = generate_slug($text, $used);
			return sprintf('<%1$s id="%2$s"%3$s>%4$s</%1$s>', $m[1], esc_attr($slug), $attrs, $m[3]);
		},
		$content
	) ?? $content;
}

/**
 * Render a post's content for heading extraction.
 *
 * Rendering the content renders the TOC block again when an author inserted it
 * into the article itself; without the guard that recursion never ends.
 *
 * @return string|null Null while a render is already in progress.
 */
function render_post_content(\WP_Post $post): ?string {
	static $rendering = false;
	if ($rendering) {
		return null;
	}

	$rendering = true;
	try {
		return (string) apply_filters('the_content', $post->post_content);
	} finally {
		$rendering = false;
	}
}

if (function_exists('add_filter')) {
	add_filter('the_content', __NAMESPACE__ . '\\inject_ids', 9);
}
