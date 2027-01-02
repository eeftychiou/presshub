<?php
/**
 * Home page sections from Minimalista Base: the featured posts grid
 * (two small cards, one large, two small) and the Trending strip.
 *
 * Shown on the first page of the blog home only. Both can be switched off
 * and the Trending title changed in Appearance → Customize → PressHub home page.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the home sections belong on this request.
 *
 * @return bool
 */
function presshub_minimalista_is_home_front() {
	return is_home() && ! is_paged();
}

/**
 * Print the sections under the header.
 */
function presshub_minimalista_home_sections() {
	if ( ! presshub_minimalista_is_home_front() ) {
		return;
	}
	if ( get_theme_mod( 'phm_featured_enabled', true ) ) {
		presshub_minimalista_featured_grid();
	}
	if ( get_theme_mod( 'phm_trending_enabled', true ) ) {
		presshub_minimalista_trending();
	}
}
add_action( 'kadence_before_content', 'presshub_minimalista_home_sections', 5 );

/**
 * Latest posts for the featured grid. The large centre card goes to the
 * newest post that has a featured image.
 *
 * @return WP_Post[] Posts for the grid (centre post at index 2), then the extra posts.
 */
function presshub_minimalista_featured_posts() {
	$posts = get_posts(
		array(
			'numberposts'         => presshub_minimalista_sanitize_featured_count( get_theme_mod( 'phm_featured_count', 5 ) ),
			'post_status'         => 'publish',
			'ignore_sticky_posts' => false,
			'suppress_filters'    => false,
		)
	);
	if ( count( $posts ) < 3 ) {
		return $posts;
	}
	$centre = 0;
	foreach ( $posts as $i => $post ) {
		if ( has_post_thumbnail( $post ) ) {
			$centre = $i;
			break;
		}
	}
	$main = $posts[ $centre ];
	unset( $posts[ $centre ] );
	$posts = array_values( $posts );
	array_splice( $posts, min( 2, count( $posts ) ), 0, array( $main ) );
	return $posts;
}

/**
 * One card of the featured grid.
 *
 * @param WP_Post $post Post.
 * @param string  $size small or large.
 */
function presshub_minimalista_card( $post, $size ) {
	$image_size = 'large' === $size ? 'large' : 'medium_large';
	$link       = get_permalink( $post );
	$categories = get_the_category( $post->ID );
	?>
	<article class="phm-card phm-card-<?php echo esc_attr( $size ); ?>">
		<a class="phm-card-image" href="<?php echo esc_url( $link ); ?>" tabindex="-1" aria-hidden="true">
			<?php
			if ( has_post_thumbnail( $post ) ) {
				echo get_the_post_thumbnail( $post, $image_size, array( 'loading' => 'lazy' ) );
			} else {
				echo '<span class="phm-card-placeholder"></span>';
			}
			?>
		</a>
		<div class="phm-card-body">
			<?php if ( $categories ) : ?>
				<a class="phm-card-category" href="<?php echo esc_url( get_category_link( $categories[0] ) ); ?>"><?php echo esc_html( $categories[0]->name ); ?></a>
			<?php endif; ?>
			<h2 class="phm-card-title"><a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a></h2>
			<?php presshub_minimalista_byline( $post ); ?>
			<?php presshub_minimalista_card_excerpt( $post, $size ); ?>
		</div>
	</article>
	<?php
}

/**
 * Short excerpt under a featured card: longer under the large card.
 * Word counts can be changed with the presshub_minimalista_card_excerpt_words filter.
 *
 * @param WP_Post $post Post.
 * @param string  $size small or large.
 */
function presshub_minimalista_card_excerpt( $post, $size ) {
	$words = (int) apply_filters( 'presshub_minimalista_card_excerpt_words', 'large' === $size ? 40 : 18, $size, $post );
	if ( $words < 1 ) {
		return;
	}
	$text = wp_trim_words( wp_strip_all_tags( get_the_excerpt( $post ) ), $words, '&hellip;' );
	if ( '' === trim( $text ) ) {
		return;
	}
	echo '<p class="phm-card-excerpt">' . esc_html( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) . '</p>';
}

