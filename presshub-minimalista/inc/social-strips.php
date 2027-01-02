<?php
/**
 * Social Media Strips renderer for PressHub Minimalista.
 *
 * Displays up to two configurable scrolling strips (Popular published social
 * posts from the Social Queue, and Trending in Cyprus collected posts) with
 * aligned navigation arrows for horizontal or vertical scrolling.
 *
 * All configuration lives in PressHub → Settings → Social publishing →
 * Social media strips.
 *
 * @package presshub-minimalista
 */

defined( 'ABSPATH' ) || exit;

/**
 * Print all enabled strips configured for a theme placement slot.
 *
 * @param string $placement after_header|after_featured|after_trending|before_footer|sidebar.
 * @return void
 */
function presshub_minimalista_render_social_strips( $placement ) {
	if ( ! class_exists( 'PressHub_Social_Strips' ) ) {
		return;
	}
	$strips = PressHub_Social_Strips::get_strips_for_placement( (string) $placement );
	if ( empty( $strips ) ) {
		return;
	}
	$in_sidebar = 'sidebar' === $placement;
	foreach ( $strips as $strip ) {
		presshub_minimalista_render_social_strip( $strip, $in_sidebar );
	}
}

/**
 * Render one social media strip matching the editorial carousel layout.
 *
 * @param array $strip      Strip payload from PressHub_Social_Strips::get_strips_for_placement().
 * @param bool  $in_sidebar Whether rendered inside the sidebar.
 * @return void
 */
function presshub_minimalista_render_social_strip( array $strip, $in_sidebar = false ) {
	$type        = 'trending' === ( $strip['type'] ?? '' ) ? 'trending' : 'popular';
	$cfg         = is_array( $strip['config'] ?? null ) ? $strip['config'] : array();
	$items       = is_array( $strip['items'] ?? null ) ? $strip['items'] : array();
	if ( empty( $items ) ) {
		return;
	}
	$orientation = 'vertical' === ( $cfg['orientation'] ?? '' ) ? 'vertical' : 'horizontal';
	$is_vertical = 'vertical' === $orientation;
	$title       = trim( (string) ( $cfg['title'] ?? '' ) );
	$prev_glyph  = $is_vertical ? '&#9650;' : '&#8249;';
	$next_glyph  = $is_vertical ? '&#9660;' : '&#8250;';
	$prev_label  = $is_vertical ? __( 'Scroll up', 'presshub-minimalista' ) : __( 'Previous posts', 'presshub-minimalista' );
	$next_label  = $is_vertical ? __( 'Scroll down', 'presshub-minimalista' ) : __( 'Next posts', 'presshub-minimalista' );

	$classes = 'phm-social-strip phm-social-strip--' . $orientation . ' phm-social-strip--' . $type;
	if ( $in_sidebar ) {
		$classes .= ' phm-social-strip--sidebar';
	}
	?>
	<section class="<?php echo esc_attr( $classes ); ?>" data-orientation="<?php echo esc_attr( $orientation ); ?>" data-strip-type="<?php echo esc_attr( $type ); ?>" aria-label="<?php echo esc_attr( '' !== $title ? $title : __( 'Social media posts', 'presshub-minimalista' ) ); ?>">
		<?php if ( ! $in_sidebar ) : ?>
			<div class="site-container">
		<?php endif; ?>

		<?php if ( '' !== $title ) : ?>
			<div class="phm-social-strip-header">
				<h2 class="phm-social-strip-title"><?php echo esc_html( $title ); ?></h2>
			</div>
		<?php endif; ?>

		<div class="phm-social-strip-viewport">
			<button type="button" class="phm-strip-arrow phm-strip-prev" aria-label="<?php echo esc_attr( $prev_label ); ?>" disabled="disabled" aria-disabled="true"><?php echo $prev_glyph; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static HTML entity. ?></button>
			<div class="phm-social-strip-track" tabindex="0">
				<?php
				foreach ( $items as $item ) :
					$url    = (string) ( $item['url'] ?? '' );
					$is_ext = ! empty( $item['is_external'] );
					$img    = (string) ( $item['image_url'] ?? '' );
					$author = (string) ( $item['author'] ?? '' );
					$tag    = (string) ( $item['tag'] ?? '' );
					$ctitle = (string) ( $item['title'] ?? '' );
					$d_iso  = (string) ( $item['date_iso'] ?? '' );
					$d_lbl  = (string) ( $item['date_label'] ?? '' );
					$eng    = (string) ( $item['engagement_label'] ?? '' );
					?>
					<article class="phm-social-card">
						<div class="phm-social-card-media">
							<?php if ( '' !== $url ) : ?>
								<a class="phm-social-card-thumb" href="<?php echo esc_url( $url ); ?>"<?php echo $is_ext ? ' target="_blank" rel="noopener noreferrer"' : ''; ?> tabindex="-1" aria-hidden="true">
							<?php else : ?>
								<span class="phm-social-card-thumb">
							<?php endif; ?>
								<?php if ( '' !== $img ) : ?>
									<img src="<?php echo esc_url( $img ); ?>" alt="" loading="lazy" />
								<?php else : ?>
									<span class="phm-social-card-placeholder"></span>
								<?php endif; ?>
							<?php echo '' !== $url ? '</a>' : '</span>'; ?>
							<?php if ( '' !== $author ) : ?>
								<span class="phm-social-card-author"><?php echo esc_html( $author ); ?></span>
							<?php endif; ?>
						</div>
						<div class="phm-social-card-body">
							<?php if ( '' !== $tag ) : ?>
								<span class="phm-social-card-tag"><?php echo esc_html( $tag ); ?></span>
							<?php endif; ?>
							<h3 class="phm-social-card-title">
								<?php if ( '' !== $url ) : ?>
									<a href="<?php echo esc_url( $url ); ?>"<?php echo $is_ext ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $ctitle ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $ctitle ); ?>
								<?php endif; ?>
							</h3>
							<p class="phm-social-card-meta">
								<?php if ( '' !== $d_lbl ) : ?>
									<time datetime="<?php echo esc_attr( $d_iso ); ?>"><?php echo esc_html( $d_lbl ); ?></time>
								<?php endif; ?>
								<?php if ( '' !== $eng ) : ?>
									<span class="phm-social-card-eng">&middot; <?php echo esc_html( $eng ); ?></span>
								<?php endif; ?>
							</p>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
			<button type="button" class="phm-strip-arrow phm-strip-next" aria-label="<?php echo esc_attr( $next_label ); ?>"><?php echo $next_glyph; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static HTML entity. ?></button>
		</div>

		<?php if ( ! $in_sidebar ) : ?>
			</div>
		<?php endif; ?>
	</section>
	<?php
}
