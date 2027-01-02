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
		'phm_featured_count',
		array(
			'default'           => 5,
			'sanitize_callback' => 'presshub_minimalista_sanitize_featured_count',
		)
	);
	$wp_customize->add_control(
		'phm_featured_count',
		array(
			'type'        => 'select',
			'section'     => 'phm_home',
			'label'       => __( 'Number of featured posts', 'presshub-minimalista' ),
			'description' => __( 'The first five fill the grid. More posts are shown in rows of four small cards under it.', 'presshub-minimalista' ),
			'choices'     => array_combine(
				presshub_minimalista_featured_count_choices(),
				presshub_minimalista_featured_count_choices()
			),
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

/**
 * Allowed numbers of featured posts: the grid of five plus whole rows of four.
 *
 * @return int[]
 */
function presshub_minimalista_featured_count_choices() {
	return array( 5, 9, 13, 17 );
}

/**
 * Keep the featured posts count to one of the allowed numbers.
 *
 * @param mixed $value Submitted value.
 * @return int
 */
function presshub_minimalista_sanitize_featured_count( $value ) {
	$value = absint( $value );
	return in_array( $value, presshub_minimalista_featured_count_choices(), true ) ? $value : 5;
}
