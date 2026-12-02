<?php
/**
 * Site footer.
 *
 * @package devnotes
 */
?>
</div><!-- .container -->

<footer class="site-footer">
	<div class="container">
		<p>&copy; <?php echo esc_html( gmdate( 'Y' ) ); ?> <?php bloginfo( 'name' ); ?>.
		<?php esc_html_e( 'Built with WordPress.', 'devnotes' ); ?></p>
	</div>
</footer>
<?php wp_footer(); ?>
</body>
</html>
