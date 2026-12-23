<?php
/**
 * Wires the plugin together.
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/**
	 * Start the plugin once.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->hooks();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function hooks() {
		if ( is_admin() ) {
			( new Admin() )->hooks();
		}
		( new Updater( W3PIE_NEWSLETTER_FILE, W3PIE_NEWSLETTER_VERSION ) )->hooks();
		add_action( 'wp_enqueue_scripts', array( $this, 'styles' ) );
		add_filter( 'post_class', array( $this, 'post_class' ), 10, 3 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'w3pie-newsletter', CLI::class );
		}
	}

	/**
	 * Is this post an imported newsletter?
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_newsletter( $post_id ) {
		return '' !== (string) get_post_meta( $post_id, Importer::META_ISSUE, true );
	}

	/**
	 * The small stylesheet, on newsletter posts only.
	 */
	public function styles() {
		if ( is_singular( 'post' ) && self::is_newsletter( get_queried_object_id() ) ) {
			wp_enqueue_style( 'w3pie-newsletter', W3PIE_NEWSLETTER_URL . 'assets/css/newsletter.css', array(), W3PIE_NEWSLETTER_VERSION );
		}
	}

	/**
	 * A class on newsletter posts, for styling.
	 *
	 * @param array $classes Classes.
	 * @param array $extra   Extra classes.
	 * @param int   $post_id Post id.
	 * @return array
	 */
	public function post_class( $classes, $extra, $post_id ) {
		if ( $post_id && self::is_newsletter( $post_id ) ) {
			$classes[] = 'w3pie-newsletter-post';
		}
		return $classes;
	}
}
