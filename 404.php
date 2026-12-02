<?php
/**
 * 404 page.
 *
 * @package devnotes
 */
get_header();
?>
<div class="layout no-sidebar" id="content">
	<main>
		<h1><?php esc_html_e( 'Page not found', 'devnotes' ); ?></h1>
		<p><?php esc_html_e( 'The page you are looking for does not exist. Try a search:', 'devnotes' ); ?></p>
		<?php get_search_form(); ?>
	</main>
</div>
<?php get_footer(); ?>
