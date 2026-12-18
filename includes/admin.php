<?php
/**
 * Admin page under Tools > Copy Posts.
 *
 * @package CopyPosts
 */

namespace Codelibry\CopyPosts;

defined( 'ABSPATH' ) || exit;

/** Posts listed in the export table. Older posts are found by search or "Extra IDs". */
const LIST_LIMIT = 300;

function add_admin_page(): void {
	$hook = add_management_page(
		__( 'Copy Posts Between Sites', 'copy-posts-between-sites' ),
		__( 'Copy Posts', 'copy-posts-between-sites' ),
		'export',
		SLUG,
		__NAMESPACE__ . '\\render_page'
	);

	if ( $hook ) {
		add_action( 'load-' . $hook, __NAMESPACE__ . '\\enqueue_assets' );
	}
}

function enqueue_assets(): void {
	wp_enqueue_script( 'copy-posts-import', plugins_url( 'assets/import.js', __DIR__ ), array( 'wp-i18n' ), VERSION, true );
	wp_set_script_translations( 'copy-posts-import', 'copy-posts-between-sites' );
}

function render_page(): void {
	if ( ! can_export() ) {
		return;
	}

	$log = handle_import_form();

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
	$types  = get_post_types( array( 'show_ui' => true ), 'objects' );
	$type   = sanitize_key( wp_unslash( $_GET['copy_posts_type'] ?? 'page' ) );
	$type   = isset( $types[ $type ] ) ? $type : 'page';
	$search = sanitize_text_field( wp_unslash( $_GET['copy_posts_search'] ?? '' ) );
	// phpcs:enable

	$posts = get_posts(
		array(
			'post_type'        => $type,
			'post_status'      => 'any',
			'posts_per_page'   => LIST_LIMIT,
			'orderby'          => 'modified',
			's'                => $search,
		)
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Copy Posts Between Sites', 'copy-posts-between-sites' ); ?></h1>

		<?php if ( null !== $log ) : ?>
			<div class="notice notice-info">
				<pre style="white-space:pre-wrap"><?php echo esc_html( implode( "\n", $log ? $log : array( __( 'Nothing to import.', 'copy-posts-between-sites' ) ) ) ); ?></pre>
			</div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Export', 'copy-posts-between-sites' ); ?></h2>

		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( SLUG ); ?>">
			<label class="screen-reader-text" for="copy-posts-type"><?php esc_html_e( 'Post type', 'copy-posts-between-sites' ); ?></label>
			<select name="copy_posts_type" id="copy-posts-type">
				<?php foreach ( $types as $type_object ) : ?>
					<option value="<?php echo esc_attr( $type_object->name ); ?>" <?php selected( $type, $type_object->name ); ?>>
						<?php echo esc_html( $type_object->label . ' (' . $type_object->name . ')' ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<label class="screen-reader-text" for="copy-posts-search"><?php esc_html_e( 'Search', 'copy-posts-between-sites' ); ?></label>
			<input type="search" name="copy_posts_search" id="copy-posts-search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search…', 'copy-posts-between-sites' ); ?>">
			<button class="button"><?php esc_html_e( 'Filter', 'copy-posts-between-sites' ); ?></button>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="copy_posts_export">
			<?php wp_nonce_field( 'copy_posts_export' ); ?>

			<table class="widefat striped" style="margin-top:10px">
				<thead>
					<tr>
						<td class="check-column"></td>
						<th scope="col"><?php esc_html_e( 'Title', 'copy-posts-between-sites' ); ?></th>
						<th scope="col"><?php esc_html_e( 'ID', 'copy-posts-between-sites' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Slug', 'copy-posts-between-sites' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'copy-posts-between-sites' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Language', 'copy-posts-between-sites' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $posts as $post ) : ?>
					<?php
					$lang     = post_language( $post->ID, $post->post_type );
					$title    = '' === $post->post_title ? __( '(no title)', 'copy-posts-between-sites' ) : $post->post_title;
					$check_id = 'copy-posts-post-' . $post->ID;
					?>
					<tr>
						<th scope="row" class="check-column">
							<input type="checkbox" name="ids[]" id="<?php echo esc_attr( $check_id ); ?>" value="<?php echo (int) $post->ID; ?>">
						</th>
						<td><label for="<?php echo esc_attr( $check_id ); ?>"><?php echo esc_html( $title ); ?></label></td>
						<td><?php echo (int) $post->ID; ?></td>
						<td><?php echo esc_html( $post->post_name ); ?></td>
						<td><?php echo esc_html( $post->post_status ); ?></td>
						<td><?php echo esc_html( $lang['code'] ?? '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<p>
				<label>
					<?php esc_html_e( 'Extra IDs (any post type, comma separated):', 'copy-posts-between-sites' ); ?>
					<input type="text" name="extra_ids" class="regular-text">
				</label>
			</p>
			<p>
				<label>
					<input type="checkbox" name="include_deps" value="1" checked>
					<?php esc_html_e( 'Include referenced posts (ACF post object / relationship fields, e.g. forms, reusable blocks). Images and files are always included.', 'copy-posts-between-sites' ); ?>
				</label>
			</p>
			<p><button class="button button-primary"><?php esc_html_e( 'Export selected', 'copy-posts-between-sites' ); ?></button></p>
		</form>

		<hr>

		<h2><?php esc_html_e( 'Import', 'copy-posts-between-sites' ); ?></h2>

		<?php if ( ! can_import() ) : ?>
			<p><?php esc_html_e( 'Import needs the import, upload_files and unfiltered_html capabilities. On multisite, only super admins have unfiltered_html.', 'copy-posts-between-sites' ); ?></p>
		<?php else : ?>
			<?php // The zip is sent in chunks by assets/import.js; this form then submits only the upload token. ?>
			<form method="post" id="copy-posts-import">
				<?php wp_nonce_field( 'copy_posts_import' ); ?>
				<input type="hidden" name="copy_posts_import" value="1">
				<input type="hidden" name="token" value="">
				<p>
					<label for="copy-posts-file"><?php esc_html_e( 'Export zip:', 'copy-posts-between-sites' ); ?></label>
					<input type="file" id="copy-posts-file" accept=".zip" required>
				</p>
				<p>
					<label>
						<?php esc_html_e( 'If a selected post with the same slug, type and language exists:', 'copy-posts-between-sites' ); ?>
						<select name="mode">
							<option value="skip"><?php esc_html_e( 'Skip it (keep existing)', 'copy-posts-between-sites' ); ?></option>
							<option value="overwrite"><?php esc_html_e( 'Overwrite it', 'copy-posts-between-sites' ); ?></option>
							<option value="new"><?php esc_html_e( 'Create a new copy', 'copy-posts-between-sites' ); ?></option>
						</select>
					</label>
				</p>
				<p class="description"><?php esc_html_e( 'Referenced posts and images that already exist are always reused, never overwritten. Only import files from sources you trust.', 'copy-posts-between-sites' ); ?></p>
				<p><button class="button button-primary"><?php esc_html_e( 'Import', 'copy-posts-between-sites' ); ?></button></p>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
