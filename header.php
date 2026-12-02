<?php
/**
 * Site header.
 *
 * @package devnotes
 */
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link screen-reader-text" href="#content"><?php esc_html_e( 'Skip to content', 'devnotes' ); ?></a>

<header class="site-header">
	<div class="container header-inner">
		<div class="branding">
			<?php if ( has_custom_logo() ) { the_custom_logo(); } ?>
			<p class="site-title"><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php bloginfo( 'name' ); ?></a></p>
			<?php if ( get_bloginfo( 'description' ) ) : ?>
				<p class="site-description"><?php bloginfo( 'description' ); ?></p>
			<?php endif; ?>
		</div>

		<nav class="main-nav" aria-label="<?php esc_attr_e( 'Primary', 'devnotes' ); ?>">
			<?php
			wp_nav_menu( array(
				'theme_location' => 'primary',
				'container'      => false,
				'fallback_cb'    => false,
				'depth'          => 1,
			) );
			?>
		</nav>

		<div class="header-tools">
			<?php get_search_form(); ?>
			<button type="button" id="theme-toggle" class="icon-btn theme-toggle" aria-label="<?php esc_attr_e( 'Toggle light/dark theme', 'devnotes' ); ?>">
				<span class="icon-moon" aria-hidden="true">&#9790;</span>
				<span class="icon-sun" aria-hidden="true">&#9728;</span>
			</button>
		</div>
	</div>
</header>

<div class="container">
