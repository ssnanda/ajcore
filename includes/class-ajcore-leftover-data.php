<?php
/**
 * Settings → System → Leftover Plugin Data.
 *
 * Uninstalling a plugin/theme in WordPress often leaves its options, custom tables, posts of its
 * post types, taxonomy terms and user/post meta behind. This lists what is left for known removed
 * plugins and deletes it on request: a JSON backup of every row is written to
 * uploads/ajcore-backups/ first, and nothing is deleted if the backup fails.
 *
 * Guards: a plugin is only cleanable when its files are gone from the site (not just deactivated),
 * and post types / taxonomies are only touched when nothing on the site registers them.
 *
 * Runs per site: Synchy does not sync deletions like these, so clean each site (DDEV first, or a
 * later DDEV → live push can bring posts back).
 *
 * @package AJCore
 */

defined( 'ABSPATH' ) || exit;

class AJCore_Leftover_Data {

	const BACKUP_PREFIX = 'leftovers-';

	public static function init() {
		add_action( 'admin_post_ajcore_leftovers_clean', array( __CLASS__, 'handle_clean' ) );
		add_action( 'admin_post_ajcore_leftovers_download', array( __CLASS__, 'handle_download' ) );
	}

	/** Known removed plugins/themes and where their data lives. LIKE patterns are raw (escaped here). */
	public static function profiles() {
		return array(
			'lifterlms'      => array(
				'label'      => 'LifterLMS',
				'installed'  => WP_PLUGIN_DIR . '/lifterlms',
				'options'    => array( 'lifterlms_', 'llms_', '_transient_llms_', '_transient_timeout_llms_', '_site_transient_llms_', '_site_transient_timeout_llms_', 'widget_course_syllabus', 'widget_course_progress', 'widget_lifterlms_' ),
				'tables'     => array( 'lifterlms_' ),
				'post_types' => array( 'course', 'lesson', 'section', 'llms_access_plan', 'llms_form', 'llms_question', 'llms_quiz', 'llms_membership', 'llms_order', 'llms_transaction', 'llms_certificate', 'llms_my_certificate', 'llms_achievement', 'llms_my_achievement', 'llms_engagement', 'llms_email', 'llms_coupon', 'llms_voucher', 'llms_review', 'llms_notification' ),
				'taxonomies' => array( 'course_cat', 'course_tag', 'course_difficulty', 'course_track', 'membership_cat', 'membership_tag', 'llms_product_visibility', 'llms_access_plan_visibility' ),
				'usermeta'   => array( 'llms_', '_llms_' ),
				'postmeta'   => array( '_llms_' ),
			),
			'fluentforms'    => array(
				'label'      => 'Fluent Forms',
				'installed'  => WP_PLUGIN_DIR . '/fluentform',
				'options'    => array( 'fluentform', '_fluentform', '__fluentform', '_transient_fluentform', '_transient_timeout_fluentform' ),
				'tables'     => array( 'fluentform_' ),
				'post_types' => array(),
				'taxonomies' => array(),
				'usermeta'   => array( '_fluentform' ),
				'postmeta'   => array(),
			),
			'profilebuilder' => array(
				'label'      => 'Profile Builder',
				'installed'  => WP_PLUGIN_DIR . '/profile-builder',
				'options'    => array( 'wppb_', 'cozmos_wppb', '_transient_wppb', '_transient_timeout_wppb' ),
				'tables'     => array(),
				'post_types' => array( 'wppb-rf-cpt', 'wppb-epf-cpt', 'wppb-ul-cpt' ),
				'taxonomies' => array(),
				'usermeta'   => array( 'wppb_' ),
				'postmeta'   => array(),
			),
			'astra'          => array(
				'label'      => 'Astra theme',
				'installed'  => get_theme_root() . '/astra',
				'options'    => array( 'astra-', 'astra_', 'theme_mods_astra', '_transient_astra', '_transient_timeout_astra' ),
				'tables'     => array(),
				'post_types' => array( 'astra-advanced-hook' ),
				'taxonomies' => array(),
				'usermeta'   => array( 'astra-' ),
				'postmeta'   => array(),
			),
		);
	}

