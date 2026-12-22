<?php
/**
 * WP-CLI: wp w3pie-newsletter import FILE.docx [--replace] [--publish] [--month=12 --year=2026] [--user=admin]
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Import newsletters from the command line.
 */
final class CLI {

	/**
	 * Import a newsletter Word file as a post (a draft unless --publish).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The .docx file.
	 *
	 * [--replace]
	 * : Update this month's post even if it's published.
	 *
	 * [--publish]
	 * : Publish the post.
	 *
	 * [--month=<month>]
	 * : Month number, when the file doesn't say.
	 *
	 * [--year=<year>]
	 * : Year, when the file doesn't say.
	 *
	 * Use WP-CLI's --user option to choose the post's author.
	 *
	 * @param array $args       Arguments.
	 * @param array $assoc_args Options.
	 */
	public function import( $args, $assoc_args ) {
		$file = $args[0];
		if ( ! is_readable( $file ) ) {
			\WP_CLI::error( "Can't read $file" );
		}
		$result = ( new Importer() )->import(
			$file,
			array(
				'name'    => basename( $file ),
				'replace' => ! empty( $assoc_args['replace'] ),
				'publish' => ! empty( $assoc_args['publish'] ) ? true : null,
				'year'    => isset( $assoc_args['year'] ) ? (int) $assoc_args['year'] : 0,
				'month'   => isset( $assoc_args['month'] ) ? (int) $assoc_args['month'] : 0,
			)
		);
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_message() );
		}
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::warning( $note );
		}
		\WP_CLI::success( sprintf( '%s post %d "%s" (%s): %d sections, %d pictures.', ucfirst( $result['action'] ), $result['post_id'], $result['title'], $result['status'], $result['sections'], $result['pictures'] ) );
	}
}
