<?php
/**
 * Updates from GitHub releases through WordPress's own Plugins screen.
 *
 * WordPress asks each plugin's "Update URI" host for updates. This plugin's
 * header names github.com, so WordPress calls the update_plugins_github.com
 * filter, and this class answers with the newest release of the repository.
 * Pressing Update then downloads that release's zip and installs it like any
 * other plugin update.
 *
 * A token is only needed if the repository is private. Define it in
 * wp-config.php as W3PIE_NEWSLETTER_GITHUB_TOKEN. It is sent only to
 * api.github.com and is never shown or logged.
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * GitHub release updater.
 */
final class Updater {

	const REPO      = 'pastorhudson/w3pie-newsletter';
	const SLUG      = 'w3pie-newsletter';
	const CACHE_KEY = 'w3pie_newsletter_release';
	const CACHE_FOR = 21600; // 6 hours.
	const RETRY_IN  = 3600; // 1 hour after a failed check.
	const API       = 'https://api.github.com/repos/';

	/** @var string Plugin file relative to the plugins folder, such as w3pie-newsletter/w3pie-newsletter.php. */
	private $basename;

	/** @var string Installed version. */
	private $version;

	/** @var string Plugin folder on disk. */
	private $dir;

	/** @var string Main plugin file. */
	private $file;

