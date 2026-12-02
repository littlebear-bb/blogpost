<?php
/**
 * Static page (no sidebar).
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout no-sidebar" id="content">
	<main>
		<?php while ( have_posts() ) : the_post(); ?>
			<article id="post-<?php the_ID(); ?>" <?php post_class(); ?>>
				<h1 class="entry-title"><?php the_title(); ?></h1>
				<div class="entry-content"><?php the_content(); wp_link_pages(); ?></div>
			</article>
			<?php
			if ( comments_open() || get_comments_number() ) {
				comments_template();
			}
			?>
		<?php endwhile; ?>
	</main>
</div>
<?php get_footer(); ?>
