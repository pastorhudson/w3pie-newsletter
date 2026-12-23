<?php
/**
 * The admin screen: Posts > Import Newsletter. Upload the Word file, get a
 * post. Settings sit on the same screen for administrators.
 *
 * @package W3PIE_Newsletter
 */

namespace W3PIE\Newsletter;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen.
 */
final class Admin {

	const PAGE   = 'w3pie-newsletter';
	const ACTION = 'w3pie_newsletter_import';

	/** Largest Word file accepted, in bytes. */
	const MAX_FILE = 104857600; // 100 MB.

	/**
	 * Register hooks.
	 */
	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_upload' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( W3PIE_NEWSLETTER_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Who can import: people who can write posts and upload pictures.
	 *
	 * @return bool
	 */
	public static function can_import() {
		return current_user_can( 'edit_posts' ) && current_user_can( 'upload_files' );
	}

	/**
	 * Posts > Import Newsletter.
	 */
	public function menu() {
		add_posts_page(
			__( 'Import Newsletter', 'w3pie-newsletter' ),
			__( 'Import Newsletter', 'w3pie-newsletter' ),
			'edit_posts',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * "Import" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Import', 'w3pie-newsletter' ) . '</a>' );
		return $links;
	}

	/**
	 * Address of the screen.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'edit.php?page=' . self::PAGE );
	}

	/**
	 * Settings fields.
	 */
	public function register_settings() {
		register_setting(
			self::PAGE,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/**
	 * The upload form was sent.
	 */
	public function handle_upload() {
		if ( ! self::can_import() ) {
			wp_die( esc_html__( 'Sorry, you can\'t import newsletters.', 'w3pie-newsletter' ), 403 );
		}
		// PHP drops the whole form when it's bigger than the server allows,
		// so there is no file (and no security code) to check.
		if ( empty( $_POST ) && empty( $_FILES ) && isset( $_SERVER['CONTENT_LENGTH'] ) && (int) $_SERVER['CONTENT_LENGTH'] > 0 ) { // phpcs:ignore WordPress.Security.NonceVerification
			$this->finish(
				array(
					'ok'      => false,
					'message' => sprintf(
						/* translators: 1: size of the file sent, 2: largest size accepted */
						__( 'That file (%1$s) is bigger than this site accepts (%2$s). Ask the site administrator to raise the upload limit, or make the pictures in the Word file smaller (in Word: select a picture, Picture Format > Compress Pictures).', 'w3pie-newsletter' ),
						size_format( (int) $_SERVER['CONTENT_LENGTH'] ),
						size_format( wp_max_upload_size() )
					),
				)
			);
		}
		check_admin_referer( self::ACTION );

		$this->finish( $this->import_upload() );
	}

	/**
	 * Keep the result for the screen and go back to it.
	 *
	 * @param array $result Result.
	 */
	private function finish( array $result ) {
		set_transient( 'w3pie_nl_result_' . get_current_user_id(), $result, 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::page_url() . '&imported=1' );
		exit;
	}

	/**
	 * Check the uploaded file and import it.
	 *
	 * @return array Result for the screen: ok, message, and the importer's keys.
	 */
	private function import_upload() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in handle_upload().
		if ( empty( $_FILES['newsletter'] ) || ! is_array( $_FILES['newsletter'] ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Choose the newsletter\'s Word file first.', 'w3pie-newsletter' ),
			);
		}
		$upload = $_FILES['newsletter']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked field by field below.
		$error  = isset( $upload['error'] ) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $error ) {
			$messages = array(
				UPLOAD_ERR_INI_SIZE   => __( 'That file is bigger than this server accepts. Ask the site administrator to raise the upload limit, or make the pictures in the Word file smaller.', 'w3pie-newsletter' ),
				UPLOAD_ERR_FORM_SIZE  => __( 'That file is too big.', 'w3pie-newsletter' ),
				UPLOAD_ERR_PARTIAL    => __( 'The file only partly arrived. Try again.', 'w3pie-newsletter' ),
				UPLOAD_ERR_NO_FILE    => __( 'Choose the newsletter\'s Word file first.', 'w3pie-newsletter' ),
			);
			return array(
				'ok'      => false,
				'message' => isset( $messages[ $error ] ) ? $messages[ $error ] : __( 'The file couldn\'t be uploaded. Try again.', 'w3pie-newsletter' ),
			);
		}
		$tmp  = isset( $upload['tmp_name'] ) ? (string) $upload['tmp_name'] : '';
		$name = isset( $upload['name'] ) ? sanitize_file_name( wp_unslash( $upload['name'] ) ) : '';
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'The file couldn\'t be uploaded. Try again.', 'w3pie-newsletter' ),
			);
		}
		if ( 'docx' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
			$hint = 'doc' === strtolower( pathinfo( $name, PATHINFO_EXTENSION ) )
				? __( 'That\'s an older Word file (.doc). In Word, use File > Save As and choose Word Document (.docx), then upload that.', 'w3pie-newsletter' )
				: __( 'That isn\'t a Word file. Upload the .docx file the newsletter was written in.', 'w3pie-newsletter' );
			return array(
				'ok'      => false,
				'message' => $hint,
			);
		}
		if ( filesize( $tmp ) > self::MAX_FILE ) {
			return array(
				'ok'      => false,
				'message' => __( 'That file is too big (over 100 MB).', 'w3pie-newsletter' ),
			);
		}
		$head = (string) file_get_contents( $tmp, false, null, 0, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( "PK\x03\x04" !== $head ) {
			return array(
				'ok'      => false,
				'message' => __( 'That file doesn\'t look like a Word (.docx) document.', 'w3pie-newsletter' ),
			);
		}

		$year  = isset( $_POST['issue_year'] ) ? absint( $_POST['issue_year'] ) : 0;
		$month = isset( $_POST['issue_month'] ) ? absint( $_POST['issue_month'] ) : 0;
		$args  = array(
			'name'    => $name,
			'replace' => ! empty( $_POST['replace'] ),
		);
		if ( $year >= 2000 && $year <= 2100 && $month >= 1 && $month <= 12 ) {
			$args['year']  = $year;
			$args['month'] = $month;
		}
		// phpcs:enable

		$importer = new Importer();
		$result   = $importer->import( $tmp, $args );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			return array(
				'ok'      => false,
				'message' => $result->get_error_message(),
				'post_id' => is_array( $data ) && isset( $data['post_id'] ) ? (int) $data['post_id'] : 0,
			);
		}
		return array_merge( array( 'ok' => true ), $result );
	}

	/**
	 * The screen.
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$result = null;
		if ( isset( $_GET['imported'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- only shows a stored result.
			$result = get_transient( 'w3pie_nl_result_' . get_current_user_id() );
			delete_transient( 'w3pie_nl_result_' . get_current_user_id() );
		}
		$settings = Settings::get();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Import Newsletter', 'w3pie-newsletter' ); ?></h1>
			<?php $this->render_result( $result ); ?>

			<?php if ( self::can_import() ) : ?>
				<p style="max-width:44em"><?php esc_html_e( 'Upload the month\'s newsletter as the Word file (.docx) it was written in. It becomes a post with headings, pictures and tables that read well on a phone, and a contents list at the top. Importing the same month again updates that post.', 'w3pie-newsletter' ); ?></p>
				<form method="post" id="w3pie-nl-form" action="<?php echo esc_url( admin_url( 'admin-post.php?action=' . self::ACTION ) ); ?>" enctype="multipart/form-data" data-max="<?php echo esc_attr( (string) wp_max_upload_size() ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
					<?php wp_nonce_field( self::ACTION ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="w3pie-nl-file"><?php esc_html_e( 'Word file', 'w3pie-newsletter' ); ?></label></th>
							<td><input type="file" id="w3pie-nl-file" name="newsletter" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
								<p class="description">
									<?php
									/* translators: %s: size such as 64 MB */
									echo esc_html( sprintf( __( 'Largest file this site accepts: %s.', 'w3pie-newsletter' ), size_format( wp_max_upload_size() ) ) );
									?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Month', 'w3pie-newsletter' ); ?></th>
							<td>
								<select name="issue_month" aria-label="<?php esc_attr_e( 'Month', 'w3pie-newsletter' ); ?>">
									<option value="0"><?php esc_html_e( 'From the file', 'w3pie-newsletter' ); ?></option>
									<?php foreach ( Converter::MONTHS as $i => $m ) : ?>
										<option value="<?php echo (int) $i + 1; ?>"><?php echo esc_html( ucfirst( $m ) ); ?></option>
									<?php endforeach; ?>
								</select>
								<input type="number" name="issue_year" min="2000" max="2100" placeholder="<?php echo esc_attr( gmdate( 'Y' ) ); ?>" style="width:6em" aria-label="<?php esc_attr_e( 'Year', 'w3pie-newsletter' ); ?>">
								<p class="description"><?php esc_html_e( 'Leave on "From the file" unless the newsletter\'s front page doesn\'t show the month and year.', 'w3pie-newsletter' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Already published?', 'w3pie-newsletter' ); ?></th>
							<td><label><input type="checkbox" name="replace" value="1"> <?php esc_html_e( 'Replace it: update this month\'s published post with this file', 'w3pie-newsletter' ); ?></label></td>
						</tr>
					</table>
					<?php
					$after = 'publish' === $settings['status'] && current_user_can( 'publish_posts' )
						? __( 'Import and publish', 'w3pie-newsletter' )
						: __( 'Import as a draft', 'w3pie-newsletter' );
					submit_button( $after );
					?>
				</form>
				<script>
				( function () {
					var form = document.getElementById( 'w3pie-nl-form' );
					if ( ! form ) {
						return;
					}
					form.addEventListener( 'submit', function ( e ) {
						var input = form.querySelector( 'input[type=file]' );
						var max = parseInt( form.getAttribute( 'data-max' ), 10 );
						if ( input.files.length && max && input.files[0].size > max ) {
							e.preventDefault();
							window.alert( <?php echo wp_json_encode( __( 'That file is bigger than this site accepts. Ask the site administrator to raise the upload limit, or make the pictures in the Word file smaller (in Word: select a picture, Picture Format > Compress Pictures).', 'w3pie-newsletter' ) ); ?> );
							return;
						}
						var button = form.querySelector( '[type=submit]' );
						if ( button ) {
							button.disabled = true;
							button.value = <?php echo wp_json_encode( __( 'Importing… (this can take a minute)', 'w3pie-newsletter' ) ); ?>;
						}
					} );
				}() );
				</script>
			<?php else : ?>
				<p><?php esc_html_e( 'Importing a newsletter needs an account that can write posts and upload pictures.', 'w3pie-newsletter' ); ?></p>
			<?php endif; ?>

			<?php $this->render_recent(); ?>

			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<hr>
				<h2><?php esc_html_e( 'Settings', 'w3pie-newsletter' ); ?></h2>
				<form method="post" action="options.php">
					<?php settings_fields( self::PAGE ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="w3pie-nl-title"><?php esc_html_e( 'Post title', 'w3pie-newsletter' ); ?></label></th>
							<td><input type="text" class="regular-text" id="w3pie-nl-title" name="<?php echo esc_attr( Settings::OPTION ); ?>[title_format]" value="<?php echo esc_attr( $settings['title_format'] ); ?>">
								<p class="description"><?php esc_html_e( '%s is replaced with the month and year, such as "December 2026".', 'w3pie-newsletter' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="w3pie-nl-cat"><?php esc_html_e( 'Category', 'w3pie-newsletter' ); ?></label></th>
							<td>
								<?php
								wp_dropdown_categories(
									array(
										'name'              => Settings::OPTION . '[category]',
										'id'                => 'w3pie-nl-cat',
										'selected'          => $settings['cat_chosen'] ? (int) $settings['category'] : 0,
										'hide_empty'        => false,
										'show_option_none'  => __( 'News Letters (the site\'s own, or made when first needed)', 'w3pie-newsletter' ),
										'option_none_value' => 0,
									)
								);
								?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="w3pie-nl-tags"><?php esc_html_e( 'Tags', 'w3pie-newsletter' ); ?></label></th>
							<td><input type="text" class="regular-text" id="w3pie-nl-tags" name="<?php echo esc_attr( Settings::OPTION ); ?>[tags]" value="<?php echo esc_attr( $settings['tags'] ); ?>">
								<p class="description"><?php esc_html_e( 'Added to every imported newsletter post. Separate tags with commas. Leave empty for none.', 'w3pie-newsletter' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'After importing', 'w3pie-newsletter' ); ?></th>
							<td>
								<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[status]" value="draft" <?php checked( 'draft', $settings['status'] ); ?>> <?php esc_html_e( 'Save as a draft to look over first', 'w3pie-newsletter' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( Settings::OPTION ); ?>[status]" value="publish" <?php checked( 'publish', $settings['status'] ); ?>> <?php esc_html_e( 'Publish right away (for people who can publish posts)', 'w3pie-newsletter' ); ?></label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Featured image', 'w3pie-newsletter' ); ?></th>
							<td><label><input type="checkbox" name="<?php echo esc_attr( Settings::OPTION ); ?>[featured]" value="1" <?php checked( $settings['featured'] ); ?>> <?php esc_html_e( 'Use the first picture on the newsletter\'s front page (the club logo)', 'w3pie-newsletter' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="w3pie-nl-toc"><?php esc_html_e( 'Contents heading', 'w3pie-newsletter' ); ?></label></th>
							<td><input type="text" class="regular-text" id="w3pie-nl-toc" name="<?php echo esc_attr( Settings::OPTION ); ?>[toc_title]" value="<?php echo esc_attr( $settings['toc_title'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><label for="w3pie-nl-acr"><?php esc_html_e( 'Words kept in capitals', 'w3pie-newsletter' ); ?></label></th>
							<td><textarea class="large-text" rows="3" id="w3pie-nl-acr" name="<?php echo esc_attr( Settings::OPTION ); ?>[acronyms]"><?php echo esc_textarea( $settings['acronyms'] ); ?></textarea>
								<p class="description"><?php esc_html_e( 'Headings written in capitals ("HOT FLORIDA POTA ACTIVATIONS!") become title case ("Hot Florida POTA Activations!"). These words stay in capitals. Call signs and anything with a number stay as they are.', 'w3pie-newsletter' ); ?></p></td>
						</tr>
					</table>
					<?php submit_button( __( 'Save settings', 'w3pie-newsletter' ) ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * What the last import did.
	 *
	 * @param array|false|null $result Result.
	 */
	private function render_result( $result ) {
		if ( ! is_array( $result ) ) {
			return;
		}
		if ( empty( $result['ok'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $result['message'] );
			if ( ! empty( $result['post_id'] ) && current_user_can( 'edit_post', $result['post_id'] ) ) {
				echo ' <a href="' . esc_url( get_edit_post_link( $result['post_id'] ) ) . '">' . esc_html__( 'Open that post', 'w3pie-newsletter' ) . '</a>';
			}
			echo '</p></div>';
			return;
		}
		$post_id = (int) $result['post_id'];
		$publish = 'publish' === $result['status'];
		if ( 'updated' === $result['action'] ) {
			/* translators: %s: post title */
			$text = $publish ? __( 'Updated the published post "%s".', 'w3pie-newsletter' ) : __( 'Updated the draft "%s".', 'w3pie-newsletter' );
		} else {
			/* translators: %s: post title */
			$text = $publish ? __( 'Published "%s".', 'w3pie-newsletter' ) : __( 'Made the draft "%s". Look it over, then publish it.', 'w3pie-newsletter' );
		}
		echo '<div class="notice notice-success"><p>' . esc_html( sprintf( $text, $result['title'] ) ) . ' ';
		echo esc_html(
			sprintf(
				/* translators: 1: number of sections, 2: number of pictures */
				_n( '%1$d section', '%1$d sections', (int) $result['sections'], 'w3pie-newsletter' ),
				(int) $result['sections']
			) . ', ' . sprintf(
				/* translators: %d: number of pictures */
				_n( '%d picture', '%d pictures', (int) $result['pictures'], 'w3pie-newsletter' ),
				(int) $result['pictures']
			) . '.'
		);
		echo '</p><p>';
		$view = $publish ? get_permalink( $post_id ) : get_preview_post_link( $post_id );
		echo '<a class="button button-primary" href="' . esc_url( $view ) . '" target="_blank">' . esc_html( $publish ? __( 'View post', 'w3pie-newsletter' ) : __( 'Preview', 'w3pie-newsletter' ) ) . '</a> ';
		echo '<a class="button" href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . esc_html__( 'Edit', 'w3pie-newsletter' ) . '</a>';
		echo '</p>';
		foreach ( (array) $result['notes'] as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Recently imported issues.
	 */
	private function render_recent() {
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'meta_key'       => Importer::META_ISSUE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => 'meta_value',
				'order'          => 'DESC',
				'posts_per_page' => 6,
			)
		);
		if ( ! $posts ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent issues', 'w3pie-newsletter' ) . '</h2><ul>';
		foreach ( $posts as $post ) {
			$status = get_post_status_object( $post->post_status );
			$link   = current_user_can( 'edit_post', $post->ID ) ? get_edit_post_link( $post->ID ) : get_permalink( $post );
			echo '<li><a href="' . esc_url( $link ) . '">' . esc_html( get_the_title( $post ) ) . '</a> – ' . esc_html( $status ? $status->label : $post->post_status ) . '</li>';
		}
		echo '</ul>';
	}
}
