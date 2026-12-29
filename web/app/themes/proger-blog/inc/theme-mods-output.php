<?php
/**
 * Pipe Customizer theme_mods into inline CSS + body classes.
 *
 * @package ProgerBlog
 */

declare(strict_types=1);

namespace ProgerBlog\ThemeMods;

add_filter('body_class', static function (array $classes): array {
	if (! get_theme_mod('proger_enable_toc', true)) {
		$classes[] = 'has-no-toc';
	}
	if (! get_theme_mod('proger_enable_sidebar', true)) {
		$classes[] = 'has-no-sidebar';
	}
	return $classes;
});

add_action('wp_enqueue_scripts', static function (): void {
	$bg = esc_url_raw((string) get_theme_mod('proger_background_image', ''));
	if ('' === $bg) {
		return;
	}

	// esc_url_raw() already dropped quotes, angle brackets and backslashes, so the
	// value cannot leave the CSS string. esc_url() would add HTML entities.
	$css = sprintf(':root{--proger-body-bg-image:url("%s");}', $bg);
	wp_add_inline_style('proger-blog-main', $css);
}, 30);
