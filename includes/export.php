<?php
/**
 * Export: builds a zip with manifest.json and the media files of the selected posts.
 *
 * @package CopyPosts
 */

namespace Codelibry\CopyPosts;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the export form (admin-post.php?action=copy_posts_export).
 */
function handle_export(): void {
	if ( ! can_export() ) {
		wp_die( esc_html__( 'You are not allowed to export content.', 'copy-posts-between-sites' ), 403 );
	}

	check_admin_referer( 'copy_posts_export' );

	if ( ! class_exists( 'ZipArchive' ) ) {
		wp_die( esc_html__( 'The PHP zip extension (ZipArchive) is required.', 'copy-posts-between-sites' ) );
	}

	$ids = requested_ids();

	if ( ! $ids ) {
		wp_die( esc_html__( 'No posts selected.', 'copy-posts-between-sites' ) );
	}

	[ $manifest, $files ] = build_manifest( $ids, ! empty( $_POST['include_deps'] ) );

	send_zip( $manifest, $files );
}

/**
 * Post IDs ticked in the table plus those typed in the "Extra IDs" field.
 *
 * @return int[]
 */
function requested_ids(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in handle_export().
	$ids   = array_map( 'absint', (array) wp_unslash( $_POST['ids'] ?? array() ) );
	$extra = sanitize_text_field( wp_unslash( $_POST['extra_ids'] ?? '' ) );
	// phpcs:enable

	foreach ( preg_split( '/[\s,]+/', $extra, -1, PREG_SPLIT_NO_EMPTY ) as $id ) {
		$ids[] = absint( $id );
	}

	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Walks the selected posts and everything they reference (media always, other
 * posts when $include_deps is set).
 *
 * @param int[] $ids          Selected post IDs.
 * @param bool  $include_deps Whether to follow references to non-media posts.
 * @return array{0: array, 1: array<string, string>} The manifest and a map of zip path => file path.
 */
function build_manifest( array $ids, bool $include_deps ): array {
	$uploads  = wp_get_upload_dir();
	$manifest = array(
		'version' => FORMAT_VERSION,
		'source'  => array(
			'home'    => home_url(),
			'uploads' => $uploads['baseurl'],
		),
		'posts'   => array(),
	);
	$files    = array();
	$queue    = $ids;
	$seen     = array();

	while ( $queue ) {
		$id = array_shift( $queue );

		if ( isset( $seen[ $id ] ) ) {
			continue;
		}

		$seen[ $id ] = true;
		$post        = get_post( $id );

		if ( ! $post || ! current_user_can( 'read_post', $id ) ) {
			continue;
		}

		$meta     = get_post_meta( $id );
		$ref_keys = reference_keys( $meta );

		foreach ( referenced_ids( $meta, $ref_keys ) as $ref ) {
			$ref_post = get_post( $ref );

			if ( $ref_post && ( $include_deps || 'attachment' === $ref_post->post_type ) ) {
				$queue[] = $ref;
			}
		}

		$item_files = 'attachment' === $post->post_type ? attachment_files( $id, $uploads['basedir'] ) : array();

		foreach ( $item_files as $relative ) {
			$files[ $relative ] = $uploads['basedir'] . '/' . $relative;
		}

		$manifest['posts'][] = array(
			'id'       => $id,
			'selected' => in_array( $id, $ids, true ),
			'fields'   => array(
				'post_type'      => $post->post_type,
				'post_title'     => $post->post_title,
				'post_name'      => $post->post_name,
				'post_content'   => $post->post_content,
				'post_excerpt'   => $post->post_excerpt,
				'post_status'    => $post->post_status,
				'post_date'      => $post->post_date,
				'post_parent'    => $post->post_parent,
				'post_mime_type' => $post->post_mime_type,
				'menu_order'     => $post->menu_order,
				'comment_status' => $post->comment_status,
				'ping_status'    => $post->ping_status,
				'post_password'  => $post->post_password,
			),
			'meta'     => exportable_meta( $meta ),
			'refs'     => $ref_keys,
			'terms'    => 'attachment' === $post->post_type ? array() : post_terms( $post ),
			'lang'     => post_language( $id, $post->post_type ),
			'files'    => $item_files,
		);
	}

	return array( $manifest, $files );
}

/**
 * Meta rows as [key, raw value] pairs, without site-specific keys.
 *
 * @param array<string, string[]> $meta All meta of the post.
 * @return array<int, array{0: string, 1: string}>
 */
function exportable_meta( array $meta ): array {
	$rows = array();

	foreach ( $meta as $key => $values ) {
		if ( is_site_specific_meta( (string) $key ) ) {
			continue;
		}

		foreach ( $values as $raw ) {
			$rows[] = array( (string) $key, $raw );
		}
	}

	return $rows;
}

/**
 * Post IDs stored in the given reference meta keys.
 *
 * @param array<string, string[]> $meta     All meta of the post.
 * @param string[]                $ref_keys Keys whose values are post IDs.
 * @return int[]
 */
function referenced_ids( array $meta, array $ref_keys ): array {
	$ids = array();

	foreach ( $ref_keys as $key ) {
		foreach ( $meta[ $key ] as $raw ) {
			$ids = array_merge( $ids, ids_in_value( unserialize_meta( $raw ) ) );
		}
	}

	return $ids;
}

/**
 * Files of an attachment (the original, its sizes and the pre-scaled original),
 * relative to the uploads folder.
 *
 * @return string[]
 */
function attachment_files( int $id, string $basedir ): array {
	$relative = (string) get_post_meta( $id, '_wp_attached_file', true );
	$metadata = wp_get_attachment_metadata( $id );
	$dir      = '.' === dirname( $relative ) ? '' : dirname( $relative ) . '/';
	$names    = array( basename( $relative ) );

	if ( is_array( $metadata ) ) {
		foreach ( $metadata['sizes'] ?? array() as $size ) {
			$names[] = $size['file'] ?? '';
		}

		$names[] = $metadata['original_image'] ?? '';
	}

	$files = array();

	foreach ( array_unique( array_filter( $names ) ) as $name ) {
		// Never let a crafted meta value pull files from outside the uploads folder into the zip.
		if ( is_safe_file( $dir . $name ) && is_file( $basedir . '/' . $dir . $name ) ) {
			$files[] = $dir . $name;
		}
	}

	return $files;
}

/**
 * Term slugs of a post, by taxonomy.
 *
 * @return array<string, string[]>
 */
function post_terms( \WP_Post $post ): array {
	$terms = array();

	foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
		$slugs = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'slugs' ) );

		if ( $slugs && ! is_wp_error( $slugs ) ) {
			$terms[ $taxonomy ] = $slugs;
		}
	}

	return $terms;
}

