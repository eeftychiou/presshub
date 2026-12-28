<?php
/**
 * Customizer section for the home page sections.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register Appearance → Customize → PressHub home page.
 *
 * @param WP_Customize_Manager $wp_customize Customizer.
 */
function presshub_minimalista_customize_register( $wp_customize ) {
	$wp_customize->add_section(
		'phm_home',
		array(
			'title'       => __( 'PressHub home page', 'presshub-minimalista' ),
			'description' => __( 'The featured posts grid and the Trending strip shown above the post list on the first page of the blog.', 'presshub-minimalista' ),
			'priority'    => 30,
		)
	);

	$wp_customize->add_setting(
		'phm_featured_enabled',
		array(
			'default'           => true,
			'sanitize_callback' => 'wp_validate_boolean',
		)
	);
	$wp_customize->add_control(
		'phm_featured_enabled',
		array(
			'type'    => 'checkbox',
			'section' => 'phm_home',
			'label'   => __( 'Show the featured posts grid', 'presshub-minimalista' ),
		)
	);

	$wp_customize->add_setting(
		'phm_trending_enabled',
		array(
			'default'           => true,
			'sanitize_callback' => 'wp_validate_boolean',
		)
	);
	$wp_customize->add_control(
		'phm_trending_enabled',
		array(
			'type'    => 'checkbox',
			'section' => 'phm_home',
			'label'   => __( 'Show the Trending strip', 'presshub-minimalista' ),
		)
	);

	$wp_customize->add_setting(
		'phm_trending_title',
		array(
			'default'           => __( 'Trending Posts', 'presshub-minimalista' ),
			'sanitize_callback' => 'sanitize_text_field',
		)
	);
	$wp_customize->add_control(
		'phm_trending_title',
		array(
			'type'    => 'text',
			'section' => 'phm_home',
			'label'   => __( 'Trending strip title', 'presshub-minimalista' ),
		)
	);
}
add_action( 'customize_register', 'presshub_minimalista_customize_register' );
