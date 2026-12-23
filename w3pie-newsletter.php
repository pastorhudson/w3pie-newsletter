<?php
/**
 * Plugin Name:       W3PIE Newsletter
 * Plugin URI:        https://w3pie.org/
 * Description:       Turns the club's monthly newsletter, written in Word, into a WordPress post that reads well on a phone: upload the .docx under Posts > Import Newsletter and get a post with real headings, a contents list, pictures in the Media Library and tables that fit a small screen.
 * Version:           0.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Update URI:        https://github.com/pastorhudson/w3pie-newsletter
 * Author:            W3PIE
 * License:           MIT
 * Text Domain:       w3pie-newsletter
 *
 * @package W3PIE_Newsletter
 */

defined( 'ABSPATH' ) || exit;

define( 'W3PIE_NEWSLETTER_VERSION', '0.1.0' );
define( 'W3PIE_NEWSLETTER_FILE', __FILE__ );
define( 'W3PIE_NEWSLETTER_DIR', plugin_dir_path( __FILE__ ) );
define( 'W3PIE_NEWSLETTER_URL', plugin_dir_url( __FILE__ ) );

require_once W3PIE_NEWSLETTER_DIR . 'includes/class-docx-reader.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-converter.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-settings.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-importer.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-admin.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-cli.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-updater.php';
require_once W3PIE_NEWSLETTER_DIR . 'includes/class-plugin.php';

add_action( 'plugins_loaded', array( 'W3PIE\\Newsletter\\Plugin', 'instance' ) );
