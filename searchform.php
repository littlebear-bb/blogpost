<?php
/**
 * Search form.
 *
 * @package devnotes
 */
$uid = wp_unique_id( 'search-' );
?>
<form role="search" method="get" class="search-form" action="<?php echo esc_url( home_url( '/' ) ); ?>">
	<label class="screen-reader-text" for="<?php echo esc_attr( $uid ); ?>"><?php esc_html_e( 'Search for:', 'devnotes' ); ?></label>
	<input type="search" id="<?php echo esc_attr( $uid ); ?>" name="s" placeholder="<?php esc_attr_e( 'Search&hellip;', 'devnotes' ); ?>" value="<?php echo esc_attr( get_search_query() ); ?>" required>
	<button type="submit"><?php esc_html_e( 'Search', 'devnotes' ); ?></button>
</form>
