<?php
/**
 * PressHub Minimalista: a Kadence child theme with the look of Minimalista Base.
 *
 * The layout is set through Kadence's own options (header and footer builder,
 * archive and post layouts, typography, palette) by changing their defaults,
 * so every value can still be changed in Appearance → Customize. Details the
 * Customizer cannot express live in assets/minimalista.css.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

define( 'PRESSHUB_MINIMALISTA_VERSION', '1.1.0' );

require_once __DIR__ . '/inc/defaults.php';
require_once __DIR__ . '/inc/social-strips.php';
require_once __DIR__ . '/inc/home-sections.php';
require_once __DIR__ . '/inc/customizer.php';
require_once __DIR__ . '/inc/updates.php';
require_once __DIR__ . '/inc/sidebar.php';

/**
 * Load the child styles after Kadence's.
 */
function presshub_minimalista_enqueue() {
	wp_enqueue_style(
		'presshub-minimalista',
		get_stylesheet_directory_uri() . '/assets/minimalista.css',
		array( 'kadence-global' ),
		PRESSHUB_MINIMALISTA_VERSION
	);
	wp_enqueue_script(
		'presshub-minimalista-social-strips',
		get_stylesheet_directory_uri() . '/assets/social-strips.js',
		array(),
		PRESSHUB_MINIMALISTA_VERSION,
		true
	);
}
add_action( 'wp_enqueue_scripts', 'presshub_minimalista_enqueue', 20 );

/**
 * Today's date for the top bar: [presshub_today].
 *
 * Uses the site's language, so a Greek site shows a Greek date.
 *
 * @return string
 */
function presshub_minimalista_today_shortcode() {
	$format = apply_filters( 'presshub_minimalista_date_format', 'l, j F Y' );
	return '<span class="phm-today">' . esc_html( wp_date( $format ) ) . '</span>';
}
add_shortcode( 'presshub_today', 'presshub_minimalista_today_shortcode' );

/**
 * Minimalista puts the byline above the title and the categories below it.
 * Kadence prints categories, title, meta in that order, so move them.
 */
function presshub_minimalista_loop_order() {
	remove_action( 'kadence_loop_entry_header', 'Kadence\loop_entry_taxonomies', 10 );
	remove_action( 'kadence_loop_entry_header', 'Kadence\loop_entry_meta', 30 );
	add_action( 'kadence_loop_entry_header', 'Kadence\loop_entry_meta', 15 );
	add_action( 'kadence_loop_entry_header', 'Kadence\loop_entry_taxonomies', 25 );
}
add_action( 'after_setup_theme', 'presshub_minimalista_loop_order', 20 );

/**
 * Body class so the CSS only applies while this theme is active.
 *
 * @param array $classes Body classes.
 * @return array
 */
function presshub_minimalista_body_class( $classes ) {
	$classes[] = 'phm';
	return $classes;
}
add_filter( 'body_class', 'presshub_minimalista_body_class' );
