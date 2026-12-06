<?php
/**
 * Finance: storage, settings and shared helpers.
 *
 * Tables live in the shared portal DB (ajcore_get_portal_db(); local $wpdb when sharing is off), as Telephony does. Plaid
 * credentials and each item's access token are encrypted with this site's key, so only the site that linked an
 * institution (the item's owner_site) can talk to Plaid; other sites only read rows.
 *
 * Our transaction rows never depend on Plaid staying connected: a removed item or a transaction Plaid drops is flagged
 * (removed_at), never deleted. Plan: docs/architecture/finance-f001-plan.md.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Finance_Store {

	const OPTION        = 'ajcore_finance';
	const SCHEMA_OPTION = 'ajcore_finance_schema';
	const SCHEMA        = 6; // 2: accounts.institution (SimpleFIN). 3: our own txn category/memo/kind, accounts.excluded_at. 4: entities + accounts.entity_id. 5: category rules. 6: category list

	/**
	 * Transaction kinds staff can set. Blank = automatic: money out is an expense, money in is income.
	 * Plaid and SimpleFIN are read-only, so these live only here and never go back to the bank.
	 */
	const KINDS = array( 'expense', 'income', 'transfer', 'ignore' );

	/** Seed for the category list the first time it is read (then edited in Settings → Finance → Categories). */
	const DEFAULT_CATEGORIES = array(
		'Advertising', 'Auto & travel', 'Bank fees', 'Cleaning & maintenance', 'Commissions', 'Contractors', 'Insurance',
		'Interest (mortgage / loan)', 'Legal & professional', 'Meals', 'Management fees', 'Office supplies', 'Payroll',
		'Phone & internet', 'Rent paid', 'Repairs', 'Software & subscriptions', 'Supplies', 'Taxes & licenses',
		'Utilities', 'HOA dues', 'Owner draw', 'Personal', 'Rent received', 'Other income', 'Other expense',
	);

	public static function db() {
		if ( function_exists( 'ajcore_get_portal_db' ) ) {
			return ajcore_get_portal_db();
		}
		global $wpdb;
		return $wpdb;
	}

	public static function t( $name ) {
		return self::db()->prefix . 'aj_fin_' . $name;
	}

	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function site() {
		return untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) );
	}

	public static function json( $v ) {
		return wp_json_encode( $v );
	}

	public static function unjson( $v ) {
		$d = json_decode( (string) $v, true );
		return is_array( $d ) ? $d : array();
	}

	public static function encrypt( $v ) {
		return function_exists( 'ajcore_encrypt_setting_value' ) ? ajcore_encrypt_setting_value( (string) $v ) : (string) $v;
	}

	public static function decrypt( $v ) {
		return function_exists( 'ajcore_decrypt_setting_value' ) ? (string) ajcore_decrypt_setting_value( (string) $v ) : (string) $v;
	}

	public static function user_login() {
		$u = wp_get_current_user();
		return $u && $u->exists() ? (string) $u->user_login : 'system';
	}

	// ── settings (site-local option) ─────────────────────────────────────────────

	public static function defaults() {
		return array(
			'enabled'          => false,
			'plaid_env'        => 'sandbox', // sandbox | production
			'plaid_client_id'  => '',
			'plaid_secret'     => '',        // sandbox secret, encrypted (Plaid uses one client ID, one secret per environment)
			'plaid_secret_production' => '', // encrypted
			'redirect_uri'     => '',        // optional; only for OAuth banks that need a full-page redirect (must be listed in the Plaid dashboard)
			'sync_enabled'     => true,
			'days_requested'   => 730,
			'link_name'        => '',        // name Plaid shows in Link ("<name> uses Plaid…"); blank = site name. Production may use the Dashboard app profile name instead.
			'account_types'    => array( 'depository', 'credit' ), // offered in Plaid Link (account_filters); loans/investments off by default
			'webhook_key'      => '',        // random; part of the webhook URL so stray posts are ignored
		);
	}

	public static function settings() {
		$s = get_option( self::OPTION, array() );
		$s = wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
		foreach ( array( 'plaid_secret', 'plaid_secret_production' ) as $k ) {
			if ( '' !== $s[ $k ] ) {
				$s[ $k ] = self::decrypt( $s[ $k ] );
			}
		}
		return $s;
	}

	/** Secret for the selected environment. */
	public static function secret() {
		$s = self::settings();
		return 'production' === $s['plaid_env'] ? $s['plaid_secret_production'] : $s['plaid_secret'];
	}

	/** Settings for the API: never the secret or the webhook key. */
	public static function public_settings() {
		$s                      = self::settings();
		$s['plaid_secret_set']             = '' !== $s['plaid_secret'];
		$s['plaid_secret_hint']            = $s['plaid_secret_set'] ? substr( $s['plaid_secret'], 0, 5 ) . '…' : '';
		$s['plaid_secret_production_set']  = '' !== $s['plaid_secret_production'];
		$s['plaid_secret_production_hint'] = $s['plaid_secret_production_set'] ? substr( $s['plaid_secret_production'], 0, 5 ) . '…' : '';
		unset( $s['plaid_secret'], $s['plaid_secret_production'], $s['webhook_key'] );
		return $s;
	}

	public static function save_settings( array $in ) {
		$cur = get_option( self::OPTION, array() );
		$cur = wp_parse_args( is_array( $cur ) ? $cur : array(), self::defaults() );
		if ( array_key_exists( 'plaid_client_id', $in ) ) {
			$cur['plaid_client_id'] = trim( sanitize_text_field( (string) $in['plaid_client_id'] ) );
		}
		if ( array_key_exists( 'plaid_env', $in ) ) {
			$cur['plaid_env'] = 'production' === $in['plaid_env'] ? 'production' : 'sandbox';
		}
		if ( array_key_exists( 'redirect_uri', $in ) ) {
			$cur['redirect_uri'] = esc_url_raw( trim( (string) $in['redirect_uri'] ) );
		}
		if ( isset( $in['account_types'] ) && is_array( $in['account_types'] ) ) {
			$types                = array_values( array_intersect( array( 'depository', 'credit', 'loan', 'investment' ), array_map( 'strval', $in['account_types'] ) ) );
			$cur['account_types'] = $types ? $types : array( 'depository', 'credit' );
		}
		if ( array_key_exists( 'link_name', $in ) ) {
			$cur['link_name'] = substr( sanitize_text_field( (string) $in['link_name'] ), 0, 30 );
		}
		if ( array_key_exists( 'days_requested', $in ) ) {
			$cur['days_requested'] = max( 1, min( 730, (int) $in['days_requested'] ) );
		}
		foreach ( array( 'enabled', 'sync_enabled' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$cur[ $k ] = ! empty( $in[ $k ] ) && 'false' !== $in[ $k ];
			}
		}
		foreach ( array( 'plaid_secret', 'plaid_secret_production' ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== trim( (string) $in[ $k ] ) ) {
				$cur[ $k ] = self::encrypt( trim( (string) $in[ $k ] ) );
			}
		}
		if ( '' === $cur['webhook_key'] ) {
			$cur['webhook_key'] = wp_generate_password( 32, false, false );
		}
		update_option( self::OPTION, $cur, false );
		return self::public_settings();
	}

	public static function enabled() {
		return ! empty( self::settings()['enabled'] );
	}

	/** Public URL Plaid posts webhooks to (a nudge to sync; see AJCore_Finance_Sync::webhook). Empty until settings are saved once. */
	public static function webhook_url() {
		$key = (string) ( get_option( self::OPTION, array() )['webhook_key'] ?? '' );
		return '' === $key ? '' : add_query_arg( 'k', $key, rest_url( AJCore_Extensions::rest_namespace() . '/finance/plaid-webhook' ) );
	}

	public static function webhook_key() {
		return (string) ( get_option( self::OPTION, array() )['webhook_key'] ?? '' );
	}

	// ── schema ───────────────────────────────────────────────────────────────────

	public static function ensure_schema() {
		static $done = false;
		if ( $done ) {
			return true;
		}
		$db = self::db();
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA && $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', self::t( 'changes' ) ) ) ) {
			return $done = true;
		}
		$c   = $db->get_charset_collate();
		$sql = array(
			// One linked institution login (a Plaid "item").
			'items'        => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				provider VARCHAR(32) NOT NULL DEFAULT 'plaid',
				external_id VARCHAR(191) NOT NULL,
				env VARCHAR(16) NOT NULL DEFAULT '',
				institution_id VARCHAR(64) NOT NULL DEFAULT '',
				institution_name VARCHAR(191) NOT NULL DEFAULT '',
				owner_site VARCHAR(191) NOT NULL DEFAULT '',
				access_token TEXT NULL,
				cursor_value LONGTEXT NULL,
				status VARCHAR(32) NOT NULL DEFAULT 'ok',
				error_code VARCHAR(64) NOT NULL DEFAULT '',
				error_message TEXT NULL,
				consent_expires DATETIME NULL,
				days_requested INT NOT NULL DEFAULT 0,
				history_complete TINYINT(1) NOT NULL DEFAULT 0,
				last_sync_at DATETIME NULL,
				last_success_at DATETIME NULL,
				lock_until DATETIME NULL,
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				removed_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY provider_ext (provider, external_id)",
			'accounts'     => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				provider VARCHAR(32) NOT NULL DEFAULT 'plaid',
				external_id VARCHAR(191) NOT NULL,
				name VARCHAR(191) NOT NULL DEFAULT '',
				institution VARCHAR(191) NOT NULL DEFAULT '',
				official_name VARCHAR(191) NOT NULL DEFAULT '',
				nickname VARCHAR(191) NOT NULL DEFAULT '',
				mask VARCHAR(16) NOT NULL DEFAULT '',
				type VARCHAR(32) NOT NULL DEFAULT '',
				subtype VARCHAR(64) NOT NULL DEFAULT '',
				currency VARCHAR(8) NOT NULL DEFAULT 'USD',
				balance_current DECIMAL(14,2) NULL,
				balance_available DECIMAL(14,2) NULL,
				balance_limit DECIMAL(14,2) NULL,
				balance_at DATETIME NULL,
				hidden TINYINT(1) NOT NULL DEFAULT 0,
				excluded_at DATETIME NULL,
				entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				data LONGTEXT NULL,
				first_seen DATETIME NOT NULL,
				last_seen DATETIME NOT NULL,
				closed_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY provider_ext (provider, external_id),
				KEY item (item_id)",
			// amount: signed, money in positive (Plaid sends money out as positive; provider_amount keeps that as sent).
			'transactions' => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				account_id BIGINT UNSIGNED NOT NULL,
				item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				source VARCHAR(16) NOT NULL DEFAULT 'plaid',
				external_id VARCHAR(191) NOT NULL,
				pending_external_id VARCHAR(191) NOT NULL DEFAULT '',
				posted_date DATE NOT NULL,
				authorized_date DATE NULL,
				amount DECIMAL(14,2) NOT NULL,
				provider_amount DECIMAL(14,2) NULL,
				currency VARCHAR(8) NOT NULL DEFAULT 'USD',
				name VARCHAR(255) NOT NULL DEFAULT '',
				merchant VARCHAR(191) NOT NULL DEFAULT '',
				category_primary VARCHAR(64) NOT NULL DEFAULT '',
				category_detailed VARCHAR(128) NOT NULL DEFAULT '',
				payment_channel VARCHAR(32) NOT NULL DEFAULT '',
				pending TINYINT(1) NOT NULL DEFAULT 0,
				category VARCHAR(128) NOT NULL DEFAULT '',
				memo TEXT NULL,
				kind VARCHAR(16) NOT NULL DEFAULT '',
				edited_at DATETIME NULL,
				edited_by VARCHAR(191) NOT NULL DEFAULT '',
				data LONGTEXT NULL,
				hash CHAR(40) NOT NULL DEFAULT '',
				first_seen DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				removed_at DATETIME NULL,
				removed_reason VARCHAR(32) NOT NULL DEFAULT '',
				PRIMARY KEY (id),
				UNIQUE KEY source_ext (source, external_id),
				KEY account_date (account_id, posted_date),
				KEY posted_date (posted_date),
				KEY merchant (merchant),
				KEY pending_ext (pending_external_id)",
			// Businesses that own accounts (entered in Settings → Finance; names are data, never code).
			'entities'     => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(191) NOT NULL,
				short_name VARCHAR(64) NOT NULL DEFAULT '',
				tax_id_last4 VARCHAR(8) NOT NULL DEFAULT '',
				notes TEXT NULL,
				sort INT NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				archived_at DATETIME NULL,
				PRIMARY KEY (id)",
			// "Description contains X → category Y" (entered in Settings → Finance or from a transaction; data, never code).
			'rules'        => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				match_text VARCHAR(191) NOT NULL,
				category VARCHAR(128) NOT NULL DEFAULT '',
				kind VARCHAR(16) NOT NULL DEFAULT '',
				created_by VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id)",
			// The category list (managed in Settings → Finance; seeded once from DEFAULT_CATEGORIES and categories in use).
			'categories'   => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(128) NOT NULL,
				grp VARCHAR(16) NOT NULL DEFAULT 'expense',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY name (name)",
			'sync_runs'    => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_id BIGINT UNSIGNED NOT NULL,
				site VARCHAR(191) NOT NULL DEFAULT '',
				trigger_type VARCHAR(16) NOT NULL DEFAULT 'cron',
				started_at DATETIME NOT NULL,
				finished_at DATETIME NULL,
				status VARCHAR(16) NOT NULL DEFAULT 'running',
				counts LONGTEXT NULL,
				errors LONGTEXT NULL,
				PRIMARY KEY (id),
				KEY item (item_id)",
			'changes'      => "id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				item_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
				action VARCHAR(64) NOT NULL,
				request LONGTEXT NULL,
				result VARCHAR(16) NOT NULL DEFAULT 'ok',
				response LONGTEXT NULL,
				user_login VARCHAR(191) NOT NULL DEFAULT '',
				site VARCHAR(191) NOT NULL DEFAULT '',
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY item (item_id)",
		);
		foreach ( $sql as $name => $cols ) {
			$db->query( 'CREATE TABLE IF NOT EXISTS `' . self::t( $name ) . "` ( {$cols} ) {$c}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		// Columns added after a table was first created.
		$add = array(
			array( 'accounts', 'institution', "VARCHAR(191) NOT NULL DEFAULT '' AFTER name" ),
			array( 'accounts', 'excluded_at', 'DATETIME NULL AFTER hidden' ),
			array( 'accounts', 'entity_id', 'BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER excluded_at' ),
			array( 'transactions', 'category', "VARCHAR(128) NOT NULL DEFAULT '' AFTER pending" ),
			array( 'transactions', 'memo', 'TEXT NULL AFTER category' ),
			array( 'transactions', 'kind', "VARCHAR(16) NOT NULL DEFAULT '' AFTER memo" ),
			array( 'transactions', 'edited_at', 'DATETIME NULL AFTER kind' ),
			array( 'transactions', 'edited_by', "VARCHAR(191) NOT NULL DEFAULT '' AFTER edited_at" ),
		);
		foreach ( $add as list( $table, $col, $def ) ) {
			$tn = self::t( $table );
			if ( ! $db->get_var( $db->prepare( "SHOW COLUMNS FROM `{$tn}` LIKE %s", $col ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
				$db->query( "ALTER TABLE `{$tn}` ADD COLUMN {$col} {$def}" ); // phpcs:ignore WordPress.DB.PreparedSQL
			}
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		return $done = true;
	}

	// ── rows ─────────────────────────────────────────────────────────────────────

	public static function item( $id ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'items' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function item_by_ext( $provider, $external_id ) {
		$db = self::db();
		return $db->get_row( $db->prepare( 'SELECT * FROM `' . self::t( 'items' ) . '` WHERE provider = %s AND external_id = %s', $provider, $external_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function is_owner( $item ) {
		return $item && ( '' === (string) $item['owner_site'] || self::site() === (string) $item['owner_site'] );
	}

	/** Item for the API: no token or cursor. */
	public static function item_out( $i ) {
		if ( ! $i ) {
			return null;
		}
		$i['id']               = (int) $i['id'];
		$i['history_complete'] = (bool) $i['history_complete'];
		$i['is_owner']         = self::is_owner( $i );
		unset( $i['access_token'], $i['cursor_value'], $i['lock_until'] );
		return $i;
	}

	public static function account_out( $a ) {
		$a['id']      = (int) $a['id'];
		$a['item_id'] = (int) $a['item_id'];
		$a['hidden']  = (bool) $a['hidden'];
		$a['entity_id'] = isset( $a['entity_id'] ) ? (int) $a['entity_id'] : 0;
		foreach ( array( 'balance_current', 'balance_available', 'balance_limit' ) as $k ) {
			$a[ $k ] = null === $a[ $k ] ? null : (float) $a[ $k ];
		}
		unset( $a['data'] );
		return $a;
	}

	public static function entities( $with_archived = false ) {
		$rows = (array) self::db()->get_results( 'SELECT * FROM `' . self::t( 'entities' ) . '`' . ( $with_archived ? '' : ' WHERE archived_at IS NULL' ) . ' ORDER BY sort, name', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( static function ( $e ) {
			$e['id']   = (int) $e['id'];
			$e['sort'] = (int) $e['sort'];
			return $e;
		}, $rows );
	}

	/** The category list with how many transactions / rules use each. Seeds itself the first time. */
	public static function categories() {
		$db = self::db();
		$ct = self::t( 'categories' );
		$tt = self::t( 'transactions' );
		if ( ! (int) $db->get_var( "SELECT COUNT(*) FROM `{$ct}`" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$income = array( 'Rent received', 'Other income' );
			$other  = array( 'Owner draw', 'Personal' );
			foreach ( self::DEFAULT_CATEGORIES as $n ) {
				self::add_category( $n, in_array( $n, $income, true ) ? 'income' : ( in_array( $n, $other, true ) ? 'other' : 'expense' ) );
			}
		}
		// Anything in use but missing from the list (typed on a transaction, or older data) joins it.
		foreach ( (array) $db->get_col( "SELECT DISTINCT t.category FROM `{$tt}` t LEFT JOIN `{$ct}` c ON c.name = t.category WHERE t.category <> '' AND c.id IS NULL" ) as $n ) { // phpcs:ignore WordPress.DB.PreparedSQL
			self::add_category( $n );
		}
		$used  = array();
		foreach ( (array) $db->get_results( "SELECT category, COUNT(*) AS n FROM `{$tt}` WHERE category <> '' AND removed_at IS NULL GROUP BY category", ARRAY_A ) as $u ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$used[ $u['category'] ] = (int) $u['n'];
		}
		$rules = array();
		foreach ( self::rules() as $r ) {
			$rules[ $r['category'] ] = ( $rules[ $r['category'] ] ?? 0 ) + 1;
		}
		return array_map( static function ( $c ) use ( $used, $rules ) {
			return array( 'id' => (int) $c['id'], 'name' => $c['name'], 'group' => $c['grp'], 'transactions' => $used[ $c['name'] ] ?? 0, 'rules' => $rules[ $c['name'] ] ?? 0 );
		}, (array) $db->get_results( "SELECT * FROM `{$ct}` ORDER BY FIELD(grp, 'expense', 'income', 'other'), name", ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function category_names() {
		return wp_list_pluck( self::categories(), 'name' );
	}

	/** Adds a category if it isn't there (case-sensitive name, as stored on transactions). */
	public static function add_category( $name, $group = 'expense' ) {
		$name = substr( trim( sanitize_text_field( (string) $name ) ), 0, 128 );
		if ( '' === $name ) {
			return;
		}
		$db = self::db();
		$db->query( $db->prepare( 'INSERT IGNORE INTO `' . self::t( 'categories' ) . '` (name, grp, created_at) VALUES (%s, %s, %s)', $name, in_array( $group, array( 'expense', 'income', 'other' ), true ) ? $group : 'expense', self::now() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function rules() {
		return array_map( static function ( $r ) {
			$r['id'] = (int) $r['id'];
			return $r;
		}, (array) self::db()->get_results( 'SELECT * FROM `' . self::t( 'rules' ) . '` ORDER BY match_text', ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Apply category rules to uncategorized transactions (never overwrites a category staff set).
	 * $rule_id limits it to one rule. Longer match texts win when several rules match.
	 * Returns the number of transactions categorized.
	 */
	public static function apply_rules( $rule_id = 0 ) {
		$db    = self::db();
		$tt    = self::t( 'transactions' );
		$rules = array_filter( self::rules(), static function ( $r ) use ( $rule_id ) {
			return ! $rule_id || (int) $r['id'] === (int) $rule_id;
		} );
		usort( $rules, static function ( $a, $b ) {
			return strlen( $b['match_text'] ) - strlen( $a['match_text'] );
		} );
		$n = 0;
		foreach ( $rules as $r ) {
			if ( '' === trim( $r['match_text'] ) || ( '' === $r['category'] && '' === $r['kind'] ) ) {
				continue;
			}
			$like = '%' . $db->esc_like( trim( $r['match_text'] ) ) . '%';
			$set  = array( "edited_at = COALESCE(edited_at, '" . esc_sql( self::now() ) . "')", "edited_by = IF(edited_by = '', 'rule', edited_by)" );
			if ( '' !== $r['category'] ) {
				$set[] = $db->prepare( 'category = %s', $r['category'] );
			}
			if ( '' !== $r['kind'] ) {
				$set[] = $db->prepare( "kind = IF(kind = '', %s, kind)", $r['kind'] );
			}
			$n += (int) $db->query( "UPDATE `{$tt}` SET " . implode( ', ', $set ) . $db->prepare( " WHERE category = '' AND removed_at IS NULL AND ( name LIKE %s OR merchant LIKE %s )", $like, $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		return $n;
	}

	/** Accounts removed by staff (Remove & purge): their transactions are not imported again. */
	public static function excluded_accounts() {
		$db = self::db();
		return array_map( 'intval', (array) $db->get_col( 'SELECT id FROM `' . self::t( 'accounts' ) . '` WHERE excluded_at IS NOT NULL' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** A replacing row (posted for pending) inherits what staff set on the row it replaces, unless it has its own. */
	public static function carry_edits( $source, $from_ext, $to_ext ) {
		$db  = self::db();
		$tbl = self::t( 'transactions' );
		$old = $db->get_row( $db->prepare( "SELECT category, memo, kind, edited_at, edited_by FROM `{$tbl}` WHERE source = %s AND external_id = %s", $source, $from_ext ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $old || ( '' === $old['category'] && '' === (string) $old['memo'] && '' === $old['kind'] ) ) {
			return;
		}
		$db->query( $db->prepare( "UPDATE `{$tbl}` SET category = IF(category = '', %s, category), memo = IF(memo IS NULL OR memo = '', %s, memo), kind = IF(kind = '', %s, kind), edited_at = COALESCE(edited_at, %s), edited_by = IF(edited_by = '', %s, edited_by) WHERE source = %s AND external_id = %s", $old['category'], (string) $old['memo'], $old['kind'], $old['edited_at'] ? $old['edited_at'] : self::now(), $old['edited_by'], $source, $to_ext ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function log_change( $item_id, $action, $request, $result, $response ) {
		self::db()->insert(
			self::t( 'changes' ),
			array(
				'item_id'    => (int) $item_id,
				'action'     => substr( (string) $action, 0, 64 ),
				'request'    => null === $request ? null : self::json( $request ),
				'result'     => $result,
				'response'   => null === $response ? null : self::json( $response ),
				'user_login' => self::user_login(),
				'site'       => self::site(),
				'created_at' => self::now(),
			)
		);
	}
}