/**
 * Date line under a home page card (no author: the home page shows no bylines).
 *
 * @param WP_Post $post Post.
 */
function presshub_minimalista_byline( $post ) {
	echo '<p class="phm-byline"><time datetime="' . esc_attr( get_the_date( 'c', $post ) ) . '">' . esc_html( get_the_date( '', $post ) ) . '</time></p>';
}

/**
 * Featured posts grid.
 */
function presshub_minimalista_featured_grid() {
	$posts = presshub_minimalista_featured_posts();
	if ( count( $posts ) < 3 ) {
		return;
	}
	$left  = array_slice( $posts, 0, 2 );
	$main  = $posts[2];
	$right = array_slice( $posts, 3, 2 );
	$more  = array_slice( $posts, 5 );
	?>
	<section class="phm-featured" aria-label="<?php esc_attr_e( 'Latest posts', 'presshub-minimalista' ); ?>">
		<div class="site-container phm-featured-grid">
			<div class="phm-featured-side">
				<?php
				foreach ( $left as $post ) {
					presshub_minimalista_card( $post, 'small' );
				}
				?>
			</div>
			<div class="phm-featured-main">
				<?php presshub_minimalista_card( $main, 'large' ); ?>
			</div>
			<div class="phm-featured-side">
				<?php
				foreach ( $right as $post ) {
					presshub_minimalista_card( $post, 'small' );
				}
				?>
			</div>
		</div>
		<?php if ( $more ) : ?>
			<div class="site-container phm-featured-more">
				<?php
				foreach ( $more as $post ) {
					presshub_minimalista_card( $post, 'small' );
				}
				?>
			</div>
		<?php endif; ?>
	</section>
	<?php
}

/**
 * Posts for the Trending strip: most commented in the last 30 days,
 * then the newest, so the strip is never empty on a site without comments.
 *
 * @return WP_Post[]
 */
function presshub_minimalista_trending_posts() {
	$days  = (int) apply_filters( 'presshub_minimalista_trending_days', 30 );
	$posts = get_posts(
		array(
			'numberposts'      => 3,
			'post_status'      => 'publish',
			'orderby'          => array(
				'comment_count' => 'DESC',
				'date'          => 'DESC',
			),
			'date_query'       => array( array( 'after' => $days . ' days ago' ) ),
			'suppress_filters' => false,
		)
	);
	if ( count( $posts ) < 3 ) {
		$more  = get_posts(
			array(
				'numberposts'      => 3 - count( $posts ),
				'post_status'      => 'publish',
				'exclude'          => wp_list_pluck( $posts, 'ID' ),
				'suppress_filters' => false,
			)
		);
		$posts = array_merge( $posts, $more );
	}
	return $posts;
}

/**
 * Trending strip.
 */
function presshub_minimalista_trending() {
	$posts = presshub_minimalista_trending_posts();
	if ( ! $posts ) {
		return;
	}
	$title = get_theme_mod( 'phm_trending_title', __( 'Trending Posts', 'presshub-minimalista' ) );
	?>
	<section class="phm-trending">
		<div class="site-container">
			<?php if ( '' !== trim( $title ) ) : ?>
				<h2 class="phm-trending-title"><?php echo esc_html( $title ); ?></h2>
			<?php endif; ?>
			<div class="phm-trending-grid">
				<?php foreach ( $posts as $post ) : ?>
					<article class="phm-trending-item">
						<a class="phm-trending-image" href="<?php echo esc_url( get_permalink( $post ) ); ?>" tabindex="-1" aria-hidden="true">
							<?php
							if ( has_post_thumbnail( $post ) ) {
								echo get_the_post_thumbnail( $post, 'medium', array( 'loading' => 'lazy' ) );
							} else {
								echo '<span class="phm-card-placeholder"></span>';
							}
							?>
						</a>
						<div class="phm-trending-body">
							<h3 class="phm-trending-post"><a href="<?php echo esc_url( get_permalink( $post ) ); ?>"><?php echo esc_html( get_the_title( $post ) ); ?></a></h3>
							<?php presshub_minimalista_byline( $post ); ?>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
		</div>
	</section>
	<?php
}
