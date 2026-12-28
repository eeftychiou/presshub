<?php
/**
 * Default sidebar boxes.
 *
 * When the sidebar has no widgets (or its widgets print nothing), it shows the
 * Minimalista boxes: Archives, Calendar and Categories. Any widget added in
 * Appearance → Widgets replaces them.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

add_filter( 'kadence_dynamic_sidebar_content', 'presshub_minimalista_default_sidebar' );

/**
 * Fills an empty sidebar with the default boxes.
 *
 * @param string $content Sidebar HTML printed by the widgets.
 * @return string
 */
function presshub_minimalista_default_sidebar( $content ) {
	if ( '' !== trim( (string) $content ) || ! apply_filters( 'presshub_minimalista_default_sidebar', true ) ) {
		return $content;
	}

	$args = array(
		'before_widget' => '<section class="widget %s">',
		'after_widget'  => '</section>',
		'before_title'  => '<h2 class="widget-title">',
		'after_title'   => '</h2>',
	);

	ob_start();
	the_widget( 'WP_Widget_Archives', array( 'title' => __( 'Archives', 'presshub-minimalista' ) ), $args );
	the_widget( 'WP_Widget_Calendar', array( 'title' => __( 'Calendar', 'presshub-minimalista' ) ), $args );
	the_widget( 'WP_Widget_Categories', array( 'title' => __( 'Categories', 'presshub-minimalista' ) ), $args );
	return ob_get_clean();
}
