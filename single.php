<?php
/**
 * Single post.
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout" id="content">
	<main>
		<?php while ( have_posts() ) : the_post(); ?>
			<article id="post-<?php the_ID(); ?>" <?php post_class(); ?>>
				<h1 class="entry-title"><?php the_title(); ?></h1>
				<?php devnotes_posted_on(); ?>
				<?php if ( has_post_thumbnail() ) { the_post_thumbnail( 'post-thumbnail' ); } ?>
				<div class="entry-content">
					<?php
					the_content();
					wp_link_pages();
					?>
				</div>
				<?php if ( has_tag() ) : ?>
					<div class="tags"><?php the_tags( '', '' ); ?></div>
				<?php endif; ?>
			</article>

			<?php
			the_post_navigation( array(
				'prev_text' => '&larr; %title',
				'next_text' => '%title &rarr;',
			) );
			if ( comments_open() || get_comments_number() ) {
				comments_template();
			}
			?>
		<?php endwhile; ?>
	</main>
	<?php get_sidebar(); ?>
</div>
<?php get_footer(); ?>