	private static function like_where( $column, array $prefixes ) {
		global $wpdb;
		$parts = array();
		foreach ( $prefixes as $prefix ) {
			$parts[] = $wpdb->prepare( "{$column} LIKE %s", $wpdb->esc_like( $prefix ) . '%' );
		}
		return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '0=1';
	}

	/** Post types / taxonomies of the profile that nothing on this site registers. */
	private static function dead_post_types( array $p ) {
		return array_values( array_filter( $p['post_types'], function ( $t ) { return ! post_type_exists( $t ); } ) );
	}

	private static function dead_taxonomies( array $p ) {
		return array_values( array_filter( $p['taxonomies'], function ( $t ) { return ! taxonomy_exists( $t ); } ) );
	}

	private static function tables( array $p ) {
		global $wpdb;
		$out = array();
		foreach ( $p['tables'] as $prefix ) {
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $prefix ) . '%' ) ) as $t ) {
				$out[] = (string) $t;
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function in_list( array $values ) {
		global $wpdb;
		return implode( ',', array_map( function ( $v ) use ( $wpdb ) { return $wpdb->prepare( '%s', $v ); }, $values ) );
	}

	/** What is left for one profile: counts only. */
	public static function inventory( $id ) {
		global $wpdb;
		$profiles = self::profiles();
		$p        = $profiles[ $id ];
		$inv      = array(
			'installed'  => file_exists( $p['installed'] ),
			'options'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE " . self::like_where( 'option_name', $p['options'] ) ),
			'tables'     => array(),
			'posts'      => array(),
			'terms'      => 0,
			'usermeta'   => $p['usermeta'] ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE " . self::like_where( 'meta_key', $p['usermeta'] ) ) : 0,
			'postmeta'   => 0, // set below: only meta on posts that are NOT being deleted
		);
		$types = self::dead_post_types( $p );
		if ( $p['postmeta'] ) {
			$not_ours = $types ? " AND post_id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type IN (" . self::in_list( $types ) . '))' : '';
			$inv['postmeta'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE " . self::like_where( 'meta_key', $p['postmeta'] ) . $not_ours );
		}
		foreach ( self::tables( $p ) as $t ) {
			$inv['tables'][ $t ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t}`" );
		}
		if ( $types ) {
			foreach ( (array) $wpdb->get_results( "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type IN (" . self::in_list( $types ) . ') GROUP BY post_type ORDER BY n DESC' ) as $r ) {
				$inv['posts'][ $r->post_type ] = (int) $r->n;
			}
		}
		$taxes = self::dead_taxonomies( $p );
		if ( $taxes ) {
			$inv['terms'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy IN (" . self::in_list( $taxes ) . ')' );
		}
		$inv['total'] = $inv['options'] + count( $inv['tables'] ) + array_sum( $inv['posts'] ) + $inv['terms'] + $inv['usermeta'] + $inv['postmeta'];
		return $inv;
	}

	private static function backup_dir() {
		$upload = wp_upload_dir();
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'upload_dir', $upload['error'] );
		}
		$dir = trailingslashit( $upload['basedir'] ) . 'ajcore-backups';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'backup_dir', __( 'Could not create the backup folder.', 'ajforms' ) );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Deny from all\n" );
		}
		return $dir;
	}

	/** Back up every row, then delete. Returns array( file, counts ) or WP_Error. */
	public static function clean( $id ) {
		global $wpdb;
		$profiles = self::profiles();
		if ( ! isset( $profiles[ $id ] ) ) {
			return new WP_Error( 'unknown', __( 'Unknown plugin.', 'ajforms' ) );
		}
		$p = $profiles[ $id ];
		if ( file_exists( $p['installed'] ) ) {
			return new WP_Error( 'installed', sprintf( __( '%s is still installed. Delete it from Plugins/Themes first.', 'ajforms' ), $p['label'] ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );

		$types     = self::dead_post_types( $p );
		$taxes     = self::dead_taxonomies( $p );
		$tables    = self::tables( $p );
		$post_ids  = $types ? array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN (" . self::in_list( $types ) . ')' ) ) : array();
		// Revisions of those posts go with them.
		if ( $post_ids ) {
			$post_ids = array_merge( $post_ids, array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent IN (" . implode( ',', $post_ids ) . ')' ) ) );
		}
		$tt_ids    = $taxes ? array_map( 'intval', (array) $wpdb->get_col( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN (" . self::in_list( $taxes ) . ')' ) ) : array();
		$ids_sql   = $post_ids ? implode( ',', $post_ids ) : '0';
		$tt_sql    = $tt_ids ? implode( ',', $tt_ids ) : '0';

		// 1. Backup.
		$backup = array(
			'created_at' => current_time( 'mysql' ),
			'site_url'   => home_url( '/' ),
			'database'   => DB_NAME,
			'prefix'     => $wpdb->prefix,
			'plugin'     => $p['label'],
			'options'    => $wpdb->get_results( "SELECT * FROM {$wpdb->options} WHERE " . self::like_where( 'option_name', $p['options'] ), ARRAY_A ),
			'usermeta'   => $p['usermeta'] ? $wpdb->get_results( "SELECT * FROM {$wpdb->usermeta} WHERE " . self::like_where( 'meta_key', $p['usermeta'] ), ARRAY_A ) : array(),
			'postmeta_on_other_posts' => $p['postmeta'] ? $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id NOT IN ({$ids_sql}) AND " . self::like_where( 'meta_key', $p['postmeta'] ), ARRAY_A ) : array(),
			'posts'      => $post_ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->posts} WHERE ID IN ({$ids_sql})", ARRAY_A ) : array(),
			'postmeta'   => $post_ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE post_id IN ({$ids_sql})", ARRAY_A ) : array(),
			'comments'   => $post_ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID IN ({$ids_sql})", ARRAY_A ) : array(),
			'term_relationships' => $wpdb->get_results( "SELECT * FROM {$wpdb->term_relationships} WHERE object_id IN ({$ids_sql}) OR term_taxonomy_id IN ({$tt_sql})", ARRAY_A ),
			'term_taxonomy' => $tt_ids ? $wpdb->get_results( "SELECT * FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$tt_sql})", ARRAY_A ) : array(),
			'terms'      => $tt_ids ? $wpdb->get_results( "SELECT t.* FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.term_taxonomy_id IN ({$tt_sql})", ARRAY_A ) : array(),
			'tables'     => array(),
		);
		foreach ( $tables as $t ) {
			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$t}`", ARRAY_N );
			$backup['tables'][ $t ] = array(
				'create' => $create ? $create[1] : '',
				'rows'   => $wpdb->get_results( "SELECT * FROM `{$t}`", ARRAY_A ),
			);
		}
		$dir = self::backup_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$file = self::BACKUP_PREFIX . $id . '-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false ) . '.json';
		$json = wp_json_encode( $backup );
		if ( ! $json || false === file_put_contents( $dir . '/' . $file, $json ) ) {
			return new WP_Error( 'backup_failed', __( 'Backup could not be written; nothing was deleted.', 'ajforms' ) );
		}

		// 2. Delete.
		$counts = array( 'posts' => 0, 'terms' => count( $tt_ids ), 'options' => 0, 'tables' => 0, 'usermeta' => 0, 'postmeta' => 0 );
		foreach ( $post_ids as $pid ) {
			if ( wp_delete_post( $pid, true ) ) {
				++$counts['posts'];
			}
		}
		if ( $tt_ids ) {
			$term_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$tt_sql})" ) );
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ({$tt_sql})" );
			$wpdb->query( "DELETE FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id IN ({$tt_sql})" );
			if ( $term_ids ) {
				// Only terms no other taxonomy still uses.
				$orphan = array_map( 'intval', (array) $wpdb->get_col( "SELECT t.term_id FROM {$wpdb->terms} t LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_id IN (" . implode( ',', $term_ids ) . ') AND tt.term_id IS NULL' ) );
				if ( $orphan ) {
					$wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE term_id IN (" . implode( ',', $orphan ) . ')' );
					$wpdb->query( "DELETE FROM {$wpdb->terms} WHERE term_id IN (" . implode( ',', $orphan ) . ')' );
				}
			}
		}
		foreach ( wp_list_pluck( $backup['options'], 'option_name' ) as $name ) {
			if ( delete_option( $name ) ) {
				++$counts['options'];
			}
		}
		if ( $p['usermeta'] ) {
			$counts['usermeta'] = (int) $wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE " . self::like_where( 'meta_key', $p['usermeta'] ) );
		}
		if ( $p['postmeta'] ) {
			$counts['postmeta'] = (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE " . self::like_where( 'meta_key', $p['postmeta'] ) );
		}
		foreach ( $tables as $t ) {
			if ( false !== $wpdb->query( "DROP TABLE IF EXISTS `{$t}`" ) ) {
				++$counts['tables'];
			}
		}
		wp_cache_flush();

		return array( 'file' => $file, 'counts' => $counts );
	}

	private static function section_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => 'ajforms-settings', 'section' => 'leftovers' ), $args ), admin_url( 'admin.php' ) );
	}

	public static function download_url( $file ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'ajcore_leftovers_download', 'file' => $file ), admin_url( 'admin-post.php' ) ), 'ajcore_leftovers_download_' . $file );
	}

	public static function handle_clean() {
		$id = isset( $_POST['profile'] ) ? sanitize_key( wp_unslash( $_POST['profile'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ajforms' ) );
		}
		check_admin_referer( 'ajcore_leftovers_clean_' . $id );
		$result = self::clean( $id );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( self::section_url( array( 'leftovers-error' => rawurlencode( $result->get_error_message() ) ) ) );
			exit;
		}
		$profiles = self::profiles();
		set_transient( 'ajcore_leftovers_result_' . get_current_user_id(), array( 'label' => $profiles[ $id ]['label'], 'file' => $result['file'], 'counts' => $result['counts'] ), HOUR_IN_SECONDS );
		wp_safe_redirect( self::section_url( array( 'leftovers-done' => 1 ) ) );
		exit;
	}

	public static function handle_download() {
		$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) || 0 !== strpos( $file, self::BACKUP_PREFIX ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ajforms' ) );
		}
		check_admin_referer( 'ajcore_leftovers_download_' . $file );
		$dir = self::backup_dir();
		if ( is_wp_error( $dir ) || ! is_readable( $dir . '/' . $file ) ) {
			wp_die( esc_html__( 'Backup not found.', 'ajforms' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . filesize( $dir . '/' . $file ) );
		readfile( $dir . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function render() {
		$profiles = self::profiles();
		$done     = isset( $_GET['leftovers-done'] ) ? get_transient( 'ajcore_leftovers_result_' . get_current_user_id() ) : false;
		$dir      = self::backup_dir();
		$backups  = is_wp_error( $dir ) ? array() : array_reverse( (array) glob( $dir . '/' . self::BACKUP_PREFIX . '*.json' ) );
		?>
		<div class="ajforms-settings-card">
			<?php if ( $done ) : ?>
				<div class="notice notice-success inline"><p>
					<?php
					$c = $done['counts'];
					echo esc_html( sprintf( __( '%1$s cleaned: %2$d posts, %3$d terms, %4$d options, %5$d tables, %6$d user meta, %7$d post meta.', 'ajforms' ), $done['label'], $c['posts'], $c['terms'], $c['options'], $c['tables'], $c['usermeta'], $c['postmeta'] ) );
					?>
					<a href="<?php echo esc_url( self::download_url( $done['file'] ) ); ?>"><?php esc_html_e( 'Download backup', 'ajforms' ); ?></a>
				</p></div>
			<?php endif; ?>
			<?php if ( ! empty( $_GET['leftovers-error'] ) ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['leftovers-error'] ) ) ); ?></p></div>
			<?php endif; ?>
			<div class="ajcore-section-head"><div><h2 style="margin:0;"><?php esc_html_e( 'Leftover Plugin Data', 'ajforms' ); ?></h2></div>
				<span class="description"><?php esc_html_e( 'Backs up to uploads/ajcore-backups before deleting · per site, not synced', 'ajforms' ); ?></span>
			</div>
			<table class="widefat striped" style="margin-top:10px;">
				<thead><tr><th><?php esc_html_e( 'Plugin', 'ajforms' ); ?></th><th><?php esc_html_e( 'Left behind', 'ajforms' ); ?></th><th></th></tr></thead>
				<tbody>
					<?php foreach ( $profiles as $id => $p ) : ?>
						<?php $inv = self::inventory( $id ); ?>
						<tr>
							<td style="white-space:nowrap;"><strong><?php echo esc_html( $p['label'] ); ?></strong>
								<?php if ( $inv['installed'] ) : ?><div class="description"><?php esc_html_e( 'Still installed', 'ajforms' ); ?></div><?php endif; ?></td>
							<td>
								<?php
								$bits = array();
								foreach ( $inv['posts'] as $type => $n ) {
									$bits[] = sprintf( '%s %d', $type, $n );
								}
								if ( $inv['terms'] ) {
									$bits[] = sprintf( __( 'terms %d', 'ajforms' ), $inv['terms'] );
								}
								if ( $inv['tables'] ) {
									$bits[] = sprintf( __( '%1$d tables (%2$d rows)', 'ajforms' ), count( $inv['tables'] ), array_sum( $inv['tables'] ) );
								}
								if ( $inv['options'] ) {
									$bits[] = sprintf( __( 'options %d', 'ajforms' ), $inv['options'] );
								}
								if ( $inv['usermeta'] ) {
									$bits[] = sprintf( __( 'user meta %d', 'ajforms' ), $inv['usermeta'] );
								}
								if ( $inv['postmeta'] ) {
									$bits[] = sprintf( __( 'post meta on other posts %d', 'ajforms' ), $inv['postmeta'] );
								}
								echo $bits ? esc_html( implode( ' · ', $bits ) ) : '<span class="description">' . esc_html__( 'Nothing left', 'ajforms' ) . '</span>';
								?>
								<?php if ( $inv['tables'] ) : ?>
									<details style="margin-top:4px;"><summary class="description"><?php esc_html_e( 'Tables', 'ajforms' ); ?></summary><code style="font-size:11px;"><?php echo esc_html( implode( ', ', array_map( function ( $t, $n ) { return $t . ' (' . $n . ')'; }, array_keys( $inv['tables'] ), $inv['tables'] ) ) ); ?></code></details>
								<?php endif; ?>
							</td>
							<td style="text-align:right;white-space:nowrap;">
								<?php if ( $inv['total'] && ! $inv['installed'] ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm('<?php echo esc_js( sprintf( __( 'Delete all leftover %s data listed here? A JSON backup is saved first. This cannot be undone from this page.', 'ajforms' ), $p['label'] ) ); ?>');">
										<input type="hidden" name="action" value="ajcore_leftovers_clean">
										<input type="hidden" name="profile" value="<?php echo esc_attr( $id ); ?>">
										<?php wp_nonce_field( 'ajcore_leftovers_clean_' . $id ); ?>
										<button type="submit" class="button button-small" style="background:#dc2626;border-color:#b91c1c;color:#fff;"><?php esc_html_e( 'Back Up & Delete', 'ajforms' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $backups ) : ?>
				<details style="margin-top:10px;"><summary class="description"><?php echo esc_html( sprintf( __( 'Backups (%d)', 'ajforms' ), count( $backups ) ) ); ?></summary>
					<ul style="margin:6px 0 0 16px;">
						<?php foreach ( $backups as $path ) : $f = basename( $path ); ?>
							<li><a href="<?php echo esc_url( self::download_url( $f ) ); ?>"><?php echo esc_html( $f ); ?></a> <span class="description"><?php echo esc_html( size_format( filesize( $path ) ) ); ?></span></li>
						<?php endforeach; ?>
					</ul>
				</details>
			<?php endif; ?>
		</div>
		<?php
	}
}
