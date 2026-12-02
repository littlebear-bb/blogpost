<?php
/**
 * DevNotes theme functions.
 *
 * @package devnotes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DEVNOTES_VERSION', '1.0.0' );

function devnotes_setup() {
	load_theme_textdomain( 'devnotes', get_template_directory() . '/languages' );
	add_theme_support( 'title-tag' );
	add_theme_support( 'automatic-feed-links' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'html5', array( 'search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script' ) );
	add_theme_support( 'responsive-embeds' );
	add_theme_support( 'wp-block-styles' );
	add_theme_support( 'custom-logo', array( 'height' => 48, 'width' => 48, 'flex-width' => true, 'flex-height' => true ) );
	register_nav_menus( array( 'primary' => __( 'Primary Menu', 'devnotes' ) ) );
	set_post_thumbnail_size( 760, 400, true );
}
add_action( 'after_setup_theme', 'devnotes_setup' );

function devnotes_content_width() {
	$GLOBALS['content_width'] = 760;
}
add_action( 'after_setup_theme', 'devnotes_content_width', 0 );

function devnotes_widgets_init() {
	register_sidebar( array(
		'name'          => __( 'Sidebar', 'devnotes' ),
		'id'            => 'sidebar-1',
		'description'   => __( 'Widgets shown beside posts.', 'devnotes' ),
		'before_widget' => '<section id="%1$s" class="widget %2$s">',
		'after_widget'  => '</section>',
		'before_title'  => '<h2 class="widget-title">',
		'after_title'   => '</h2>',
	) );
}
add_action( 'widgets_init', 'devnotes_widgets_init' );

function devnotes_enqueue() {
	wp_enqueue_style( 'devnotes-style', get_stylesheet_uri(), array(), DEVNOTES_VERSION );
	wp_enqueue_script( 'devnotes-theme', get_template_directory_uri() . '/assets/js/theme.js', array(), DEVNOTES_VERSION, true );
	wp_localize_script( 'devnotes-theme', 'devnotesI18n', array(
		'copy'   => __( 'Copy', 'devnotes' ),
		'copied' => __( 'Copied!', 'devnotes' ),
		'failed' => __( 'Failed', 'devnotes' ),
	) );
	if ( is_singular() && comments_open() && get_option( 'thread_comments' ) ) {
		wp_enqueue_script( 'comment-reply' );
	}
}
add_action( 'wp_enqueue_scripts', 'devnotes_enqueue' );

/**
 * Apply the saved theme before first paint to avoid a flash.
 */
function devnotes_theme_init_script() {
	?>
<script>
(function(){try{var t=localStorage.getItem('devnotes-theme');if(!t){t=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}document.documentElement.setAttribute('data-theme',t);}catch(e){}})();
</script>
	<?php
}
add_action( 'wp_head', 'devnotes_theme_init_script', 1 );

/**
 * Estimated reading time in minutes (200 words per minute, minimum 1).
 */
function devnotes_reading_time( $post = null ) {
	$post    = get_post( $post );
	$content = $post ? wp_strip_all_tags( strip_shortcodes( $post->post_content ) ) : '';
	$words   = preg_match_all( '/\S+/u', $content );
	return max( 1, (int) ceil( $words / 200 ) );
}

function devnotes_reading_time_html() {
	$min = devnotes_reading_time();
	/* translators: %d: minutes */
	return '<span class="reading-time">' . esc_html( sprintf( _n( '%d min read', '%d min read', $min, 'devnotes' ), $min ) ) . '</span>';
}

function devnotes_posted_on() {
	echo '<div class="entry-meta">';
	echo '<time datetime="' . esc_attr( get_the_date( 'c' ) ) . '">' . esc_html( get_the_date() ) . '</time>';
	echo '<span class="byline">' . esc_html__( 'by', 'devnotes' ) . ' ' . esc_html( get_the_author() ) . '</span>';
	echo devnotes_reading_time_html(); // phpcs:ignore WordPress.Security.EscapeOutput
	if ( has_category() ) {
		echo '<span class="cats">' . get_the_category_list( ', ' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo '</div>';
}

function devnotes_excerpt_more() {
	return '&hellip;';
}
add_filter( 'excerpt_more', 'devnotes_excerpt_more' );
add_filter( 'excerpt_length', function () { return 40; } );
