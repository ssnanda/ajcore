<?php
/**
 * Telephony Management: storage, settings and shared helpers.
 *
 * Tables live in the shared portal DB (ajcore_get_portal_db(), local $wpdb when sharing is off), so every site on the
 * same DB sees one inventory. Zoom credentials are encrypted with this site's own key, so only the site that saved them
 * (the account's owner_site) can sync or write to Zoom; other sites read the same rows.
 *
 * Plan and decisions: docs/architecture/telephony-m001-plan.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Store {

	const OPTION        = 'ajcore_telephony';
	const SCHEMA_OPTION = 'ajcore_telephony_schema';
	const SCHEMA        = 3;

	/** Resource kinds that can carry a tenant / internal / shared designation. */
	const ASSIGNABLE = array( 'user', 'number', 'device', 'common_area', 'call_queue', 'auto_receptionist', 'shared_line_group' );

	public static function db() {
		if ( function_exists( 'ajcore_get_portal_db' ) ) {
			return ajcore_get_portal_db();
		}
		global $wpdb;
		return $wpdb;
	}

	public static function t( $name ) {
		return self::db()->prefix . 'aj_tel_' . $name;
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function today() {
		return wp_date( 'Y-m-d' );
	}

	public static function site() {
		return untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) );
	}

	// ── settings (site-local option) ─────────────────────────────────────────────

	public static function defaults() {
		return array(
			'enabled'            => false,
			'zoom_account_id'    => '',
			'zoom_client_id'     => '',
			'zoom_client_secret' => '',
			'sync_enabled'       => true,
			'lease_trigger'      => false, // creates a draft case that needs approval; never runs unattended
			'lease_trigger_days' => 0,     // days after lease end the case is scheduled for
			'reminder_days'      => '60,30,7',
			'reminder_email'     => '',
			'portal_url'         => 'https://zoom.us/pbx/page/telephone/user#/users',
		);
	}

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		if ( '' !== $s['zoom_client_secret'] && function_exists( 'ajcore_decrypt_setting_value' ) ) {
			$s['zoom_client_secret'] = ajcore_decrypt_setting_value( $s['zoom_client_secret'] );
		}
		return $s;
	}

	/** Settings for the API: never the secret. */
	public static function public_settings() {
		$s                     = self::settings();
		$s['zoom_secret_set']  = '' !== $s['zoom_client_secret'];
		unset( $s['zoom_client_secret'] );
		return $s;
	}

	public static function save_settings( array $in ) {
		$cur = get_option( self::OPTION, array() );
		$cur = wp_parse_args( is_array( $cur ) ? $cur : array(), self::defaults() );
		foreach ( array( 'zoom_account_id', 'zoom_client_id', 'reminder_days', 'reminder_email', 'portal_url' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = sanitize_text_field( (string) $in[ $k ] );
			}
		}
		foreach ( array( 'enabled', 'sync_enabled', 'lease_trigger' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = ! empty( $in[ $k ] ) && 'false' !== $in[ $k ];
			}
		}
		if ( array_key_exists( 'lease_trigger_days', $in ) ) {
			$cur['lease_trigger_days'] = max( 0, min( 365, (int) $in['lease_trigger_days'] ) );
		}
		if ( isset( $in['zoom_client_secret'] ) && '' !== (string) $in['zoom_client_secret'] ) {
			$secret                    = trim( (string) $in['zoom_client_secret'] );
			$cur['zoom_client_secret'] = function_exists( 'ajcore_encrypt_setting_value' ) ? ajcore_encrypt_setting_value( $secret ) : $secret;
		}
		update_option( self::OPTION, $cur, false );
		delete_transient( 'ajcore_tel_zoom_token' );
		return self::public_settings();
	}

	public static function enabled() {
		return ! empty( self::settings()['enabled'] );
	}

	public static function reminder_days() {
		$days = array_filter( array_map( 'intval', explode( ',', (string) self::settings()['reminder_days'] ) ), static function ( $d ) {
			return $d > 0;
		} );
		rsort( $days );
		return array_values( array_unique( $days ) );
	}

	/**
	 * Steps for creating the Zoom app, shown in AJOps and wp-admin. Created Apps (marketplace.zoom.us/user/build) is the one direct
	 * Marketplace link; Zoom publishes no URL for creating an S2S app or for an app's tabs, so the text says where to click. Each step: text, links[] (label, url).
	 */
	public static function zoom_app_steps() {
		$name = class_exists( 'AJCore_Extensions' ) && method_exists( 'AJCore_Extensions', 'site_client_name' ) ? AJCore_Extensions::site_client_name() . 'Telephony' : 'AJCoreTelephony';
		return array(
			array( 'text' => 'Open Created Apps in the Zoom App Marketplace, signed in as the account owner or a super admin. If the link lands on the Marketplace home instead, click Developers (lower left), then Created Apps.', 'links' => array( array( 'label' => 'Created Apps', 'url' => 'https://marketplace.zoom.us/user/build' ), array( 'label' => 'Marketplace home', 'url' => 'https://marketplace.zoom.us/' ) ) ),
			array( 'text' => 'Click + (Build an app), choose "Server-to-Server OAuth app", click Create, and name it ' . $name . '.', 'links' => array( array( 'label' => 'Zoom guide: create a Server-to-Server OAuth app', 'url' => 'https://developers.zoom.us/docs/internal-apps/create/' ) ) ),
			array( 'text' => 'App Credentials tab: copy Account ID, Client ID and Client Secret into the fields on this page.', 'links' => array() ),
			array( 'text' => 'Information tab: fill in company name, developer name and email (Zoom requires them before activation).', 'links' => array() ),
			array( 'text' => 'Scopes tab → Add Scopes. Phone: tick every admin read and write scope. User: tick "View users" (read, admin). Optional, for plans and invoices: Account and Billing read (admin).', 'links' => array( array( 'label' => 'Zoom scopes reference', 'url' => 'https://developers.zoom.us/docs/internal-apps/oauth-scopes-overview/' ) ) ),
			array( 'text' => 'Activation tab → Activate your app.', 'links' => array() ),
			array( 'text' => 'Back here: click Save + connect. Any ✕ in Capabilities means a scope is missing: reopen the app from Created Apps, add the scope, then Save + connect again.', 'links' => array( array( 'label' => 'Created Apps', 'url' => 'https://marketplace.zoom.us/user/build' ) ) ),
		);
	}

	// ── schema ───────────────────────────────────────────────────────────────────

	public static function ensure_schema() {
		static $done = false;
		if ( $done ) {
			return true;
		}
		$db = self::db();
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA && $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', self::t( 'offboard_actions' ) ) ) ) {
			return $done = true;
		}
		$c   = $db->get_charset_collate();
		$sql = array(
			'accounts'         => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				provider VARCHAR(32) NOT NULL DEFAULT 'zoom',
				label VARCHAR(191) NOT NULL DEFAULT '',
				external_id VARCHAR(191) NOT NULL DEFAULT '',
				owner_site VARCHAR(191) NOT NULL DEFAULT '',
				status VARCHAR(32) NOT NULL DEFAULT 'new',
				identity LONGTEXT NULL,
				capabilities LONGTEXT NULL,
				probed_at DATETIME NULL,
				last_sync_at DATETIME NULL,
				last_success_at DATETIME NULL,
				last_error TEXT NULL,
				lock_until DATETIME NULL,
				lock_owner VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY provider_ext (provider, external_id)",
			'resources'        => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL,
				kind VARCHAR(32) NOT NULL,
				external_id VARCHAR(191) NOT NULL,
				name VARCHAR(191) NOT NULL DEFAULT '',
				number VARCHAR(64) NOT NULL DEFAULT '',
				extension VARCHAR(32) NOT NULL DEFAULT '',
				email VARCHAR(191) NOT NULL DEFAULT '',
				status VARCHAR(64) NOT NULL DEFAULT '',
				site_name VARCHAR(191) NOT NULL DEFAULT '',
				parent_ref VARCHAR(191) NOT NULL DEFAULT '',
				data LONGTEXT NULL,
				hash CHAR(40) NOT NULL DEFAULT '',
				hold VARCHAR(32) NOT NULL DEFAULT '',
				hold_note VARCHAR(255) NOT NULL DEFAULT '',
				first_seen DATETIME NOT NULL,
				last_seen DATETIME NOT NULL,
				changed_at DATETIME NULL,
				removed_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY acct_kind_ext (account_id, kind, external_id),
				KEY kind (kind),
				KEY number (number),
				KEY extension (extension)",
			'sync_runs'        => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL,
				site VARCHAR(191) NOT NULL DEFAULT '',
				trigger_type VARCHAR(16) NOT NULL DEFAULT 'cron',
				started_at DATETIME NOT NULL,
				finished_at DATETIME NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'running',
				counts LONGTEXT NULL,
				errors LONGTEXT NULL,
				PRIMARY KEY (id),
				KEY account_started (account_id, started_at)",
			'changes'          => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				resource_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				user_login VARCHAR(191) NOT NULL DEFAULT '',
				action VARCHAR(64) NOT NULL,
				request LONGTEXT NULL,
				before_data LONGTEXT NULL,
				after_data LONGTEXT NULL,
				result VARCHAR(16) NOT NULL DEFAULT '',
				response LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY resource (resource_id),
				KEY created (created_at)",
			'subscriptions'    => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL,
				category VARCHAR(32) NOT NULL DEFAULT 'zoom_phone',
				product VARCHAR(191) NOT NULL DEFAULT '',
				plan_key VARCHAR(64) NOT NULL DEFAULT '',
				qty_purchased INT NULL,
				unit_price DECIMAL(12,4) NULL,
				billing_interval VARCHAR(16) NOT NULL DEFAULT 'month',
				renewal_date DATE NULL,
				commitment_end DATE NULL,
				status VARCHAR(32) NOT NULL DEFAULT 'active',
				source VARCHAR(16) NOT NULL DEFAULT 'manual',
				note VARCHAR(255) NOT NULL DEFAULT '',
				as_of DATE NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY account_plan (account_id, plan_key)",
			'subscription_log' => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				subscription_id BIGINT UNSIGNED NOT NULL,
				field VARCHAR(32) NOT NULL,
				old_value VARCHAR(64) NOT NULL DEFAULT '',
				new_value VARCHAR(64) NOT NULL DEFAULT '',
				source VARCHAR(16) NOT NULL DEFAULT '',
				changed_on DATE NOT NULL,
				PRIMARY KEY (id),
				KEY sub (subscription_id)",
			'billing_docs'     => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL,
				source VARCHAR(16) NOT NULL DEFAULT 'manual',
				invoice_no VARCHAR(64) NOT NULL DEFAULT '',
				invoice_date DATE NULL,
				period_start DATE NULL,
				period_end DATE NULL,
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				subtotal DECIMAL(12,2) NULL,
				tax DECIMAL(12,2) NULL,
				total DECIMAL(12,2) NULL,
				paid_status VARCHAR(16) NOT NULL DEFAULT 'unknown',
				file_name VARCHAR(191) NOT NULL DEFAULT '',
				file_path VARCHAR(255) NOT NULL DEFAULT '',
				file_site VARCHAR(191) NOT NULL DEFAULT '',
				content_hash CHAR(64) NOT NULL DEFAULT '',
				note VARCHAR(255) NOT NULL DEFAULT '',
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY account_invoice (account_id, invoice_no),
				KEY content_hash (content_hash)",
			'billing_lines'    => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				doc_id BIGINT UNSIGNED NOT NULL,
				category VARCHAR(32) NOT NULL DEFAULT 'other',
				line_type VARCHAR(32) NOT NULL DEFAULT 'other',
				description VARCHAR(255) NOT NULL DEFAULT '',
				qty DECIMAL(12,2) NULL,
				unit_price DECIMAL(12,4) NULL,
				amount DECIMAL(12,2) NOT NULL DEFAULT 0,
				period_start DATE NULL,
				period_end DATE NULL,
				resource_id BIGINT UNSIGNED NULL,
				PRIMARY KEY (id),
				KEY doc (doc_id)",
			'assignments'      => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				resource_id BIGINT UNSIGNED NOT NULL,
				assignee_type VARCHAR(16) NOT NULL DEFAULT 'customer',
				customer_id VARCHAR(64) NOT NULL DEFAULT '',
				customer_name VARCHAR(191) NOT NULL DEFAULT '',
				scope LONGTEXT NULL,
				scope_label VARCHAR(191) NOT NULL DEFAULT '',
				start_date DATE NOT NULL,
				end_date DATE NULL,
				note VARCHAR(255) NOT NULL DEFAULT '',
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY resource (resource_id),
				KEY customer (customer_id)",
			'offboard_cases'   => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				customer_id VARCHAR(64) NOT NULL DEFAULT '',
				customer_name VARCHAR(191) NOT NULL DEFAULT '',
				scope LONGTEXT NULL,
				scope_label VARCHAR(191) NOT NULL DEFAULT '',
				trigger_type VARCHAR(16) NOT NULL DEFAULT 'manual',
				status VARCHAR(16) NOT NULL DEFAULT 'draft',
				scheduled_for DATE NULL,
				approved_by VARCHAR(191) NOT NULL DEFAULT '',
				approved_at DATETIME NULL,
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				last_message TEXT NULL,
				PRIMARY KEY (id),
				KEY customer (customer_id),
				KEY status (status)",
			'offboard_actions' => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				case_id BIGINT UNSIGNED NOT NULL,
				resource_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				assignment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				action VARCHAR(48) NOT NULL,
				label VARCHAR(255) NOT NULL DEFAULT '',
				params LONGTEXT NULL,
				mode VARCHAR(16) NOT NULL DEFAULT 'api',
				reversible TINYINT(1) NOT NULL DEFAULT 1,
				stops_service TINYINT(1) NOT NULL DEFAULT 0,
				frees_entitlement TINYINT(1) NOT NULL DEFAULT 0,
				reduces_bill TINYINT(1) NOT NULL DEFAULT 0,
				enabled TINYINT(1) NOT NULL DEFAULT 1,
				status VARCHAR(16) NOT NULL DEFAULT 'pending',
				result_message TEXT NULL,
				done_by VARCHAR(191) NOT NULL DEFAULT '',
				done_at DATETIME NULL,
				billing_effective_date DATE NULL,
				monthly_amount DECIMAL(12,2) NULL,
				verified_doc_id BIGINT UNSIGNED NULL,
				sort INT NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY case_id (case_id)",
			'notices'          => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				notice_key VARCHAR(191) NOT NULL,
				sent_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY notice_key (notice_key)",
		);
		foreach ( $sql as $name => $cols ) {
			$db->query( 'CREATE TABLE IF NOT EXISTS `' . self::t( $name ) . "` ( {$cols} ) {$c}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		return $done = true;
	}

	// ── small helpers ────────────────────────────────────────────────────────────

	public static function json( $v ) {
		return wp_json_encode( $v );
	}

	public static function unjson( $v ) {
		$d = json_decode( (string) $v, true );
		return is_array( $d ) ? $d : array();
	}

	public static function user_login() {
		$u = wp_get_current_user();
		return $u && $u->exists() ? (string) $u->user_login : 'system';
	}

	/** The single Zoom account row (M001 supports one; schema is multi-account). */
	public static function zoom_account() {
		self::ensure_schema();
		$db = self::db();
		return $db->get_row( 'SELECT * FROM `' . self::t( 'accounts' ) . "` WHERE provider = 'zoom' ORDER BY id ASC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function account( $id ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'accounts' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function is_owner( $account ) {
		return $account && ( '' === (string) $account['owner_site'] || self::site() === (string) $account['owner_site'] );
	}

	public static function resource( $id ) {
		$db = self::db();
		$r  = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'resources' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $r ? self::resource_out( $r ) : null;
	}

	public static function resource_by_ext( $account_id, $kind, $ext ) {
		$db = self::db();
		$r  = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'resources' ) . '` WHERE account_id = %d AND kind = %s AND external_id = %s', $account_id, $kind, $ext ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $r ? self::resource_out( $r ) : null;
	}

	public static function resource_out( array $r ) {
		$r['id']         = (int) $r['id'];
		$r['account_id'] = (int) $r['account_id'];
		$r['data']       = self::unjson( $r['data'] );
		unset( $r['hash'] );
		return $r;
	}

	/** Audit row for every write attempted against the provider or local designation. */
	public static function log_change( $account_id, $resource_id, $action, $request, $before, $after, $result, $response ) {
		self::db()->insert(
			self::t( 'changes' ),
			array(
				'account_id'  => (int) $account_id,
				'resource_id' => (int) $resource_id,
				'user_login'  => self::user_login(),
				'action'      => substr( (string) $action, 0, 64 ),
				'request'     => null === $request ? null : self::json( $request ),
				'before_data' => null === $before ? null : self::json( $before ),
				'after_data'  => null === $after ? null : self::json( $after ),
				'result'      => (string) $result,
				'response'    => null === $response ? null : ( is_string( $response ) ? $response : self::json( $response ) ),
				'created_at'  => self::now(),
			)
		);
	}

	/** Current (open) designation of a resource, or null. */
	public static function current_assignment( $resource_id ) {
		$db = self::db();
		$r  = $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'assignments' ) . '` WHERE resource_id = %d AND start_date <= %s AND ( end_date IS NULL OR end_date >= %s ) ORDER BY start_date DESC, id DESC LIMIT 1', $resource_id, self::today(), self::today() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $r ? self::assignment_out( $r ) : null;
	}

	public static function assignment_out( array $a ) {
		$a['id']          = (int) $a['id'];
		$a['resource_id'] = (int) $a['resource_id'];
		$a['scope']       = self::unjson( $a['scope'] );
		$a['active']      = $a['start_date'] <= self::today() && ( empty( $a['end_date'] ) || $a['end_date'] >= self::today() );
		return $a;
	}
}
