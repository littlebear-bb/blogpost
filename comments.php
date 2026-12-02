<?php
/**
 * Comments template.
 *
 * @package devnotes
 */
if ( post_password_required() ) {
	return;
}
?>
<section id="comments" class="comments-area">
	<?php if ( have_comments() ) : ?>
		<h2 class="comments-title">
			<?php
			$count = get_comments_number();
			/* translators: %s: number of comments */
			printf( esc_html( _n( '%s Comment', '%s Comments', $count, 'devnotes' ) ), esc_html( number_format_i18n( $count ) ) );
			?>
		</h2>
		<ol class="comment-list">
			<?php
			wp_list_comments( array(
				'style'       => 'ol',
				'short_ping'  => true,
				'avatar_size' => 40,
			) );
			?>
		</ol>
		<?php the_comments_navigation(); ?>
	<?php endif; ?>

	<?php if ( ! comments_open() && get_comments_number() ) : ?>
		<p><?php esc_html_e( 'Comments are closed.', 'devnotes' ); ?></p>
	<?php endif; ?>

	<?php comment_form(); ?>
</section>