/**
 * Streams the zip to the browser and ends the request.
 *
 * @param array                 $manifest Export manifest.
 * @param array<string, string> $files    Map of path relative to uploads => absolute file path.
 */
function send_zip( array $manifest, array $files ): void {
	// Built in the protected upload folder, not the system temp dir. A cancelled download
	// ends the request before the file is deleted; delete_stale_uploads() removes it later.
	delete_stale_uploads();
	$tmp = prepare_upload_dir() ? upload_dir() . 'copy-posts-export-' . wp_generate_password( 32, false ) . '.zip' : '';
	$zip = new \ZipArchive();

	if ( '' === $tmp || true !== $zip->open( $tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
		wp_delete_file( $tmp );
		wp_die( esc_html__( 'Cannot create the zip file.', 'copy-posts-between-sites' ) );
	}

	$zip->addFromString( 'manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

	foreach ( $files as $relative => $path ) {
		$zip->addFile( $path, 'files/' . $relative );
	}

	$zip->close();

	nocache_headers();
	header( 'Content-Type: application/zip' );
	header( 'Content-Disposition: attachment; filename="copy-posts-' . gmdate( 'Ymd-His' ) . '.zip"' );
	header( 'Content-Length: ' . filesize( $tmp ) );
	header( 'X-Content-Type-Options: nosniff' );
	readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streams the download without loading it into memory.
	wp_delete_file( $tmp );
	exit;
}
