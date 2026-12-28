<?php
/**
 * Kadence option defaults that give the Minimalista Base layout.
 *
 * These only change Kadence's defaults: anything saved in the Customizer
 * still wins. Kadence keeps Customizer values per theme, so this child theme
 * starts from these defaults even on a site that already customised Kadence.
 * The palette is the exception: it is one site-wide option, so a site that
 * saved its own Kadence palette keeps it (see README.md).
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

/**
 * Typography value in Kadence's format.
 *
 * @param array $args size (desktop/tablet/mobile px), lineHeight, family, weight, color, transform, letterSpacing.
 * @return array
 */
function presshub_minimalista_font( array $args ) {
	$family = isset( $args['family'] ) ? $args['family'] : 'inherit';
	$weight = isset( $args['weight'] ) ? (string) $args['weight'] : '';
	$font   = array(
		'size'       => isset( $args['size'] ) ? $args['size'] : array( 'desktop' => '' ),
		'lineHeight' => isset( $args['lineHeight'] ) ? $args['lineHeight'] : array( 'desktop' => '' ),
		'family'     => $family,
		'google'     => ! empty( $args['google'] ),
		'weight'     => $weight,
		'variant'    => '400' === $weight ? 'regular' : $weight,
		'color'      => isset( $args['color'] ) ? $args['color'] : '',
	);
	if ( isset( $args['transform'] ) ) {
		$font['transform'] = $args['transform'];
	}
	if ( isset( $args['letterSpacing'] ) ) {
		$font['letterSpacing'] = $args['letterSpacing'];
		$font['spacingType']   = 'px';
	}
	if ( isset( $args['size'] ) ) {
		$font['sizeType'] = 'px';
	}
	if ( isset( $args['lineHeight'] ) ) {
		$font['lineType'] = '-';
	}
	return $font;
}

/**
 * Responsive size value.
 *
 * @param mixed  $desktop Desktop value.
 * @param mixed  $tablet  Tablet value.
 * @param mixed  $mobile  Mobile value.
 * @param string $unit    Unit.
 * @return array
 */
function presshub_minimalista_size( $desktop, $tablet = '', $mobile = '', $unit = 'px' ) {
	return array(
		'size' => array(
			'mobile'  => $mobile,
			'tablet'  => $tablet,
			'desktop' => $desktop,
		),
		'unit' => array(
			'mobile'  => $unit,
			'tablet'  => $unit,
			'desktop' => $unit,
		),
	);
}

/**
 * Border value.
 *
 * @param string $color Colour.
 * @return array
 */
function presshub_minimalista_border( $color ) {
	return array(
		'desktop' => array(
			'width' => 1,
			'unit'  => 'px',
			'style' => 'solid',
			'color' => $color,
		),
	);
}

/**
 * Change Kadence's option defaults.
 *
 * @param array $defaults Kadence defaults.
 * @return array
 */
