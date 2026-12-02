<?php
/**
 * Main template (blog index).
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout" id="content">
	<main>
		<?php if ( have_posts() ) : ?>
			<?php
			while ( have_posts() ) {
				the_post();
				get_template_part( 'template-parts/content' );
			}
			the_posts_pagination( array(
				'prev_text' => esc_html__( '&larr; Newer', 'devnotes' ),
				'next_text' => esc_html__( 'Older &rarr;', 'devnotes' ),
			) );
			?>
		<?php else : ?>
			<p><?php esc_html_e( 'Nothing here yet.', 'devnotes' ); ?></p>
		<?php endif; ?>
	</main>
	<?php get_sidebar(); ?>
</div>
<?php get_footer(); ?>
