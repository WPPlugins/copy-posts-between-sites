<?php
/**
 * Import: receives the zip in chunks, validates its manifest and recreates the posts.
 *
 * @package CopyPosts
 */

namespace Codelibry\CopyPosts;

defined( 'ABSPATH' ) || exit;

/** What to do when a selected post already exists on this site. */
const IMPORT_MODES = array( 'skip', 'overwrite', 'new' );

/**
 * Folder for uploads in progress and exports being built. It is inside wp-content/uploads, not the system
 * temp dir: on hosts with several web servers each server has its own /tmp, so the
 * import request may not see the chunks, while the uploads folder is shared.
 */
function upload_dir(): string {
	return wp_upload_dir( null, false )['basedir'] . '/copy-posts-between-sites/';
}

/**
 * Path of an uploaded zip. The token is random and the file name includes the
 * user ID, so one user can never import another user's upload.
 */
function upload_path( string $token ): string {
	if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
		return '';
	}

	return upload_dir() . 'copy-posts-' . get_current_user_id() . '-' . $token . '.zip';
}

/**
 * Creates the upload folder and blocks web access to it. File names hold a random
 * 128-bit token, so they cannot be guessed even where .htaccess is ignored (nginx).
 */
function prepare_upload_dir(): bool {
	$dir = upload_dir();

	if ( ! wp_mkdir_p( $dir ) ) {
		return false;
	}

	if ( ! file_exists( $dir . '.htaccess' ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local file in our own folder.
		file_put_contents( $dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local file in our own folder.
		file_put_contents( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
	}

	return true;
}

/** Removes uploads that were never imported and export zips left by a cancelled download. */
function delete_stale_uploads(): void {
	$files = glob( upload_dir() . 'copy-posts-*.zip' );

	foreach ( is_array( $files ) ? $files : array() as $file ) {
		if ( filemtime( $file ) < time() - DAY_IN_SECONDS ) {
			wp_delete_file( $file );
		}
	}
}

/**
 * Receives one piece of the import zip (admin-ajax.php?action=copy_posts_chunk).
 * Small pieces keep every request under the web server body limit
 * (nginx client_max_body_size, PHP upload_max_filesize / post_max_size).
 */
function handle_chunk(): void {
	if ( ! can_import() ) {
		wp_send_json_error( __( 'You are not allowed to import content.', 'copy-posts-between-sites' ), 403 );
	}

	check_ajax_referer( 'copy_posts_import' );

	$path  = upload_path( sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ) );
	$index = absint( $_POST['index'] ?? 0 );
	$error = absint( $_FILES['chunk']['error'] ?? UPLOAD_ERR_NO_FILE );
	$chunk = $_FILES['chunk']['tmp_name'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP-generated temp path, checked by is_uploaded_file().

	if ( ! $path || UPLOAD_ERR_OK !== $error || ! is_string( $chunk ) || ! is_uploaded_file( $chunk ) ) {
		wp_send_json_error( __( 'Invalid upload chunk.', 'copy-posts-between-sites' ), 400 );
	}

	if ( 0 === $index ) {
		if ( ! prepare_upload_dir() ) {
			wp_send_json_error( __( 'Cannot create the upload folder in wp-content/uploads.', 'copy-posts-between-sites' ), 500 );
		}

		delete_stale_uploads();
	}

	// The first chunk starts the file, the rest are appended in order.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP_Filesystem cannot append; both paths are local temp files.
	if ( false === file_put_contents( $path, file_get_contents( $chunk ), 0 === $index ? 0 : FILE_APPEND ) ) {
		wp_send_json_error( __( 'Cannot write the temp file.', 'copy-posts-between-sites' ), 500 );
	}

	wp_send_json_success();
}

/**
 * Handles the import form after all chunks are uploaded.
 *
 * @return string[]|null Log lines, or null when the form was not submitted.
 */
function handle_import_form(): ?array {
	if ( ! isset( $_POST['copy_posts_import'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only detects the submit; the nonce is checked below.
		return null;
	}

	if ( ! can_import() ) {
		return array( __( 'ERROR: you are not allowed to import content.', 'copy-posts-between-sites' ) );
	}

	check_admin_referer( 'copy_posts_import' );

	$token = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
	$path  = upload_path( $token );
	$mode  = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) );
	$mode = in_array( $mode, IMPORT_MODES, true ) ? $mode : 'skip';

	if ( ! class_exists( 'ZipArchive' ) ) {
		return array( __( 'ERROR: the PHP zip extension (ZipArchive) is required.', 'copy-posts-between-sites' ) );
	}

	// No token means assets/import.js never ran: the form was sent without uploading.
	if ( '' === $token ) {
		return array( __( 'ERROR: the file was not uploaded because the upload script did not run. Reload the page with Ctrl+F5 and try again. If it repeats, exclude wp-admin from JavaScript optimization (for example Cloudflare Rocket Loader or a minify plugin).', 'copy-posts-between-sites' ) );
	}

	if ( ! $path || ! is_file( $path ) ) {
		return array( __( 'ERROR: uploaded file not found, try again.', 'copy-posts-between-sites' ) );
	}

	$log = Importer::run( $path, $mode );
	wp_delete_file( $path );

	return $log;
}

/**
 * Turns one manifest entry into a fully typed, sanitized item, or null when the
 * entry is malformed or its post type does not exist here. Everything after this
 * point trusts only the returned shape, never the raw manifest.
 *
 * @param mixed $raw Entry from manifest.json.
 * @return array|null
 */
function normalize_item( $raw ): ?array {
	if ( ! is_array( $raw ) || ! is_array( $raw['fields'] ?? null ) ) {
		return null;
	}

	$id     = absint( $raw['id'] ?? 0 );
	$fields = $raw['fields'];
	$type   = sanitize_key( to_string( $fields['post_type'] ?? '' ) );
	$status = sanitize_key( to_string( $fields['post_status'] ?? '' ) );

	if ( ! $id || ! post_type_exists( $type ) ) {
		return null;
	}

	$meta = array();

	foreach ( (array) ( $raw['meta'] ?? array() ) as $row ) {
		$key = $row[0] ?? '';

		if ( is_string( $key ) && '' !== $key && is_scalar( $row[1] ?? null ) && ! is_site_specific_meta( $key ) ) {
			$meta[] = array( $key, (string) $row[1] );
		}
	}

	$terms = array();

	foreach ( (array) ( $raw['terms'] ?? array() ) as $taxonomy => $slugs ) {
		$terms[ sanitize_key( (string) $taxonomy ) ] = array_filter( array_map( 'sanitize_title', string_list( $slugs ) ) );
	}

	$lang        = is_array( $raw['lang'] ?? null ) ? $raw['lang'] : array();
	$lang_code   = sanitize_key( to_string( $lang['code'] ?? '' ) );
	$lang_source = sanitize_key( to_string( $lang['source'] ?? '' ) );
	$lang        = '' === $lang_code ? null : array(
		'code'   => $lang_code,
		'trid'   => absint( $lang['trid'] ?? 0 ),
		'source' => '' === $lang_source ? null : $lang_source,
	);

	return array(
		'id'       => $id,
		'selected' => ! empty( $raw['selected'] ),
		'fields'   => array(
			'post_type'      => $type,
			'post_title'     => to_string( $fields['post_title'] ?? '' ),
			'post_name'      => sanitize_title( to_string( $fields['post_name'] ?? '' ) ),
			'post_content'   => to_string( $fields['post_content'] ?? '' ),
			'post_excerpt'   => to_string( $fields['post_excerpt'] ?? '' ),
			'post_status'    => get_post_status_object( $status ) ? $status : 'draft',
			'post_date'      => to_string( $fields['post_date'] ?? '' ),
			'post_parent'    => absint( $fields['post_parent'] ?? 0 ),
			'post_mime_type' => sanitize_mime_type( to_string( $fields['post_mime_type'] ?? '' ) ),
			'menu_order'     => (int) to_string( $fields['menu_order'] ?? 0 ),
			'comment_status' => 'open' === ( $fields['comment_status'] ?? '' ) ? 'open' : 'closed',
			'ping_status'    => 'open' === ( $fields['ping_status'] ?? '' ) ? 'open' : 'closed',
			'post_password'  => to_string( $fields['post_password'] ?? '' ),
		),
		'meta'     => $meta,
		'refs'     => string_list( $raw['refs'] ?? array() ),
		'terms'    => $terms,
		'lang'     => $lang,
		'files'    => string_list( $raw['files'] ?? array() ),
	);
}

/**
 * Scalar as string; anything else (arrays, objects, null) as an empty string.
 *
 * @param mixed $value Value from the manifest.
 */
function to_string( $value ): string {
	return is_scalar( $value ) ? (string) $value : '';
}

/**
 * The strings of a list, re-indexed; everything else dropped.
 *
 * @param mixed $value Value from the manifest.
 * @return string[]
 */
function string_list( $value ): array {
	return array_values( array_filter( (array) $value, 'is_string' ) );
}

/**
 * Replaces source site URLs with this site's URLs, inside strings and arrays alike.
 * Works on unserialized values, so serialized string lengths stay correct.
 *
 * @param mixed    $value   Value to rewrite.
 * @param string[] $search  Source URLs.
 * @param string[] $replace Local URLs.
 * @return mixed
 */
function replace_urls( $value, array $search, array $replace ) {
	if ( is_string( $value ) ) {
		return str_replace( $search, $replace, $value );
	}

	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			$value[ $key ] = replace_urls( $item, $search, $replace );
		}
	}

	return $value;
}

/**
 * Swaps source post IDs for local ones, keeping the int / string type of each value.
 *
 * @param mixed          $value Reference meta value.
 * @param array<int,int> $map   Source ID => local ID.
 * @return mixed
 */
function remap_ids( $value, array $map ) {
	if ( is_array( $value ) ) {
		return array_map( fn( $item ) => remap_ids( $item, $map ), $value );
	}

	if ( is_numeric( $value ) && isset( $map[ (int) $value ] ) ) {
		return is_int( $value ) ? $map[ (int) $value ] : (string) $map[ (int) $value ];
	}

	return $value;
}

/**
 * Recreates the posts of one export zip, in three passes:
 * 1. find posts that already exist here,
 * 2. create the missing ones,
 * 3. write content, meta, parents and terms with every post ID remapped.
 */
final class Importer {

	private \ZipArchive $zip;

	private string $mode;

	private string $source_home;

	/** @var string[] Source URLs to rewrite. */
	private array $url_search = array();

	/** @var string[] Local URLs that replace them. */
	private array $url_replace = array();

	/** @var array<int, int> Source post ID => local post ID. */
	private array $map = array();

	/** @var array<int, int> Source WPML translation group => local group. */
	private array $trid_map = array();

	/** @var array<int, true> Source post IDs whose content, meta and terms must be written. */
	private array $to_write = array();

	/** @var string[] */
	private array $log = array();

	/**
	 * Imports a zip and returns the log.
	 *
	 * @return string[]
	 */
	public static function run( string $zip_path, string $mode ): array {
		$zip = new \ZipArchive();

		if ( true !== $zip->open( $zip_path ) ) {
			return array( __( 'ERROR: cannot open the zip file.', 'copy-posts-between-sites' ) );
		}

		$manifest = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );

		if ( ! is_array( $manifest ) || FORMAT_VERSION !== ( $manifest['version'] ?? 0 ) || ! is_array( $manifest['posts'] ?? null ) ) {
			$zip->close();
			return array( __( 'ERROR: manifest.json is missing or has an unsupported format.', 'copy-posts-between-sites' ) );
		}

		$importer = new self( $zip, $mode, (array) ( $manifest['source'] ?? array() ) );
		$importer->import( $manifest['posts'] );
		$zip->close();

		return $importer->log;
	}

	/**
	 * @param array<string, mixed> $source Source site URLs from the manifest.
	 */
	private function __construct( \ZipArchive $zip, string $mode, array $source ) {
		$uploads           = wp_get_upload_dir();
		$this->zip         = $zip;
		$this->mode        = $mode;
		$this->source_home = esc_url_raw( to_string( $source['home'] ?? '' ) );

		$urls = array(
			esc_url_raw( to_string( $source['uploads'] ?? '' ) ) => $uploads['baseurl'],
			$this->source_home                                   => home_url(),
		);

		foreach ( $urls as $from => $to ) {
			if ( '' !== $from ) {
				$this->url_search[]  = (string) $from;
				$this->url_replace[] = $to;
			}
		}
	}

	/**
	 * @param array $entries Raw "posts" list from the manifest.
	 */
	private function import( array $entries ): void {
		$items = array();

		foreach ( $entries as $entry ) {
			$item = normalize_item( $entry );

			if ( $item ) {
				$items[] = $item;
			} else {
				/* translators: %d: post ID on the source site. */
				$this->log[] = sprintf( __( 'SKIPPED entry #%d: malformed, or its post type does not exist on this site.', 'copy-posts-between-sites' ), absint( $entry['id'] ?? 0 ) );
			}
		}

		// Translation originals first, so their translations can join the new group.
		usort( $items, fn( $a, $b ) => (int) ! empty( $a['lang']['source'] ) <=> (int) ! empty( $b['lang']['source'] ) );

		// Existing posts first, so their WPML groups are known before anything is created.
		foreach ( $items as $item ) {
			$this->resolve_existing( $item );
		}

		foreach ( $items as $item ) {
			if ( ! isset( $this->map[ $item['id'] ] ) ) {
				$this->create( $item );
			}
		}

		foreach ( $items as $item ) {
			if ( isset( $this->to_write[ $item['id'] ] ) ) {
				$this->write( $item );
			}
		}
	}

	private function resolve_existing( array $item ): void {
		$existing = find_existing( $item );

		if ( ! $existing ) {
			return;
		}

		$label = label( $item );
		$lang  = $item['lang'] ? post_language( $existing, $item['fields']['post_type'] ) : null;

		if ( $lang ) {
			$this->trid_map[ $item['lang']['trid'] ] = $lang['trid'];
		}

		if ( 'new' === $this->mode && $item['selected'] ) {
			return; // Leave it unmapped, so a new copy is created.
		}

		$this->map[ $item['id'] ] = $existing;

		if ( 'overwrite' === $this->mode && $item['selected'] ) {
			$this->to_write[ $item['id'] ] = true;
			/* translators: 1: post type and title, 2: local post ID. */
			$this->log[] = sprintf( __( 'Overwriting %1$s (#%2$d).', 'copy-posts-between-sites' ), $label, $existing );
		} else {
			/* translators: 1: post type and title, 2: local post ID. */
			$this->log[] = sprintf( __( 'Reused existing %1$s (#%2$d).', 'copy-posts-between-sites' ), $label, $existing );
		}
	}

	private function create( array $item ): void {
		$fields = $item['fields'];
		$new_id = 'attachment' === $fields['post_type'] ? $this->create_attachment( $item ) : $this->create_post( $item );

		if ( ! $new_id ) {
			return;
		}

		$this->map[ $item['id'] ]      = $new_id;
		$this->to_write[ $item['id'] ] = true;

		$this->set_language( $new_id, $item );

		// Re-apply the slug now that the language is known (WPML allows equal slugs across languages).
		if ( 'attachment' !== $fields['post_type'] && get_post_field( 'post_name', $new_id ) !== $fields['post_name'] ) {
			wp_update_post(
				array(
					'ID'        => $new_id,
					'post_name' => $fields['post_name'],
				)
			);
		}

		/* translators: 1: post type and title, 2: local post ID. */
		$this->log[] = sprintf( __( 'Created %1$s (#%2$d).', 'copy-posts-between-sites' ), label( $item ), $new_id );
	}

	/**
	 * @return int New post ID, or 0 on failure (logged).
	 */
	private function create_post( array $item ): int {
		$fields = $item['fields'];

		// wp_insert_post() expects slashed data; without wp_slash() backslashes in block JSON are lost.
		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => $fields['post_type'],
					'post_title'     => $fields['post_title'],
					'post_name'      => $fields['post_name'],
					'post_content'   => replace_urls( $fields['post_content'], $this->url_search, $this->url_replace ),
					'post_excerpt'   => $fields['post_excerpt'],
					'post_status'    => $fields['post_status'],
					'post_date'      => $fields['post_date'],
					'menu_order'     => $fields['menu_order'],
					'comment_status' => $fields['comment_status'],
					'ping_status'    => $fields['ping_status'],
					'post_password'  => $fields['post_password'],
				)
			),
			true
		);

		return $this->checked_id( $new_id, $item );
	}

	/**
	 * Extracts the attachment's files into the uploads folder (never overwriting a file)
	 * and registers the attachment.
	 *
	 * @return int New attachment ID, or 0 on failure (logged).
	 */
	private function create_attachment( array $item ): int {
		$fields   = $item['fields'];
		$uploads  = wp_get_upload_dir();
		$relative = $item['files'][0] ?? '';

		if ( '' === $relative || ! is_safe_file( $relative ) ) {
			/* translators: %s: post type and title. */
			$this->log[] = sprintf( __( 'SKIPPED %s: no valid file in the export.', 'copy-posts-between-sites' ), label( $item ) );
			return 0;
		}

		foreach ( $item['files'] as $file ) {
			$this->extract_file( $file, $uploads['basedir'] );
		}

		$path = $uploads['basedir'] . '/' . $relative;

		if ( ! is_file( $path ) ) {
			/* translators: %s: post type and title. */
			$this->log[] = sprintf( __( 'SKIPPED %s: file could not be written.', 'copy-posts-between-sites' ), label( $item ) );
			return 0;
		}

		$new_id = wp_insert_attachment(
			wp_slash(
				array(
					'post_title'     => $fields['post_title'],
					'post_content'   => $fields['post_content'],
					'post_excerpt'   => $fields['post_excerpt'],
					'post_mime_type' => $fields['post_mime_type'],
					'post_status'    => 'inherit',
					'post_date'      => $fields['post_date'],
					'guid'           => $uploads['baseurl'] . '/' . $relative,
				)
			),
			$path,
			0,
			true
		);

		return $this->checked_id( $new_id, $item );
	}

	/**
	 * Copies "files/{relative}" from the zip into the uploads folder, unless the file
	 * already exists or its name or type is not allowed.
	 */
	private function extract_file( string $relative, string $basedir ): void {
		$target = $basedir . '/' . $relative;

		if ( ! is_safe_file( $relative ) ) {
			/* translators: %s: file path. */
			$this->log[] = sprintf( __( 'SKIPPED file %s: name or type not allowed on this site.', 'copy-posts-between-sites' ), $relative );
			return;
		}

		if ( is_file( $target ) || false === $this->zip->locateName( 'files/' . $relative ) ) {
			return;
		}

		wp_mkdir_p( dirname( $target ) );

		$in = $this->zip->getStream( 'files/' . $relative );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams the file, so large media does not have to fit in memory; "x" never overwrites.
		$out = $in ? fopen( $target, 'xb' ) : false;

		if ( $in && $out ) {
			stream_copy_to_stream( $in, $out );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( $in ) {
			fclose( $in );
		}

		if ( $out ) {
			fclose( $out );
		}
		// phpcs:enable
	}

	/**
	 * @param int|\WP_Error $id Result of wp_insert_post() or wp_insert_attachment().
	 * @return int The ID, or 0 on error (logged).
	 */
	private function checked_id( $id, array $item ): int {
		if ( is_wp_error( $id ) ) {
			/* translators: 1: post type and title, 2: error message. */
			$this->log[] = sprintf( __( 'ERROR %1$s: %2$s', 'copy-posts-between-sites' ), label( $item ), $id->get_error_message() );
			return 0;
		}

		return (int) $id;
	}

	private function set_language( int $new_id, array $item ): void {
		if ( ! wpml_active() || ! $item['lang'] ) {
			return;
		}

		$element_type = 'post_' . $item['fields']['post_type'];
		$source_trid  = $item['lang']['trid'];
		$trid         = $this->trid_map[ $source_trid ] ?? false;

		do_action(
			'wpml_set_element_language_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			array(
				'element_id'           => $new_id,
				'element_type'         => $element_type,
				'trid'                 => $trid,
				'language_code'        => $item['lang']['code'],
				'source_language_code' => $trid ? $item['lang']['source'] : null,
			)
		);

		if ( ! $trid ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			$this->trid_map[ $source_trid ] = (int) apply_filters( 'wpml_element_trid', null, $new_id, $element_type );
		}
	}

	private function write( array $item ): void {
		$id     = $this->map[ $item['id'] ];
		$fields = $item['fields'];

		if ( 'attachment' !== $fields['post_type'] ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $id,
						'post_title'   => $fields['post_title'],
						'post_content' => replace_urls( $fields['post_content'], $this->url_search, $this->url_replace ),
						'post_excerpt' => $fields['post_excerpt'],
						'post_status'  => $fields['post_status'],
						'menu_order'   => $fields['menu_order'],
						'post_parent'  => $this->map[ $fields['post_parent'] ] ?? 0,
					)
				)
			);
		}

		$this->write_meta( $id, $item );

		foreach ( $item['terms'] as $taxonomy => $slugs ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				wp_set_object_terms( $id, $slugs, $taxonomy );
			}
		}

		clean_post_cache( $id );
	}

	/**
	 * Replaces the post's meta with the exported meta. Written directly (not through
	 * save_post), so WPML "copy" field sync cannot overwrite it.
	 */
	private function write_meta( int $id, array $item ): void {
		foreach ( array_keys( get_post_meta( $id ) ) as $key ) {
			if ( ! is_site_specific_meta( (string) $key ) ) {
				delete_post_meta( $id, wp_slash( (string) $key ) );
			}
		}

		foreach ( $item['meta'] as [ $key, $raw ] ) {
			$value = unserialize_meta( $raw );

			if ( contains_object( $value ) ) {
				/* translators: 1: local post ID, 2: meta key. */
				$this->log[] = sprintf( __( 'SKIPPED #%1$d meta "%2$s": it contains a PHP object, which is never imported.', 'copy-posts-between-sites' ), $id, $key );
				continue;
			}

			if ( in_array( $key, $item['refs'], true ) ) {
				$this->warn_unmapped( $id, $key, $value );
				$value = remap_ids( $value, $this->map );
			} else {
				$value = replace_urls( $value, $this->url_search, $this->url_replace );
			}

			add_post_meta( $id, wp_slash( $key ), wp_slash( $value ) );
		}

		add_post_meta( $id, SOURCE_META_KEY, wp_slash( $this->source_home . '#' . $item['id'] ) );
	}

	/**
	 * @param mixed $value Reference meta value.
	 */
	private function warn_unmapped( int $id, string $key, $value ): void {
		$unmapped = array_diff( ids_in_value( $value ), array_keys( $this->map ) );

		if ( $unmapped ) {
			/* translators: 1: local post ID, 2: meta key, 3: list of source post IDs. */
			$this->log[] = sprintf( __( 'WARNING #%1$d meta "%2$s" references posts not in the export: %3$s', 'copy-posts-between-sites' ), $id, $key, implode( ', ', $unmapped ) );
		}
	}
}