function presshub_minimalista_defaults( $defaults ) {
	$work_sans   = "'Work Sans', Verdana, Geneva, sans-serif";
	$roboto_slab = 'Roboto Slab';

	$meta = array(
		'id'                     => 'meta',
		'enabled'                => true,
		'divider'                => 'dot',
		'author'                 => true,
		'authorLink'             => true,
		'authorImage'            => false,
		'authorImageSize'        => 25,
		'authorEnableLabel'      => true,
		'authorLabel'            => __( 'Written by', 'presshub-minimalista' ),
		'date'                   => true,
		'dateTime'               => false,
		'dateEnableLabel'        => false,
		'dateLabel'              => '',
		'dateUpdated'            => false,
		'dateUpdatedTime'        => false,
		'dateUpdatedDifferent'   => false,
		'dateUpdatedEnableLabel' => false,
		'dateUpdatedLabel'       => '',
		'categories'             => false,
		'categoriesEnableLabel'  => false,
		'categoriesLabel'        => '',
		'comments'               => false,
		'commentsCondition'      => false,
	);

	// Post lists (home, archives, search) show the date only; the byline stays on articles.
	$list_meta           = $meta;
	$list_meta['author'] = false;

	$changes = array(
		// Layout.
		'content_width'                     => array(
			'size' => 1170,
			'unit' => 'px',
		),
		'site_background'                   => array( 'desktop' => array( 'color' => 'palette9' ) ),
		'content_background'                => array( 'desktop' => array( 'color' => 'palette9' ) ),
		'sidebar_width'                     => array(
			'size' => 33,
			'unit' => '%',
		),

		// Typography: Work Sans for text, Roboto Slab for headings.
		'base_font'                         => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 14 ),
				'lineHeight' => array( 'desktop' => 1.8 ),
				'family'     => 'Work Sans',
				'google'     => true,
				'weight'     => '400',
				'color'      => 'palette4',
			)
		),
		'google_subsets'                    => array( 'greek' => true ),
		'heading_font'                      => array(
			'family'  => $roboto_slab,
			'google'  => true,
			'weight'  => '600',
			'variant' => '600',
		),
		'h1_font'                           => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 24 ),
				'lineHeight' => array( 'desktop' => 1.2 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'h2_font'                           => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 21 ),
				'lineHeight' => array( 'desktop' => 1.3 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'h3_font'                           => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 18 ),
				'lineHeight' => array( 'desktop' => 1.3 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'h4_font'                           => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 16 ),
				'lineHeight' => array( 'desktop' => 1.4 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),

		// Header: grey top bar with the date, centred title, centred menu.
		'header_desktop_items'              => array(
			'top'    => array(
				'top_left'         => array( 'html' ),
				'top_left_center'  => array(),
				'top_center'       => array(),
				'top_right_center' => array(),
				'top_right'        => array( 'search' ),
			),
			'main'   => array(
				'main_left'         => array(),
				'main_left_center'  => array(),
				'main_center'       => array( 'logo' ),
				'main_right_center' => array(),
				'main_right'        => array(),
			),
			'bottom' => array(
				'bottom_left'         => array(),
				'bottom_left_center'  => array(),
				'bottom_center'       => array( 'navigation' ),
				'bottom_right_center' => array(),
				'bottom_right'        => array(),
			),
		),
		'header_mobile_items'               => array(
			'popup'  => array( 'popup_content' => array( 'mobile-navigation' ) ),
			'top'    => array(
				'top_left'   => array( 'mobile-html' ),
				'top_center' => array(),
				'top_right'  => array( 'popup-toggle' ),
			),
			'main'   => array(
				'main_left'   => array(),
				'main_center' => array( 'mobile-logo' ),
				'main_right'  => array(),
			),
			'bottom' => array(
				'bottom_left'   => array(),
				'bottom_center' => array(),
				'bottom_right'  => array(),
			),
		),
		'header_html_content'               => '[presshub_today]',
		'header_html_wpautop'               => false,
		'mobile_html_content'               => '[presshub_today]',
		'mobile_html_wpautop'               => false,
		'header_top_height'                 => presshub_minimalista_size( 50, 50, 44 ),
		'header_top_background'             => array( 'desktop' => array( 'color' => 'palette8' ) ),
		'header_main_height'                => presshub_minimalista_size( 182, 140, 100 ),
		'header_bottom_height'              => presshub_minimalista_size( 51 ),
		'logo_layout'                       => array(
			'include' => array(
				'mobile'  => '',
				'tablet'  => '',
				'desktop' => 'logo_title',
			),
			'layout'  => array(
				'mobile'  => '',
				'tablet'  => '',
				'desktop' => 'standard',
			),
		),
		'brand_typography'                  => presshub_minimalista_font(
			array(
				'size'       => array(
					'desktop' => 70,
					'tablet'  => 52,
					'mobile'  => 34,
				),
				'lineHeight' => array( 'desktop' => 1.1 ),
				'family'     => 'Work Sans',
				'google'     => true,
				'weight'     => '500',
				'color'      => 'palette4',
			)
		),
		'primary_navigation_typography'     => presshub_minimalista_font(
			array(
				'size'      => array( 'desktop' => 14 ),
				'family'    => 'inherit',
				'weight'    => '600',
				'transform' => 'uppercase',
			)
		),
		'primary_navigation_spacing'        => array(
			'size' => 1.6,
			'unit' => 'em',
		),
		'primary_navigation_color'          => array(
			'color'  => 'palette4',
			'hover'  => 'palette1',
			'active' => 'palette1',
		),

		// Blog list: image beside the text, one column, sidebar on the right.
		// Archive pages name what they list (category, tag, date) above the posts.
		'post_archive_title'                => true,
		'post_archive_title_layout'         => 'normal',
		'post_archive_title_align'          => array(
			'mobile'  => '',
			'tablet'  => '',
			'desktop' => 'center',
		),
		'post_archive_layout'               => 'right',
		'post_archive_content_style'        => 'unboxed',
		'post_archive_columns'              => '1',
		'post_archive_item_image_placement' => 'beside',
		'post_archive_item_vertical_alignment' => 'center',
		'post_archive_element_feature'      => array(
			'enabled'   => true,
			'ratio'     => '9-16',
			'size'      => 'medium_large',
			'imageLink' => true,
		),
		'post_archive_element_meta'         => $list_meta,
		'post_archive_element_categories'   => array(
			'enabled' => true,
			'style'   => 'normal',
			'divider' => 'dot',
		),
		'post_archive_element_excerpt'      => array(
			'enabled'     => true,
			'words'       => 55,
			'fullContent' => false,
		),
		'post_archive_element_readmore'     => array(
			'enabled' => false,
			'label'   => '',
		),
		'post_archive_item_title_font'      => presshub_minimalista_font(
			array(
				'size'       => array(
					'desktop' => 20,
					'mobile'  => 18,
				),
				'lineHeight' => array( 'desktop' => 1.4 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'post_archive_item_meta_font'       => presshub_minimalista_font(
			array(
				'size'          => array( 'desktop' => 10 ),
				'transform'     => 'uppercase',
				'letterSpacing' => array( 'desktop' => 0.5 ),
			)
		),
		'post_archive_item_meta_color'      => array(
			'color' => 'palette5',
			'hover' => 'palette1',
		),
		'post_archive_item_category_font'   => presshub_minimalista_font(
			array(
				'size'          => array( 'desktop' => 10 ),
				'weight'        => '600',
				'transform'     => 'uppercase',
				'letterSpacing' => array( 'desktop' => 0.5 ),
			)
		),
		'post_archive_item_category_color'  => array(
			'color' => 'palette3',
			'hover' => 'palette1',
		),
		'search_archive_layout'             => 'right',
		'search_archive_columns'            => '1',
		'search_archive_item_image_placement' => 'beside',
		'search_archive_content_style'      => 'unboxed',
		'search_archive_element_meta'       => $list_meta,

		// Single post: image, then byline, title and categories centred.
		'post_layout'                       => 'right',
		'post_content_style'                => 'unboxed',
		'post_vertical_padding'             => 'show',
		'post_feature_position'             => 'above',
		'post_feature_ratio'                => 'inherit',
		'post_feature_width'                => 'full',
		'post_title_layout'                 => 'normal',
		'post_title_align'                  => array(
			'mobile'  => '',
			'tablet'  => '',
			'desktop' => 'center',
		),
		'post_title_elements'               => array( 'breadcrumb', 'meta', 'title', 'categories', 'excerpt' ),
		'post_title_element_meta'           => $meta,
		'post_title_element_categories'     => array(
			'enabled' => true,
			'style'   => 'normal',
			'divider' => 'dot',
		),
		'post_title_font'                   => presshub_minimalista_font(
			array(
				'size'       => array(
					'desktop' => 24,
					'mobile'  => 21,
				),
				'lineHeight' => array( 'desktop' => 1.25 ),
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'post_title_meta_font'              => presshub_minimalista_font(
			array(
				'size'          => array( 'desktop' => 10 ),
				'transform'     => 'uppercase',
				'letterSpacing' => array( 'desktop' => 0.5 ),
			)
		),
		'post_title_meta_color'             => array(
			'color' => 'palette5',
			'hover' => 'palette1',
		),
		'post_title_category_font'          => presshub_minimalista_font(
			array(
				'size'          => array( 'desktop' => 10 ),
				'weight'        => '600',
				'transform'     => 'uppercase',
				'letterSpacing' => array( 'desktop' => 0.5 ),
			)
		),
		'post_title_category_color'         => array(
			'color' => 'palette3',
			'hover' => 'palette1',
		),
		'post_related'                      => true,
		'post_related_style'                => 'wide',
		'post_related_columns'              => '3',
		'post_related_title'                => __( 'You may also like', 'presshub-minimalista' ),
		'post_navigation'                   => false,
		'post_tags'                         => true,

		// Sidebar widgets: Roboto Slab titles.
		'sidebar_widget_title'              => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 18 ),
				'lineHeight' => array( 'desktop' => 1.2 ),
				'family'     => 'inherit',
				'weight'     => '600',
				'color'      => 'palette4',
			)
		),
		'sidebar_widget_content'            => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 14 ),
				'lineHeight' => array( 'desktop' => 1.8 ),
				'color'      => 'palette4',
			)
		),
		'sidebar_widget_spacing'            => presshub_minimalista_size( 3, '', '', 'em' ),

		// Footer: dark widget row, white copyright row.
		'footer_items'                      => array(
			'top'    => array(
				'top_1' => array(),
				'top_2' => array(),
				'top_3' => array(),
				'top_4' => array(),
				'top_5' => array(),
			),
			'middle' => array(
				'middle_1' => array( 'footer-widget1' ),
				'middle_2' => array( 'footer-widget2' ),
				'middle_3' => array( 'footer-widget3' ),
				'middle_4' => array( 'footer-widget4' ),
				'middle_5' => array(),
			),
			'bottom' => array(
				'bottom_1' => array( 'footer-html' ),
				'bottom_2' => array(),
				'bottom_3' => array(),
				'bottom_4' => array(),
				'bottom_5' => array(),
			),
		),
		'footer_middle_columns'             => '4',
		'footer_middle_background'          => array( 'desktop' => array( 'color' => '#2d3032' ) ),
		'footer_middle_top_spacing'         => presshub_minimalista_size( 50 ),
		'footer_middle_bottom_spacing'      => presshub_minimalista_size( 50 ),
		'footer_middle_widget_title'        => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 18 ),
				'lineHeight' => array( 'desktop' => 1.2 ),
				'family'     => 'inherit',
				'weight'     => '600',
				'color'      => '#ffffff',
			)
		),
		'footer_middle_widget_content'      => presshub_minimalista_font(
			array(
				'size'       => array( 'desktop' => 14 ),
				'lineHeight' => array( 'desktop' => 1.8 ),
				'color'      => '#ffffff',
			)
		),
		'footer_middle_link_colors'         => array(
			'color' => '#ffffff',
			'hover' => 'palette1',
		),
		'footer_middle_link_style'          => 'normal',
		'footer_bottom_background'          => array( 'desktop' => array( 'color' => 'palette9' ) ),
		'footer_bottom_top_spacing'         => presshub_minimalista_size( 40 ),
		'footer_bottom_bottom_spacing'      => presshub_minimalista_size( 40 ),
		'footer_html_align'                 => array(
			'mobile'  => '',
			'tablet'  => '',
			'desktop' => 'center',
		),
		'footer_html_content'               => '{copyright} {year} {site-title}',

		// Buttons and the scroll-to-top button in the accent colour.
		'scroll_up'                         => true,
	);

	return array_merge( $defaults, $changes );
}
add_filter( 'kadence_theme_options_defaults', 'presshub_minimalista_defaults' );

