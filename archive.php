<?php
/**
 * Category, tag, author and date archives.
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout" id="content">
	<main>
		<header class="page-header">
			<?php the_archive_title( '<h1>', '</h1>' ); ?>
			<?php the_archive_description( '<div class="archive-description">', '</div>' ); ?>
		</header>
		<?php
		while ( have_posts() ) {
			the_post();
			get_template_part( 'template-parts/content' );
		}
		the_posts_pagination();
		?>
	</main>
	<?php get_sidebar(); ?>
</div>
<?php get_footer(); ?>