/**
 * Existing local post matching an import item: attachments by file path, other posts
 * by type, slug and (when WPML runs) language.
 */
function find_existing( array $item ): int {
	global $wpdb;

	$type = $item['fields']['post_type'];

	if ( 'attachment' === $type ) {
		$relative = $item['files'][0] ?? '';

		if ( '' === $relative ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-off lookup during import.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s", $relative ) );

		// Prefer the copy in the same language (WPML Media duplicates attachments per language).
		foreach ( $ids as $id ) {
			$lang = post_language( (int) $id, 'attachment' );

			if ( ! $item['lang'] || ! $lang || $lang['code'] === $item['lang']['code'] ) {
				return (int) $id;
			}
		}

		return (int) ( $ids[0] ?? 0 );
	}

	$slug = $item['fields']['post_name'];

	if ( '' === $slug ) {
		return 0;
	}

	if ( wpml_active() && $item['lang'] ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WPML has no API to find a post by slug and language.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 JOIN {$wpdb->prefix}icl_translations t ON t.element_id = p.ID AND t.element_type = %s
				 WHERE p.post_type = %s AND p.post_name = %s AND t.language_code = %s AND p.post_status <> 'trash'
				 LIMIT 1",
				'post_' . $type,
				$type,
				$slug,
				$item['lang']['code']
			)
		);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off lookup during import.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND post_status <> 'trash' LIMIT 1", $type, $slug ) );
}

/**
 * Human-readable name of an item for the log, e.g. page "About us".
 */
function label( array $item ): string {
	return sprintf( '%s "%s"', $item['fields']['post_type'], $item['fields']['post_title'] );
}