/**
 * Minimalista's colours as the default Kadence palette.
 *
 * 1 accent (links, current page), 2 accent hover, 3 strong text,
 * 4 body text and headings, 5 meta text, 6 muted, 7 rules and borders,
 * 8 top bar and Trending background, 9 white.
 *
 * @return string
 */
function presshub_minimalista_palette() {
	$colors = array( '#d14a2b', '#b23b20', '#333333', '#616161', '#7a7a7a', '#999999', '#dddddd', '#f3f3f3', '#ffffff', '#ffffff', '#13612e', '#1159af', '#b82105', '#f7630c', '#f5a524' );
	$names  = array( 'Palette Color 1', 'Palette Color 2', 'Palette Color 3', 'Palette Color 4', 'Palette Color 5', 'Palette Color 6', 'Palette Color 7', 'Palette Color 8', 'Palette Color 9', 'Palette Color Complement', 'Palette Color Success', 'Palette Color Info', 'Palette Color Alert', 'Palette Color Warning', 'Palette Color Rating' );
	$set    = array();
	foreach ( $colors as $i => $color ) {
		$set[] = array(
			'color' => $color,
			'slug'  => 'palette' . ( $i + 1 ),
			'name'  => $names[ $i ],
		);
	}
	return wp_json_encode(
		array(
			'palette'        => $set,
			'second-palette' => $set,
			'third-palette'  => $set,
			'active'         => 'palette',
		)
	);
}
add_filter( 'kadence_global_palette_defaults', 'presshub_minimalista_palette' );
