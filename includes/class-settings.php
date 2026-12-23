<?php
/**
 * Settings, kept in one option (w3pie_newsletter).
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Settings.
 */
final class Settings {

	const OPTION = 'w3pie_newsletter';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'title_format' => 'W3PIE Newsletter – %s',
			'category'     => 0,
			'tags'         => 'news-letter',
			'status'       => 'draft',
			'featured'     => true,
			'toc_title'    => 'In This Issue',
			'acronyms'     => Converter::DEFAULT_ACRONYMS,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Clean settings from the form.
	 *
	 * @param mixed $input Submitted values.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input = is_array( $input ) ? $input : array();
		$out   = self::get();

		if ( isset( $input['title_format'] ) ) {
			$format = sanitize_text_field( wp_unslash( $input['title_format'] ) );
			// Exactly one %s, and no other % codes.
			$format = str_replace( '%%', '%', $format );
			if ( 1 !== substr_count( $format, '%s' ) || preg_match( '/%(?!s)/', $format ) ) {
				add_settings_error( self::OPTION, 'title_format', __( 'The title needs %s once, where the month and year go. The title wasn\'t changed.', 'w3pie-newsletter' ) );
			} else {
				$out['title_format'] = $format;
			}
		}
		if ( isset( $input['category'] ) ) {
			$cat             = absint( $input['category'] );
			$out['category'] = $cat && get_category( $cat ) ? $cat : 0;
		}
		if ( isset( $input['tags'] ) ) {
			$out['tags'] = implode( ', ', self::tag_list( sanitize_text_field( wp_unslash( $input['tags'] ) ) ) );
		}
		if ( isset( $input['status'] ) ) {
			$out['status'] = 'publish' === $input['status'] ? 'publish' : 'draft';
		}
		$out['featured'] = ! empty( $input['featured'] );
		if ( isset( $input['toc_title'] ) ) {
			$toc              = sanitize_text_field( wp_unslash( $input['toc_title'] ) );
			$out['toc_title'] = '' !== $toc ? $toc : 'In This Issue';
		}
		if ( isset( $input['acronyms'] ) ) {
			$words           = preg_split( '/[\s,]+/', strtoupper( sanitize_text_field( wp_unslash( $input['acronyms'] ) ) ) );
			$words           = array_unique( array_filter( $words, 'strlen' ) );
			$out['acronyms'] = implode( ', ', $words );
		}
		return $out;
	}

	/**
	 * Tags from a comma-separated setting.
	 *
	 * @param string $text Tags, such as "news-letter, club news".
	 * @return string[]
	 */
	public static function tag_list( $text ) {
		$tags = array();
		foreach ( explode( ',', (string) $text ) as $tag ) {
			$tag = trim( $tag );
			if ( '' !== $tag && ! in_array( $tag, $tags, true ) ) {
				$tags[] = $tag;
			}
		}
		return $tags;
	}

	/**
	 * The category for newsletter posts, made ("Newsletter") if it isn't set.
	 *
	 * @return int Category id, or 0.
	 */
	public static function category_id() {
		$settings = self::get();
		if ( $settings['category'] && get_category( $settings['category'] ) ) {
			return (int) $settings['category'];
		}
		$term = get_term_by( 'slug', 'newsletter', 'category' );
		if ( ! $term ) {
			if ( ! function_exists( 'wp_insert_category' ) ) {
				require_once ABSPATH . 'wp-admin/includes/taxonomy.php';
			}
			$id = wp_insert_category(
				array(
					'cat_name'          => 'Newsletter',
					'category_nicename' => 'newsletter',
				)
			);
			if ( ! $id || is_wp_error( $id ) ) {
				return 0;
			}
		} else {
			$id = $term->term_id;
		}
		$settings['category'] = (int) $id;
		update_option( self::OPTION, $settings );
		return (int) $id;
	}
}
