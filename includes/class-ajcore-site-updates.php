<?php
/**
 * "Sites need updates" notice on the Master: shown on the Dashboard, Plugins, Updates and AJ Core screens only while at
 * least one connected site runs an older AJCore or add-on. One click updates them all.
 *
 * The check runs by AJAX after the page has loaded, so it never slows wp-admin down. The updates themselves go through
 * the Connected Sites handlers (ajcore_remote_update_site / ajcore_update_this_site).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Site_Updates {

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		add_action( 'wp_ajax_ajcore_outdated_sites', array( __CLASS__, 'ajax_outdated' ) );
	}

	private static function allowed() {
		return current_user_can( 'manage_options' ) && current_user_can( 'update_plugins' ) && ajcore_is_shared_db_enabled();
	}

	private static function addons_of( $site ) {
		$addons = isset( $site->addon_versions ) ? json_decode( (string) $site->addon_versions, true ) : array();
		return is_array( $addons ) ? $addons : array();
	}

	/**
	 * Newest known version of AJCore and each add-on, from ANY source: the latest release (6h-cached), this site, or a
	 * connected site. A release lookup can lag or be unreachable, and the Master is often updated first.
	 *
	 * @return array<string,string> 'ajcore' or add-on slug => version
	 */
	public static function latest_versions( array $sites ) {
		$admin  = AJForms_Admin::$instance ? AJForms_Admin::$instance : new AJForms_Admin();
		$status = $admin->get_update_status();
		$found  = array( 'ajcore' => array( AJCORE_VERSION ) );
		if ( is_array( $status ) && ! empty( $status['latest_version'] ) ) {
			$found['ajcore'][] = $status['latest_version'];
		}
		$installed = AJCore_Addon_Updates::installed_versions();
		foreach ( array_keys( AJCore_Addon_Updates::ADDONS ) as $slug ) {
			$release        = AJCore_Addon_Updates::latest_release( $slug );
			$found[ $slug ] = is_wp_error( $release ) ? array() : array( $release['version'] );
			if ( isset( $installed[ $slug ] ) ) {
				$found[ $slug ][] = $installed[ $slug ];
			}
		}
		foreach ( $sites as $site ) {
			$found['ajcore'][] = (string) ( $site->ajcore_version ?? '' );
			foreach ( self::addons_of( $site ) as $slug => $version ) {
				if ( isset( $found[ $slug ] ) ) {
					$found[ $slug ][] = (string) $version;
				}
			}
		}
		$latest = array();
		foreach ( $found as $slug => $versions ) {
			foreach ( $versions as $version ) {
				if ( preg_match( '/^\d+\.\d+\.\d+/', $version ) && ( ! isset( $latest[ $slug ] ) || version_compare( $version, $latest[ $slug ], '>' ) ) ) {
					$latest[ $slug ] = $version;
				}
			}
		}
		return $latest;
	}

	/** Plugins behind on one site: add-ons first, AJCore last (its own update ends with a page reload). */
	public static function behind( $site, array $latest ) {
		$out = array();
		foreach ( self::addons_of( $site ) as $slug => $version ) {
			if ( isset( $latest[ $slug ] ) && version_compare( $latest[ $slug ], (string) $version, '>' ) ) {
				$out[] = $slug;
			}
		}
		$version = (string) ( $site->ajcore_version ?? '' );
		if ( '' !== $version && isset( $latest['ajcore'] ) && version_compare( $latest['ajcore'], $version, '>' ) ) {
			$out[] = 'ajcore';
		}
		return $out;
	}

	public static function ajax_outdated() {
		check_ajax_referer( 'ajcore_outdated_sites', 'nonce' );
		$db = self::allowed() && ajcore_is_stripe_sync_owner() ? ajcore_get_shared_db() : null; // Master only
		if ( ! $db ) {
			wp_send_json_success( array( 'sites' => array() ) );
		}
		$sites = (array) $db->get_results( "SELECT * FROM `{$db->prefix}aj_shared_sites`" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$own   = (string) get_option( 'ajcore_site_uuid', '' );
		foreach ( $sites as $site ) {
			if ( (string) $site->site_uuid === $own ) { // the row can lag behind an update made a moment ago
				$site->ajcore_version = AJCORE_VERSION;
				$site->addon_versions = wp_json_encode( AJCore_Addon_Updates::installed_versions() );
			}
		}
		$latest = self::latest_versions( $sites );
		$out    = array();
		foreach ( $sites as $site ) {
			$plugins = self::behind( $site, $latest );
			if ( $plugins ) {
				$out[] = array(
					'uuid'    => (string) $site->site_uuid,
					'name'    => preg_replace( '#^https?://(www\.)?|/$#', '', (string) $site->domain ),
					'self'    => (string) $site->site_uuid === $own,
					'plugins' => $plugins,
				);
			}
		}
		// This site last: its update replaces the code answering these requests.
		usort( $out, static function ( $a, $b ) {
			return (int) $a['self'] <=> (int) $b['self'];
		} );
		wp_send_json_success( array( 'sites' => $out ) );
	}

	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$shown  = ( $screen && in_array( $screen->id, array( 'dashboard', 'plugins', 'update-core' ), true ) ) || 0 === strpos( $page, 'ajforms' ) || 0 === strpos( $page, 'ajcore' );
		if ( ! $shown || ! self::allowed() ) {
			return;
		}
		$config = array(
			'labels' => array_merge( array( 'ajcore' => 'AJCore' ), array_map( static function ( $a ) {
				return $a['label'];
			}, AJCore_Addon_Updates::ADDONS ) ),
			'check'  => wp_create_nonce( 'ajcore_outdated_sites' ),
			'remote' => wp_create_nonce( 'ajcore_remote_update_site' ),
			'self'   => wp_create_nonce( 'ajcore_update_this_site' ),
		);
		?>
		<div class="notice notice-warning" id="ajcore-site-updates" style="display:none">
			<p style="display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center">
				<strong id="ajcore-site-updates-title"></strong>
				<button type="button" class="button button-primary" id="ajcore-site-updates-run"></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ajforms-settings&section=shared-db' ) ); ?>"><?php esc_html_e( 'Details', 'ajforms' ); ?></a>
			</p>
			<ul id="ajcore-site-updates-list" style="margin:0 0 10px;columns:260px"></ul>
		</div>
		<script>
		(function () {
			var cfg = <?php echo wp_json_encode( $config ); ?>, sites = [], busy = false;
			var ajax = <?php echo wp_json_encode( admin_url( 'admin-ajax.php', 'relative' ) ); ?>;
			var $ = function (id) { return document.getElementById('ajcore-site-updates' + id); };
			function post(action, nonce, extra) {
				var d = new FormData();
				d.append('action', action); d.append('nonce', nonce);
				Object.keys(extra || {}).forEach(function (k) { d.append(k, extra[k]); });
				return fetch(ajax, { method: 'POST', body: d, credentials: 'same-origin' }).then(function (r) { return r.json(); });
			}
			function label(p) { return cfg.labels[p] || p; }
			function title(n) { return n + (n === 1 ? ' site needs an update' : ' sites need updates'); }
			function line(i, text, color) {
				var li = $('-list').children[i];
				li.lastChild.textContent = ' ' + text;
				li.lastChild.style.color = color || '#646970';
			}
			function show(list) {
				sites = list;
				$('').style.display = list.length ? '' : 'none';
				$('-title').textContent = title(list.length);
				$('-run').textContent = list.length === 1 ? 'Update now' : 'Update all ' + list.length;
				$('-list').textContent = '';
				list.forEach(function (s, i) {
					var li = document.createElement('li');
					li.appendChild(document.createTextNode(s.name));
					li.appendChild(document.createElement('span'));
					$('-list').appendChild(li);
					line(i, s.plugins.map(label).join(', '));
				});
			}
			function check() {
				return post('ajcore_outdated_sites', cfg.check).then(function (r) { return r.success ? r.data.sites : []; });
			}
			// One site at a time (each can take over a minute), one plugin at a time.
			function run() {
				var failed = 0, changedSelf = false, chain = Promise.resolve();
				busy = true;
				$('-run').disabled = true;
				sites.forEach(function (s, i) {
					var notes = [], bad = false;
					s.plugins.forEach(function (p) {
						chain = chain.then(function () {
							$('-run').textContent = 'Updating ' + (i + 1) + ' of ' + sites.length + '…';
							line(i, notes.concat(label(p) + ' updating…').join(' · '));
							return (s.self ? post('ajcore_update_this_site', cfg.self, { plugin: p }) : post('ajcore_remote_update_site', cfg.remote, { site_uuid: s.uuid, plugin: p }))
								.catch(function () { return { success: false, data: 'no answer' }; })
								.then(function (r) {
									if (r.success) { changedSelf = changedSelf || s.self; notes.push('✓ ' + ((r.data && r.data.message) || label(p))); }
									else { bad = true; notes.push('✗ ' + label(p) + ': ' + (typeof r.data === 'string' ? r.data : 'failed')); }
									line(i, notes.join(' · '), bad ? '#b32d2e' : '#166534');
								});
						});
					});
					chain = chain.then(function () { if (bad) { failed++; } });
				});
				chain.then(function () {
					busy = false;
					$('').className = 'notice ' + (failed ? 'notice-error' : 'notice-success');
					$('-title').textContent = failed ? failed + ' of ' + sites.length + ' failed' : (sites.length === 1 ? 'Site updated' : 'All ' + sites.length + ' sites updated');
					$('-run').style.display = failed ? '' : 'none';
					$('-run').disabled = false;
					$('-run').textContent = 'Try again';
					$('-run').onclick = function () { location.reload(); };
					if (changedSelf && !failed) { setTimeout(function () { location.reload(); }, 2500); }
				});
			}
			$('-run').onclick = run;
			window.addEventListener('beforeunload', function (e) { if (busy) { e.preventDefault(); e.returnValue = ''; } });
			check().then(show).catch(function () {});
		})();
		</script>
		<?php
	}
}
