<?php
/**
 * Helpers shared by export and import.
 *
 * @package CopyPosts
 */

namespace Codelibry\CopyPosts;

defined( 'ABSPATH' ) || exit;

/**
 * Meta that is site-specific: never exported, never written or deleted on import.
 * "_wp_attached_file" is set by WordPress itself from the validated file path.
 * "_content_transfer_source" and "_ct_source" are the marker keys of earlier versions.
 */
const SITE_SPECIFIC_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_attached_file', '_copy_posts_source', '_content_transfer_source', '_ct_source' );

/** Meta key that records where an imported post came from. */
const SOURCE_META_KEY = '_copy_posts_source';

/**
 * File types never written to the uploads folder, even when the site allows them:
 * uploads are served from the site's own origin, so markup or scripts there run as the site.
 */
const BLOCKED_EXTENSIONS = array( 'htm', 'html', 'xhtml', 'shtml', 'js', 'swf', 'php', 'phtml', 'phar' );

/** ACF field types whose values are post IDs. */
const ACF_REFERENCE_TYPES = array( 'image', 'file', 'gallery', 'post_object', 'relationship', 'page_link' );

function can_export(): bool {
	return current_user_can( 'export' );
}

/**
 * Import writes raw post content, meta and files, so it needs every capability
 * that would let the user write the same data by hand.
 */
function can_import(): bool {
	return current_user_can( 'import' ) && current_user_can( 'upload_files' ) && current_user_can( 'unfiltered_html' );
}

function is_site_specific_meta( string $key ): bool {
	return in_array( $key, SITE_SPECIFIC_META, true ) || str_starts_with( $key, '_wpml' ) || str_starts_with( $key, '_icl' );
}

function wpml_active(): bool {
	return defined( 'ICL_SITEPRESS_VERSION' );
}

/**
 * WPML language of a post, or null when WPML is not active or the post has no language.
 *
 * @return array{code: string, trid: int, source: ?string}|null
 */
function post_language( int $id, string $post_type ): ?array {
	if ( ! wpml_active() ) {
		return null;
	}

	$details = apply_filters(
		'wpml_element_language_details', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		null,
		array(
			'element_id'   => $id,
			'element_type' => 'post_' . $post_type,
		)
	);

	if ( ! $details || empty( $details->language_code ) ) {
		return null;
	}

	return array(
		'code'   => $details->language_code,
		'trid'   => (int) $details->trid,
		'source' => $details->source_language_code ? $details->source_language_code : null,
	);
}

/**
 * Unserializes a raw meta value without ever creating objects. Objects come back as
 * __PHP_Incomplete_Class, which contains_object() detects. A broken serialized string
 * is returned as is.
 *
 * @param mixed $raw Raw meta value.
 * @return mixed
 */
function unserialize_meta( $raw ) {
	if ( ! is_serialized( $raw ) ) {
		return $raw;
	}

	$raw = trim( $raw );

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- allowed_classes false blocks object injection; maybe_unserialize() has no such option.
	$value = @unserialize( $raw, array( 'allowed_classes' => false ) );

	return ( false === $value && 'b:0;' !== $raw ) ? $raw : $value;
}

/**
 * Whether a value holds an object anywhere. Saving such a value would let WordPress
 * instantiate the object the next time it reads the meta (PHP object injection).
 *
 * @param mixed $value Value to check.
 */
function contains_object( $value ): bool {
	if ( is_object( $value ) ) {
		return true;
	}

	if ( is_array( $value ) ) {
		foreach ( $value as $item ) {
			if ( contains_object( $item ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Meta keys of a post whose values are post IDs: the featured image, plus ACF fields
 * found through the "_{key}" reference meta. This works for nested repeater and
 * flexible content rows, because ACF stores every sub field as its own meta row.
 *
 * @param array<string, string[]> $meta All meta of the post, as get_post_meta() returns it.
 * @return string[]
 */
function reference_keys( array $meta ): array {
	$keys = isset( $meta['_thumbnail_id'] ) ? array( '_thumbnail_id' ) : array();

	if ( ! function_exists( 'acf_get_field' ) ) {
		return $keys;
	}

	foreach ( array_keys( $meta ) as $key ) {
		$field_key = $meta[ '_' . $key ][0] ?? '';

		if ( ! is_string( $field_key ) || ! str_starts_with( $field_key, 'field_' ) ) {
			continue;
		}

		$field = acf_get_field( $field_key );

		// Clone fields store keys as "field_parent_field_child": fall back to the child key.
		$child_at = strrpos( $field_key, 'field_' );

		if ( ! $field && $child_at > 0 ) {
			$field = acf_get_field( substr( $field_key, $child_at ) );
		}

		if ( $field && in_array( $field['type'], ACF_REFERENCE_TYPES, true ) ) {
			$keys[] = (string) $key;
		}
	}

	return $keys;
}

/**
 * Post IDs found in a reference meta value (a single ID or a list of IDs).
 *
 * @param mixed $value Unserialized meta value.
 * @return int[]
 */
function ids_in_value( $value ): array {
	$ids = array();

	foreach ( (array) $value as $item ) {
		if ( is_numeric( $item ) && (int) $item > 0 ) {
			$ids[] = (int) $item;
		}
	}

	return $ids;
}

/**
 * Whether a path relative to the uploads folder is safe to read or write: every part
 * must be a clean file name (no "..", no slashes or drive letters) and the extension
 * must be a type this site accepts for upload.
 */
function is_safe_file( string $relative ): bool {
	foreach ( explode( '/', $relative ) as $part ) {
		if ( '' === $part || sanitize_file_name( $part ) !== $part ) {
			return false;
		}
	}

	$type = wp_check_filetype( $relative );

	return $type['ext'] && ! in_array( strtolower( $type['ext'] ), BLOCKED_EXTENSIONS, true );
}