	/**
	 * @param string $file    Main plugin file.
	 * @param string $version Installed version.
	 */
	public function __construct( $file, $version ) {
		$this->basename = plugin_basename( $file );
		$this->version  = (string) $version;
		$this->dir      = dirname( $file );
		$this->file     = $file;
	}

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_filter( 'update_plugins_github.com', array( $this, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'keep_folder' ), 10, 4 );
		add_action( 'load-update-core.php', array( $this, 'forget_on_force_check' ) );
	}

	/**
	 * A copy that is a git checkout (a developer's working folder) is never
	 * updated, so an update can't overwrite uncommitted work.
	 *
	 * @return bool
	 */
	public function is_checkout() {
		return file_exists( $this->dir . '/.git' );
	}

	/**
	 * Answer WordPress's update check for this plugin.
	 *
	 * @param array|false $update      Update offer so far.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin file relative to the plugins folder.
	 * @return array|false
	 */
	public function check( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== $this->basename || $this->is_checkout() ) {
			return $update;
		}
		$release = $this->latest();
		if ( ! $release ) {
			return $update;
		}
		return array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => $this->basename,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires'     => isset( $plugin_data['RequiresWP'] ) ? $plugin_data['RequiresWP'] : '',
			'requires_php' => isset( $plugin_data['RequiresPHP'] ) ? $plugin_data['RequiresPHP'] : '',
			'icons'        => $this->icons(),
			'banners'      => array(),
		);
	}

	/**
	 * The plugin's icon, shown on the Dashboard > Updates screen.
	 *
	 * @return array
	 */
	public function icons() {
		return array(
			'1x' => plugins_url( 'assets/icon/icon-128x128.png', $this->file ),
			'2x' => plugins_url( 'assets/icon/icon-256x256.png', $this->file ),
		);
	}

	/**
	 * The "View details" window on the Plugins screen.
	 *
	 * @param false|object|array $result Result so far.
	 * @param string             $action API action.
	 * @param object             $args   Request arguments.
	 * @return false|object|array
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ! isset( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = $this->latest();
		if ( ! $release ) {
			return $result;
		}
		$notes = '' !== $release['notes'] ? '<pre style="white-space:pre-wrap">' . esc_html( $release['notes'] ) . '</pre>' : '';
		return (object) array(
			'name'          => 'W3PIE Newsletter',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'W3PIE',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release['package'],
			'last_updated'  => $release['published'],
			'requires'      => '6.3',
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Turns the club\'s monthly Word newsletter into a WordPress post.', 'w3pie-newsletter' ) . '</p>',
				'changelog'   => '<p><a href="' . esc_url( $release['url'] ) . '">' . esc_html( sprintf( /* translators: %s: version */ __( 'Release %s on GitHub', 'w3pie-newsletter' ), $release['version'] ) ) . '</a></p>' . $notes,
			),
		);
	}

	/**
	 * Download our release zip. GitHub sends the file from another host, so
	 * the address is looked up first (with the token, if any) and the file is
	 * then fetched from that address without the token.
	 *
	 * @param false|string|\WP_Error $reply   Earlier result.
	 * @param string                 $package Package address.
	 * @return false|string|\WP_Error Temporary file path, an error, or false to let WordPress download it.
	 */
	public function download( $reply, $package ) {
		if ( false !== $reply || ! self::is_our_asset( $package ) ) {
			return $reply;
		}
		$response = wp_remote_get(
			$package,
			array(
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => self::headers( 'application/octet-stream' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'w3pie_newsletter_download', __( 'Couldn\'t reach GitHub to download the update.', 'w3pie-newsletter' ) );
		}
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$location = (string) wp_remote_retrieve_header( $response, 'location' );
		if ( $code < 300 || $code > 399 || ! preg_match( '#^https://#', $location ) ) {
			return new \WP_Error(
				'w3pie_newsletter_download',
				/* translators: %d: HTTP status code */
				sprintf( __( 'GitHub didn\'t send the update file (status %d).', 'w3pie-newsletter' ), $code )
			);
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return download_url( $location, 300 );
	}

	/**
	 * Keep the plugin in the folder it's installed in, whatever the zip's
	 * folder is called.
	 *
	 * @param string|\WP_Error $source        Unzipped folder.
	 * @param string           $remote_source Folder the zip was unpacked into.
	 * @param object           $upgrader      Upgrader.
	 * @param array            $hook_extra    Details of the update.
	 * @return string|\WP_Error
	 */
	public function keep_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		if ( is_wp_error( $source ) || ! isset( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== $this->basename ) {
			return $source;
		}
		$want = dirname( $this->basename );
		if ( '.' === $want || '' === $want ) {
			return $source;
		}
		$source = untrailingslashit( $source );
		if ( basename( $source ) === $want ) {
			return trailingslashit( $source );
		}
		$target = trailingslashit( $remote_source ) . $want;
		global $wp_filesystem;
		if ( ! $wp_filesystem || ! $wp_filesystem->move( $source, $target, true ) ) {
			return new \WP_Error( 'w3pie_newsletter_folder', __( 'Couldn\'t prepare the update\'s folder.', 'w3pie-newsletter' ) );
		}
		return trailingslashit( $target );
	}

	/**
	 * "Check again" on Dashboard > Updates asks GitHub afresh.
	 */
	public function forget_on_force_check() {
		if ( isset( $_GET['force-check'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only clears a cache.
			delete_site_transient( self::CACHE_KEY );
		}
	}

	/**
	 * The newest release, from cache when fresh.
	 *
	 * @return array|null Keys version, url, package, notes, published; null if unknown.
	 */
	public function latest() {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return isset( $cached['version'] ) ? $cached : null;
		}
		$release = $this->fetch();
		set_site_transient( self::CACHE_KEY, $release ? $release : array( 'failed' => true ), $release ? self::CACHE_FOR : self::RETRY_IN );
		return $release;
	}

	/**
	 * Ask GitHub for the newest release. Failures return null quietly.
	 *
	 * @return array|null
	 */
	private function fetch() {
		$response = wp_remote_get(
			self::API . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => self::headers( 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		return self::parse_release( json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	/**
	 * Pick what's needed from GitHub's release record.
	 *
	 * @param mixed $data Decoded release.
	 * @return array|null
	 */
	public static function parse_release( $data ) {
		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) || empty( $data['tag_name'] ) ) {
			return null;
		}
		$version = self::version_from_tag( $data['tag_name'] );
		if ( null === $version || empty( $data['assets'] ) || ! is_array( $data['assets'] ) ) {
			return null;
		}
		$package = '';
		foreach ( $data['assets'] as $asset ) {
			if ( isset( $asset['name'], $asset['url'] ) && preg_match( '/^w3pie-newsletter-[0-9A-Za-z.+-]*\.zip$/', $asset['name'] ) && self::is_our_asset( $asset['url'] ) ) {
				$package = $asset['url'];
				break;
			}
		}
		if ( '' === $package ) {
			return null;
		}
		$url = isset( $data['html_url'] ) && 0 === strpos( $data['html_url'], 'https://github.com/' . self::REPO . '/' ) ? $data['html_url'] : 'https://github.com/' . self::REPO . '/releases';
		return array(
			'version'   => $version,
			'url'       => $url,
			'package'   => $package,
			'notes'     => isset( $data['body'] ) ? substr( (string) $data['body'], 0, 5000 ) : '',
			'published' => isset( $data['published_at'] ) ? (string) $data['published_at'] : '',
		);
	}

	/**
	 * Release tag to version: 2026.12.18, 2026.12.18.2 or v2026.12.18.
	 *
	 * @param string $tag Tag name.
	 * @return string|null
	 */
	public static function version_from_tag( $tag ) {
		$tag = ltrim( trim( (string) $tag ), 'vV' );
		return preg_match( '/^\d+(\.\d+){0,3}$/', $tag ) ? $tag : null;
	}

	/**
	 * Is this the API address of one of this repository's release files?
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_our_asset( $url ) {
		return is_string( $url ) && 1 === preg_match( '#^' . preg_quote( self::API . self::REPO, '#' ) . '/releases/assets/\d+$#', $url );
	}

	/**
	 * Request headers for api.github.com, with the token when one is set.
	 *
	 * @param string $accept Accept header.
	 * @return array
	 */
	private static function headers( $accept ) {
		$headers = array(
			'Accept'               => $accept,
			'User-Agent'           => 'W3PIE-Newsletter-Updater',
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		if ( defined( 'W3PIE_NEWSLETTER_GITHUB_TOKEN' ) && is_string( W3PIE_NEWSLETTER_GITHUB_TOKEN ) && '' !== W3PIE_NEWSLETTER_GITHUB_TOKEN ) {
			$headers['Authorization'] = 'Bearer ' . W3PIE_NEWSLETTER_GITHUB_TOKEN;
		}
		return $headers;
	}
}
