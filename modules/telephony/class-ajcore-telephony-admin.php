<?php
/**
 * wp-admin → AJ Core → Telephony: the same settings as AJOps Settings → Telephony (one option, ajcore_telephony),
 * plus Connect / Sync now, the capability probe and recent sync runs. Day-to-day work happens in AJOps.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Admin {

	const SLUG   = 'ajcore-telephony';
	const ACTION = 'ajcore_telephony_admin';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 32 );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function menu() {
		add_submenu_page( 'ajforms', __( 'Telephony', 'ajcore' ), __( 'Telephony', 'ajcore' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	private static function notice( $ok, $text ) {
		set_transient( 'ajcore_tel_admin_notice_' . get_current_user_id(), array( 'ok' => (bool) $ok, 'text' => (string) $text ), 60 );
	}

	public static function handle() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ajcore' ) );
		}
		check_admin_referer( self::ACTION );
		AJCore_Telephony_Store::ensure_schema();
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : 'save';
		$acct = AJCore_Telephony_Store::zoom_account();
		$own  = ! $acct || AJCore_Telephony_Store::is_owner( $acct );

		if ( 'sync' !== $do ) {
			$in = array();
			foreach ( array( 'zoom_account_id', 'zoom_client_id', 'zoom_client_secret', 'reminder_days', 'reminder_email', 'portal_url', 'lease_trigger_days' ) as $k ) {
				if ( isset( $_POST[ $k ] ) ) {
					$in[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ) );
				}
			}
			foreach ( array( 'enabled', 'sync_enabled', 'lease_trigger' ) as $k ) {
				$in[ $k ] = ! empty( $_POST[ $k ] );
			}
			if ( ! $own ) {
				unset( $in['zoom_account_id'], $in['zoom_client_id'], $in['zoom_client_secret'] );
			}
			AJCore_Telephony_Store::save_settings( $in );
			AJCore_Telephony_Store::log_change( $acct ? (int) $acct['id'] : 0, 0, 'settings', array_diff_key( $in, array( 'zoom_client_secret' => 1 ) ), null, null, 'ok', array( 'via' => 'wp-admin' ) );
			self::notice( true, $own ? 'Saved.' : 'Saved. Zoom credentials are kept on ' . $acct['owner_site'] . '.' );
		}

		if ( 'connect' === $do ) {
			$a = AJCore_Telephony_Sync::connect();
			if ( is_wp_error( $a ) ) {
				self::notice( false, $a->get_error_message() );
			} else {
				AJCore_Telephony_Store::log_change( (int) $a['id'], 0, 'connect', null, null, null, 'ok', array( 'via' => 'wp-admin' ) );
				$caps = AJCore_Telephony_Store::unjson( $a['capabilities'] );
				$ok   = count( array_filter( $caps, static function ( $c ) {
					return ! empty( $c['ok'] );
				} ) );
				self::notice( $ok > 0, $ok ? 'Connected: ' . $ok . ' of ' . count( $caps ) . ' checks passed.' : 'Zoom accepted the credentials but the app has no usable scopes yet. Add the scopes listed below in Zoom, then Test connection again.' );
			}
		} elseif ( 'sync' === $do ) {
			$acct = AJCore_Telephony_Store::zoom_account();
			$run  = $acct ? AJCore_Telephony_Sync::run( (int) $acct['id'], 'manual' ) : new WP_Error( 'tel_account', 'Connect a Zoom account first.' );
			if ( is_wp_error( $run ) ) {
				self::notice( false, $run->get_error_message() );
			} else {
				$errs = AJCore_Telephony_Store::unjson( $run['errors'] );
				self::notice( 'failed' !== $run['status'], 'Sync ' . $run['status'] . ( $errs ? ': ' . implode( '; ', array_slice( $errs, 0, 3 ) ) : '.' ) );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		AJCore_Telephony_Store::ensure_schema();
		$s      = AJCore_Telephony_Store::public_settings();
		$acct   = AJCore_Telephony_Store::zoom_account();
		$own    = ! $acct || AJCore_Telephony_Store::is_owner( $acct );
		$caps   = $acct ? AJCore_Telephony_Store::unjson( $acct['capabilities'] ) : array();
		$ident  = $acct ? AJCore_Telephony_Store::unjson( $acct['identity'] ) : array();
		$notice = get_transient( 'ajcore_tel_admin_notice_' . get_current_user_id() );
		delete_transient( 'ajcore_tel_admin_notice_' . get_current_user_id() );
		$db     = AJCore_Telephony_Store::db();
		$runs   = $acct ? (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'sync_runs' ) . '` WHERE account_id = %d ORDER BY id DESC LIMIT 5', (int) $acct['id'] ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL
		$dis    = $own ? '' : ' disabled';
		$fmt    = static function ( $d ) {
			return $d ? esc_html( get_date_from_gmt( $d, 'Y-m-d H:i' ) ) : '—';
		};
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Telephony', 'ajcore' ); ?> <span style="font-size:13px;font-weight:400;color:#646970">Zoom Phone · managed in AJOps → Telephony</span></h1>
			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo $notice['ok'] ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html( $notice['text'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $own ) : ?>
				<div class="notice notice-warning"><p><?php echo esc_html( 'Zoom is managed from ' . $acct['owner_site'] . '. Credentials, Test connection and Sync are only available there.' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<div style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;max-width:1200px">
					<div class="card" style="max-width:none;margin:0">
						<h2 class="title" style="margin-top:0">Zoom connection</h2>
						<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?> /> Module on</label>
							&nbsp; <label><input type="checkbox" name="sync_enabled" value="1" <?php checked( $s['sync_enabled'] ); ?> /> Hourly sync</label></p>
						<table class="form-table" role="presentation" style="margin-top:0">
							<tr><th style="padding:6px 0;width:9rem">Account ID</th><td style="padding:6px 0"><input class="regular-text" name="zoom_account_id" value="<?php echo esc_attr( $s['zoom_account_id'] ); ?>"<?php echo $dis; // phpcs:ignore ?> /></td></tr>
							<tr><th style="padding:6px 0">Client ID</th><td style="padding:6px 0"><input class="regular-text" name="zoom_client_id" value="<?php echo esc_attr( $s['zoom_client_id'] ); ?>"<?php echo $dis; // phpcs:ignore ?> /></td></tr>
							<tr><th style="padding:6px 0">Client secret</th><td style="padding:6px 0"><input class="regular-text" type="password" name="zoom_client_secret" value="" autocomplete="new-password" placeholder="<?php echo $s['zoom_secret_set'] ? esc_attr( 'Saved (' . $s['zoom_secret_hint'] . '); leave blank to keep' ) : ''; ?>"<?php echo $dis; // phpcs:ignore ?> /></td></tr>
						</table>
						<p>
							<button class="button button-primary" name="do" value="save">Save</button>
							<button class="button" name="do" value="connect"<?php echo $dis; // phpcs:ignore ?>>Test connection</button>
							<button class="button" name="do" value="sync"<?php echo ( $acct && $own ) ? '' : ' disabled'; ?>>Sync now</button>
						</p>
						<details<?php echo AJCore_Telephony_Zoom::configured() ? '' : ' open'; ?>><summary style="cursor:pointer;font-weight:600">Set up the Zoom app</summary>
							<ol style="margin-top:6px">
								<?php foreach ( AJCore_Telephony_Store::zoom_app_steps() as $step ) : ?>
									<li style="margin-bottom:4px"><?php echo esc_html( $step['text'] ); ?>
										<?php foreach ( $step['links'] as $l ) : ?>
											<br><a href="<?php echo esc_url( $l['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $l['label'] ); ?> ↗</a>
										<?php endforeach; ?>
									</li>
								<?php endforeach; ?>
							</ol>
						</details>
					</div>

					<div class="card" style="max-width:none;margin:0">
						<h2 class="title" style="margin-top:0">Account</h2>
						<?php if ( $acct ) : ?>
							<table class="widefat striped" style="border:0">
								<tr><td style="width:9rem">Identity</td><td><?php echo esc_html( trim( ( $ident['name'] ?? '' ) . ' ' . ( ! empty( $ident['email'] ) ? '(' . $ident['email'] . ')' : '' ) ) ?: '—' ); ?></td></tr>
								<tr><td>Status</td><td><?php echo esc_html( $acct['status'] ); ?></td></tr>
								<tr><td>Owner site</td><td><?php echo esc_html( $acct['owner_site'] ); ?></td></tr>
								<tr><td>Last success</td><td><?php echo $fmt( $acct['last_success_at'] ); // phpcs:ignore ?></td></tr>
								<tr><td>Last sync</td><td><?php echo $fmt( $acct['last_sync_at'] ); // phpcs:ignore ?></td></tr>
								<?php if ( $acct['last_error'] ) : ?><tr><td>Last error</td><td style="color:#b32d2e;white-space:pre-wrap"><?php echo esc_html( $acct['last_error'] ); ?></td></tr><?php endif; ?>
							</table>
						<?php else : ?>
							<p style="color:#646970">Not connected.</p>
						<?php endif; ?>
					</div>
				</div>

				<?php $missing = AJCore_Telephony_Zoom::missing_scopes( $caps ); ?>
				<?php if ( $missing ) : ?>
					<div class="card" style="max-width:1200px;border-left:4px solid #dba617">
						<h2 class="title" style="margin-top:0">Missing scopes (<?php echo count( $missing ); ?>)</h2>
						<p style="margin-top:0"><a href="https://marketplace.zoom.us/user/build" target="_blank" rel="noopener noreferrer">Zoom Developers ↗</a> → your app → Scopes → Add Scopes. Paste each name into the search box, tick it, then Test connection here. These are read scopes only; keep the Phone write scopes for managing numbers, routing and offboarding.</p>
						<table class="widefat striped" style="border:0">
							<?php foreach ( $missing as $row ) : ?>
								<tr>
									<td style="width:1%;white-space:nowrap"><code class="ajtel-scope"><?php echo esc_html( $row['scope'] ); ?></code></td>
									<td style="width:1%"><button type="button" class="button button-small ajtel-copy" data-scope="<?php echo esc_attr( $row['scope'] ); ?>">Copy</button></td>
									<td style="color:#646970"><?php echo esc_html( implode( ', ', $row['for'] ) ); ?><?php echo $row['either'] ? ' · <em>either this or ' . esc_html( implode( ' / ', $row['either'] ) ) . '</em>' : ''; // phpcs:ignore ?></td>
								</tr>
							<?php endforeach; ?>
						</table>
					</div>
					<script>
					document.querySelectorAll('.ajtel-copy').forEach(function (b) {
						b.addEventListener('click', function () {
							navigator.clipboard.writeText(b.dataset.scope).then(function () { var t = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = t; }, 1200); });
						});
					});
					</script>
				<?php endif; ?>
				<?php $granted = AJCore_Telephony_Zoom::granted_scopes(); ?>
				<?php if ( $acct && $granted ) : ?>
					<details class="card" style="max-width:1200px"><summary style="cursor:pointer;font-weight:600">Scopes the app has now (<?php echo count( $granted ); ?>)</summary>
						<p><?php echo implode( ' ', array_map( static function ( $g ) { return '<code>' . esc_html( $g ) . '</code>'; }, $granted ) ); // phpcs:ignore ?></p>
					</details>
				<?php endif; ?>
				<?php if ( $caps ) : ?>
					<div class="card" style="max-width:1200px">
						<h2 class="title" style="margin-top:0">Capabilities <span style="font-weight:400;color:#646970;font-size:12px">probed <?php echo $fmt( $acct['probed_at'] ); // phpcs:ignore ?></span></h2>
						<div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:2px 16px">
							<?php foreach ( $caps as $c ) : ?>
								<span title="<?php echo esc_attr( $c['error'] ? $c['error'] : 'HTTP ' . $c['status'] ); ?>" style="<?php echo $c['ok'] ? '' : 'color:#a7aaad'; ?>"><?php echo $c['ok'] ? '✓' : '✕'; ?> <?php echo esc_html( $c['label'] ); ?></span>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>

				<div class="card" style="max-width:1200px">
					<h2 class="title" style="margin-top:0">Offboarding</h2>
					<p><label><input type="checkbox" name="lease_trigger" value="1" <?php checked( $s['lease_trigger'] ); ?> /> Draft a case when a lease ends (always waits for approval)</label></p>
					<p style="display:flex;gap:12px;flex-wrap:wrap">
						<label>Days after lease end <input type="number" min="0" class="small-text" name="lease_trigger_days" value="<?php echo esc_attr( (string) $s['lease_trigger_days'] ); ?>" /></label>
						<label>Reminder days <input class="small-text" style="width:7rem" name="reminder_days" value="<?php echo esc_attr( $s['reminder_days'] ); ?>" /></label>
						<label>Reminder email <input class="regular-text" name="reminder_email" value="<?php echo esc_attr( $s['reminder_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" /></label>
					</p>
					<p><label>Zoom admin portal link <input class="large-text" name="portal_url" value="<?php echo esc_attr( $s['portal_url'] ); ?>" /></label></p>
					<p><button class="button button-primary" name="do" value="save">Save</button></p>
				</div>
			</form>

			<?php if ( $runs ) : ?>
				<h2>Sync runs</h2>
				<table class="widefat striped" style="max-width:1200px">
					<thead><tr><th>Started</th><th>Trigger</th><th>Status</th><th>Changes</th><th>Errors</th></tr></thead>
					<tbody>
					<?php
					foreach ( $runs as $r ) :
						$counts = AJCore_Telephony_Store::unjson( $r['counts'] );
						$parts  = array();
						foreach ( $counts as $k => $v ) {
							if ( is_array( $v ) ) {
								$v = array_diff_key( $v, array( 'same' => 1 ) );
								$parts[] = $k . ': ' . ( $v ? implode( ', ', array_map( static function ( $n, $l ) {
									return $n . ' ' . $l;
								}, $v, array_keys( $v ) ) ) : 'no change' );
							}
						}
						?>
						<tr>
							<td><?php echo $fmt( $r['started_at'] ); // phpcs:ignore ?></td>
							<td><?php echo esc_html( $r['trigger_type'] ); ?></td>
							<td><?php echo esc_html( $r['status'] ); ?></td>
							<td><?php echo esc_html( implode( ' · ', $parts ) ); ?></td>
							<td style="color:#b32d2e"><?php echo esc_html( implode( '; ', AJCore_Telephony_Store::unjson( $r['errors'] ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
