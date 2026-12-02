<?php
/**
 * Sidebar.
 *
 * @package devnotes
 */
?>
<aside class="sidebar" aria-label="<?php esc_attr_e( 'Sidebar', 'devnotes' ); ?>">
	<?php if ( is_active_sidebar( 'sidebar-1' ) ) : ?>
		<?php dynamic_sidebar( 'sidebar-1' ); ?>
	<?php else : ?>
		<section class="widget">
			<h2 class="widget-title"><?php esc_html_e( 'Search', 'devnotes' ); ?></h2>
			<?php get_search_form(); ?>
		</section>
		<section class="widget">
			<h2 class="widget-title"><?php esc_html_e( 'Recent Posts', 'devnotes' ); ?></h2>
			<ul>
				<?php
				foreach ( get_posts( array( 'numberposts' => 5 ) ) as $p ) {
					echo '<li><a href="' . esc_url( get_permalink( $p ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></li>';
				}
				?>
			</ul>
		</section>
		<section class="widget">
			<h2 class="widget-title"><?php esc_html_e( 'Categories', 'devnotes' ); ?></h2>
			<ul><?php wp_list_categories( array( 'title_li' => '', 'number' => 10 ) ); ?></ul>
		</section>
	<?php endif; ?>
</aside>
