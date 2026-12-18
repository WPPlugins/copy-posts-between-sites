<?php
/**
 * Plugin Name:       Copy Posts Between Sites
 * Description:       Export selected posts of any post type (with meta, ACF references, media files and WPML language links) to a zip, and import it on another site.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Codelibry
 * Author URI:        https://codelibry.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       copy-posts-between-sites
 *
 * @package CopyPosts
 */

namespace Codelibry\CopyPosts;

defined( 'ABSPATH' ) || exit;

const SLUG           = 'copy-posts-between-sites';
const VERSION        = '1.1.0';
const FORMAT_VERSION = 1;

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/export.php';
require_once __DIR__ . '/includes/import.php';
require_once __DIR__ . '/includes/admin.php';

add_action( 'admin_menu', __NAMESPACE__ . '\\add_admin_page' );
add_action( 'admin_post_copy_posts_export', __NAMESPACE__ . '\\handle_export' );
add_action( 'wp_ajax_copy_posts_chunk', __NAMESPACE__ . '\\handle_chunk' );
