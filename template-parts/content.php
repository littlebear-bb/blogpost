<?php
/**
 * Post card used in lists.
 *
 * @package devnotes
 */
?>
<article id="post-<?php the_ID(); ?>" <?php post_class( 'post-card' ); ?>>
	<?php if ( has_post_thumbnail() ) : ?>
		<a class="thumb" href="<?php the_permalink(); ?>" aria-hidden="true" tabindex="-1"><?php the_post_thumbnail( 'post-thumbnail' ); ?></a>
	<?php endif; ?>
	<h2 class="entry-title"><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
	<?php devnotes_posted_on(); ?>
	<div class="entry-summary"><?php the_excerpt(); ?></div>
	<a class="read-more" href="<?php the_permalink(); ?>"><?php esc_html_e( 'Read more &rarr;', 'devnotes' ); ?></a>
</article>
