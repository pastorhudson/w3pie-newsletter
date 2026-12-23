<?php
/**
 * Makes (or updates) the WordPress post for one newsletter issue from its
 * Word file: pictures into the Media Library, the post with its title,
 * excerpt, category and featured image.
 *
 * Each issue is remembered by its month (post meta _w3pie_nl_issue, such as
 * 2026-12), so importing the same month again updates that post instead of
 * making a second one. A post that's already published is only replaced when
 * asked.
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Newsletter importer.
 */
final class Importer {

	const META_ISSUE    = '_w3pie_nl_issue';
	const META_SOURCE   = '_w3pie_nl_source';
	const META_IMPORTED = '_w3pie_nl_imported';
	const META_HASH     = '_w3pie_nl_sha1';

	/** Largest picture taken from a Word file, in bytes. */
	const MAX_IMAGE = 20971520; // 20 MB.

	/**
	 * Import a Word file.
	 *
	 * @param string $file Path to the .docx.
	 * @param array  $args name (original file name), replace (bool), publish (bool|null: null uses the setting), year, month (used when the file doesn't say).
	 * @return array|\WP_Error Keys post_id, action (created|updated), title, status, pictures, notes.
	 */
	public function import( $file, array $args = array() ) {
		$args     = array_merge(
			array(
				'name'    => basename( $file ),
				'replace' => false,
				'publish' => null,
				'year'    => 0,
				'month'   => 0,
			),
			$args
		);
		$settings = Settings::get();

		$reader = new Docx_Reader();
		try {
			$nodes = $reader->read( $file );
		} catch ( \RuntimeException $e ) {
			$reader->close();
			return new \WP_Error( 'w3pie_nl_read', $e->getMessage() );
		}

		$fallback = array();
		if ( $args['year'] && $args['month'] ) {
			$fallback = array(
				'year'  => (int) $args['year'],
				'month' => (int) $args['month'],
			);
		} elseif ( preg_match( '/\b(' . implode( '|', Converter::MONTHS ) . ')\b[^0-9]{0,6}(20\d\d)/i', (string) $args['name'], $m ) ) {
			$fallback = array(
				'year'  => (int) $m[2],
				'month' => array_search( strtolower( $m[1] ), Converter::MONTHS, true ) + 1,
			);
		} elseif ( preg_match( '/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\b[^0-9]{0,6}(20\d\d)/i', (string) $args['name'], $m ) ) {
			$short    = array( 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec' );
			$fallback = array(
				'year'  => (int) $m[2],
				'month' => array_search( strtolower( $m[1] ), $short, true ) + 1,
			);
		}

		$converter = new Converter(
			array(
				'title_format' => $settings['title_format'],
				'acronyms'     => $settings['acronyms'],
				'toc_title'    => $settings['toc_title'],
			)
		);
		$news = $converter->convert( $nodes, $fallback );
		$key  = sprintf( '%04d-%02d', $news['year'], $news['month'] );

		$existing = $this->find_issue( $key );
		if ( $existing && ! current_user_can( 'edit_post', $existing->ID ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$reader->close();
			return new \WP_Error(
				'w3pie_nl_not_yours',
				sprintf(
					/* translators: %s: issue, such as December 2026 */
					__( 'The %s newsletter was already imported by someone else, and your account can\'t change their post. Ask an editor or administrator to import it.', 'w3pie-newsletter' ),
					$news['label']
				)
			);
		}
		if ( $existing && 'publish' === $existing->post_status && ! $args['replace'] ) {
			$reader->close();
			return new \WP_Error(
				'w3pie_nl_exists',
				sprintf(
					/* translators: %s: issue, such as December 2026 */
					__( 'The %s newsletter is already published. Tick "Replace it" to update the published post with this file.', 'w3pie-newsletter' ),
					$news['label']
				),
				array( 'post_id' => $existing->ID )
			);
		}

		$publish = null === $args['publish'] ? 'publish' === $settings['status'] : (bool) $args['publish'];
		if ( $publish && ! current_user_can( 'publish_posts' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$publish = false;
		}

		// The post first (as a draft), so the pictures can be attached to it.
		if ( $existing ) {
			$post_id = $existing->ID;
			$status  = $existing->post_status;
			$action  = 'updated';
		} else {
			$post_id = wp_insert_post(
				array(
					'post_type'   => 'post',
					'post_status' => 'draft',
					'post_title'  => wp_slash( $news['title'] ),
					'post_author' => get_current_user_id(),
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				$reader->close();
				return $post_id;
			}
			$status = 'draft';
			$action = 'created';
		}

		$this->load_media_functions();
		$pictures = 0;
		$cache    = array();
		$slug     = sanitize_title( $news['title'] );
		$picture  = function ( array $img ) use ( $reader, $post_id, $slug, &$cache, &$pictures ) {
			if ( isset( $cache[ $img['path'] ] ) ) {
				return $cache[ $img['path'] ];
			}
			$id = $this->attach_picture( $reader, $img, $post_id, $slug, $pictures + 1 );
			if ( ! $id ) {
				$cache[ $img['path'] ] = null;
				return null;
			}
			++$pictures;
			$meta = wp_get_attachment_metadata( $id );
			$size = is_array( $meta ) && ! empty( $meta['sizes']['large'] ) ? 'large' : 'full';
			$url  = wp_get_attachment_image_url( $id, $size );
			$alt  = '' !== $img['alt'] ? $img['alt'] : (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
			$cache[ $img['path'] ] = $url ? array(
				'id'   => $id,
				'url'  => $url,
				'size' => $size,
				'alt'  => $alt,
			) : null;
			return $cache[ $img['path'] ];
		};

		$content  = $converter->render( $news['blocks'], $picture, $settings['toc_title'] );
		$featured = null;
		if ( $settings['featured'] && $news['featured'] ) {
			$featured = $picture( $news['featured'] );
		}
		$reader->close();

		$post = array(
			'ID'           => $post_id,
			'post_title'   => wp_slash( $news['title'] ),
			'post_content' => wp_slash( $content ),
			'post_excerpt' => wp_slash( $news['excerpt'] ),
		);
		if ( 'created' === $action ) {
			$post['post_name'] = $slug;
		}
		$category = Settings::category_id();
		if ( $category ) {
			$current               = 'updated' === $action ? array_diff( wp_get_post_categories( $post_id ), Settings::replaced_category_ids() ) : array();
			$post['post_category'] = array_values( array_unique( array_merge( array_map( 'intval', $current ), array( $category ) ) ) );
		}
		if ( $publish && 'publish' !== $status ) {
			$post['post_status'] = 'publish';
		}
		$result = wp_update_post( $post, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$tags = Settings::tag_list( $settings['tags'] );
		if ( $tags ) {
			// Added to any tags the post already has.
			wp_set_post_tags( $post_id, $tags, true );
		}

		update_post_meta( $post_id, self::META_ISSUE, $key );
		update_post_meta( $post_id, self::META_SOURCE, sanitize_file_name( $args['name'] ) );
		update_post_meta( $post_id, self::META_IMPORTED, time() );
		if ( $featured ) {
			set_post_thumbnail( $post_id, $featured['id'] );
		}

		$notes = $news['notes'];
		if ( ! $news['dated'] && ! $fallback ) {
			$notes[] = sprintf(
				/* translators: %s: month and year */
				__( 'The file didn\'t say which month it\'s for, so it was filed as %s. Choose the month on the import screen if that\'s wrong.', 'w3pie-newsletter' ),
				$news['label']
			);
		}

		return array(
			'post_id'  => $post_id,
			'action'   => $action,
			'title'    => $news['title'],
			'status'   => get_post_status( $post_id ),
			'pictures' => $pictures,
			'sections' => count( $news['headings'] ),
			'notes'    => $notes,
		);
	}

	/**
	 * The post already made for an issue, if any (not in the trash).
	 *
	 * @param string $key Issue, such as 2026-12.
	 * @return \WP_Post|null
	 */
	public function find_issue( $key ) {
		$posts = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'         => self::META_ISSUE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'   => 1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
		return $posts ? $posts[0] : null;
	}

	/**
	 * Put one picture from the Word file into the Media Library, or find the
	 * same picture imported before.
	 *
	 * @param Docx_Reader $reader  Reader.
	 * @param array       $img     Picture.
	 * @param int         $post_id Post it belongs to.
	 * @param string      $slug    Post slug, for the file name.
	 * @param int         $n       Number of the picture in the post.
	 * @return int Attachment id, or 0.
	 */
	private function attach_picture( Docx_Reader $reader, array $img, $post_id, $slug, $n ) {
		$bytes = $reader->file_bytes( $img['path'] );
		if ( null === $bytes || strlen( $bytes ) > self::MAX_IMAGE ) {
			return 0;
		}
		$hash  = sha1( $bytes );
		$found = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'meta_key'         => self::META_HASH, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery
				'posts_per_page'   => 1,
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		if ( $found ) {
			return (int) $found[0];
		}

		$ext = strtolower( pathinfo( $img['path'], PATHINFO_EXTENSION ) );
		if ( 'jpeg' === $ext ) {
			$ext = 'jpg';
		}
		$name   = sanitize_file_name( $slug . '-' . $n . '.' . $ext );
		$upload = wp_upload_bits( $name, null, $bytes );
		if ( ! empty( $upload['error'] ) ) {
			return 0;
		}
		$type = wp_check_filetype( $upload['file'] );
		if ( empty( $type['type'] ) || 0 !== strpos( $type['type'], 'image/' ) ) {
			wp_delete_file( $upload['file'] );
			return 0;
		}
		$title = '' !== $img['alt'] ? $img['alt'] : get_the_title( $post_id ) . ' ' . $n;
		$id    = wp_insert_attachment(
			array(
				'post_mime_type' => $type['type'],
				'post_title'     => wp_slash( $title ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$upload['file'],
			$post_id,
			true
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $upload['file'] );
			return 0;
		}
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		update_post_meta( $id, self::META_HASH, $hash );
		if ( '' !== $img['alt'] ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( $img['alt'] ) );
		}
		return (int) $id;
	}

	/**
	 * WordPress's media functions, which aren't loaded outside the admin.
	 */
	private function load_media_functions() {
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
	}
}
