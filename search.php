<?php
/**
 * Search results.
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout" id="content">
	<main>
		<header class="page-header">
			<h1>
				<?php
				/* translators: %s: search query */
				printf( esc_html__( 'Search results for: %s', 'devnotes' ), '<span>' . esc_html( get_search_query() ) . '</span>' );
				?>
			</h1>
		</header>
		<?php if ( have_posts() ) : ?>
			<?php
			while ( have_posts() ) {
				the_post();
				get_template_part( 'template-parts/content' );
			}
			the_posts_pagination();
			?>
		<?php else : ?>
			<p><?php esc_html_e( 'No posts matched your search. Try different keywords.', 'devnotes' ); ?></p>
			<?php get_search_form(); ?>
		<?php endif; ?>
	</main>
	<?php get_sidebar(); ?>
</div>
<?php get_footer(); ?>
