<?php
/**
 * Finance sync: link / exchange, accounts and balances, transactions (Plaid /transactions/sync), hourly job, webhook nudge.
 *
 * Transactions:
 * - Unique on (source, external_id), so re-reading a page never duplicates a row.
 * - Plaid sends a posted transaction with pending_transaction_id and lists the pending one under `removed`; that pending
 *   row is flagged removed_reason 'posted' (kept, hidden from lists by default).
 * - Anything else Plaid removes is flagged 'provider_removed'. Rows are never deleted.
 * - The cursor is saved after every page, so a run cut short (time limit) resumes where it stopped. Upserts are idempotent,
 *   so restarting from an older cursor after TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION is safe.
 *
 * Only the owner site (the one holding the item's access token) syncs it. A lock on the item stops two runs at once.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Finance_Sync {

	const CRON      = 'ajcore_finance_sync';
	const SOON      = 'ajcore_finance_sync_soon'; // single event: webhook nudge or a run that hit the time limit
	const MAX_PAGES = 40;                          // 500 rows a page
	const MAX_SECS  = 40;

	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'cron' ) );
		add_action( self::SOON, array( __CLASS__, 'soon' ) );
		add_action( 'init', static function () {
			if ( AJCore_Finance_Store::enabled() && ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_event( time() + 600, 'hourly', self::CRON );
			}
		} );
	}

	public static function cron() {
		$s = AJCore_Finance_Store::settings();
		if ( empty( $s['enabled'] ) || empty( $s['sync_enabled'] ) ) {
			return;
		}
		self::run_all( 'cron' );
	}

	/** item_id 0 = all items of this site. */
	public static function soon( $item_id = 0 ) {
		if ( ! AJCore_Finance_Store::enabled() ) {
			return;
		}
		if ( $item_id ) {
			self::run( (int) $item_id, 'webhook' );
		} else {
			self::run_all( 'webhook' );
		}
	}

	public static function schedule_soon( $item_id, $delay = 30 ) {
		$args = array( (int) $item_id );
		if ( ! wp_next_scheduled( self::SOON, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::SOON, $args );
		}
	}

	/** Items this site owns and still syncs. */
	public static function own_items() {
		AJCore_Finance_Store::ensure_schema();
		$db = AJCore_Finance_Store::db();
		return (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Finance_Store::t( 'items' ) . "` WHERE removed_at IS NULL AND owner_site = %s ORDER BY id", AJCore_Finance_Store::site() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function run_all( $trigger ) {
		$out = array();
		foreach ( self::own_items() as $i ) {
			if ( 'import' === $i['provider'] ) {
				continue; // statement imports: no bank to call
			}
			// SimpleFIN: about 24 requests a day, so the hourly job only picks it up every 6 hours.
			if ( 'simplefin' === $i['provider'] && 'cron' === $trigger && '' !== AJCore_Finance_SimpleFIN::wait_reason( $i, 'cron' ) ) {
				continue;
			}
			if ( 'plaid' === $i['provider'] && ! AJCore_Finance_Plaid::configured() ) {
				continue; // keys removed or the other environment selected
			}
			$out[] = self::run( (int) $i['id'], $trigger );
		}
		return $out;
	}

	/** Add a SimpleFIN Bridge connection from a Setup Token, then run the first sync. */
	public static function simplefin_claim( $setup_token ) {
		AJCore_Finance_Store::ensure_schema();
		$access = AJCore_Finance_SimpleFIN::claim( $setup_token );
		if ( is_wp_error( $access ) ) {
			AJCore_Finance_Store::log_change( 0, 'simplefin_claim', null, 'failed', array( 'error' => $access->get_error_message() ) );
			return $access;
		}
		$p   = wp_parse_url( $access );
		$ext = 'sfin:' . sha1( (string) ( $p['host'] ?? '' ) . '|' . (string) ( $p['user'] ?? '' ) );
		$db  = AJCore_Finance_Store::db();
		$tbl = AJCore_Finance_Store::t( 'items' );
		$row = array(
			'env'              => 'live',
			'institution_name' => 'SimpleFIN Bridge',
			'owner_site'       => AJCore_Finance_Store::site(),
			'access_token'     => AJCore_Finance_Store::encrypt( $access ),
			'status'           => 'ok',
			'error_code'       => '',
			'error_message'    => null,
			'removed_at'       => null,
		);
		$cur = AJCore_Finance_Store::item_by_ext( 'simplefin', $ext );
		if ( $cur ) {
			$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
			$id = (int) $cur['id'];
		} else {
			$db->insert( $tbl, array_merge( $row, array( 'provider' => 'simplefin', 'external_id' => $ext, 'days_requested' => AJCore_Finance_SimpleFIN::HISTORY_DAYS, 'created_by' => AJCore_Finance_Store::user_login(), 'created_at' => AJCore_Finance_Store::now() ) ) );
			$id = (int) $db->insert_id;
		}
		AJCore_Finance_Store::log_change( $id, 'simplefin_claim', null, 'ok', null );
		self::run( $id, 'link' );
		return AJCore_Finance_Store::item( $id );
	}

	// ── link ────────────────────────────────────────────────────────────────────

	/** Link token for Plaid Link: new link, or update mode for an item that needs login again. */
	public static function link_token( $item_id = 0 ) {
		AJCore_Finance_Store::ensure_schema();
		$token = '';
		if ( $item_id ) {
			$item = AJCore_Finance_Store::item( $item_id );
			if ( ! $item || ! AJCore_Finance_Store::is_owner( $item ) ) {
				return new WP_Error( 'fin_owner', $item ? 'This institution is managed from ' . $item['owner_site'] . '.' : 'Not found.' );
			}
			if ( 'plaid' !== $item['provider'] ) {
				return new WP_Error( 'fin_provider', 'SimpleFIN connections are fixed at SimpleFIN Bridge (' . AJCore_Finance_SimpleFIN::SITE . '); if the token was disabled, add the connection again with a new Setup Token.' );
			}
			$token = AJCore_Finance_Store::decrypt( $item['access_token'] );
		}
		$r = AJCore_Finance_Plaid::link_token( $token );
		if ( '' !== $r['error'] ) {
			return new WP_Error( 'fin_plaid', 'Plaid: ' . $r['error'] );
		}
		return array( 'link_token' => (string) $r['body']['link_token'], 'expiration' => isset( $r['body']['expiration'] ) ? $r['body']['expiration'] : '', 'env' => AJCore_Finance_Store::settings()['plaid_env'] );
	}

	/** Exchange the public token from Plaid Link, store the item and its accounts, start the first sync. */
	public static function exchange( $public_token, array $institution ) {
		AJCore_Finance_Store::ensure_schema();
		$r = AJCore_Finance_Plaid::exchange( $public_token );
		if ( '' !== $r['error'] ) {
			AJCore_Finance_Store::log_change( 0, 'link', array( 'institution' => $institution ), 'failed', array( 'error' => $r['error'] ) );
			return new WP_Error( 'fin_plaid', 'Plaid: ' . $r['error'] );
		}
		$db    = AJCore_Finance_Store::db();
		$tbl   = AJCore_Finance_Store::t( 'items' );
		$ext   = (string) $r['body']['item_id'];
		$s     = AJCore_Finance_Store::settings();
		$row   = array(
			'env'              => $s['plaid_env'],
			'institution_id'   => sanitize_text_field( (string) ( $institution['institution_id'] ?? '' ) ),
			'institution_name' => sanitize_text_field( (string) ( $institution['name'] ?? '' ) ),
			'owner_site'       => AJCore_Finance_Store::site(),
			'access_token'     => AJCore_Finance_Store::encrypt( (string) $r['body']['access_token'] ),
			'status'           => 'ok',
			'error_code'       => '',
			'error_message'    => null,
			'removed_at'       => null,
		);
		$cur = AJCore_Finance_Store::item_by_ext( 'plaid', $ext );
		if ( $cur ) {
			$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
			$id = (int) $cur['id'];
		} else {
			$db->insert( $tbl, array_merge( $row, array( 'provider' => 'plaid', 'external_id' => $ext, 'days_requested' => (int) $s['days_requested'], 'created_by' => AJCore_Finance_Store::user_login(), 'created_at' => AJCore_Finance_Store::now() ) ) );
			$id = (int) $db->insert_id;
		}
		AJCore_Finance_Store::log_change( $id, 'link', array( 'institution' => $row['institution_name'] ), 'ok', null );
		// run() reads accounts first. First history can take Plaid a while; sync now for what is ready and again shortly.
		self::run( $id, 'link' );
		self::schedule_soon( $id, 120 );
		return AJCore_Finance_Store::item( $id );
	}

	/** Remove the item at Plaid and stop syncing. Accounts and transactions stay. */
	public static function remove( $item_id ) {
		$item = AJCore_Finance_Store::item( $item_id );
		if ( ! $item ) {
			return new WP_Error( 'fin_item', 'Not found.' );
		}
		if ( ! AJCore_Finance_Store::is_owner( $item ) ) {
			return new WP_Error( 'fin_owner', 'This institution is managed from ' . $item['owner_site'] . '.' );
		}
		// SimpleFIN has no API to revoke a token: forget it here; the user disables it at SimpleFIN Bridge.
		$r = 'plaid' === $item['provider'] ? AJCore_Finance_Plaid::remove_item( AJCore_Finance_Store::decrypt( $item['access_token'] ) ) : array( 'error' => '', 'error_code' => '' );
		// ITEM_NOT_FOUND means Plaid already forgot it; removing locally is still right.
		if ( '' !== $r['error'] && 'ITEM_NOT_FOUND' !== $r['error_code'] && 'INVALID_ACCESS_TOKEN' !== $r['error_code'] ) {
			AJCore_Finance_Store::log_change( $item_id, 'remove', null, 'failed', array( 'error' => $r['error'] ) );
			return new WP_Error( 'fin_plaid', 'Plaid: ' . $r['error'] );
		}
		AJCore_Finance_Store::db()->update( AJCore_Finance_Store::t( 'items' ), array( 'status' => 'removed', 'access_token' => null, 'removed_at' => AJCore_Finance_Store::now() ), array( 'id' => (int) $item_id ) );
		AJCore_Finance_Store::log_change( $item_id, 'remove', null, 'ok', null );
		return AJCore_Finance_Store::item( $item_id );
	}

	// ── accounts ────────────────────────────────────────────────────────────────

	/** Accounts and balances (and item status) from /accounts/get. Returns error string or ''. */
	public static function refresh_accounts( $item ) {
		$r   = AJCore_Finance_Plaid::accounts( AJCore_Finance_Store::decrypt( $item['access_token'] ) );
		$db  = AJCore_Finance_Store::db();
		$now = AJCore_Finance_Store::now();
		if ( '' !== $r['error'] ) {
			self::set_status( $item, $r['error_code'], $r['error'] );
			return $r['error'];
		}
		$upd = array( 'status' => 'ok', 'error_code' => '', 'error_message' => null );
		if ( ! empty( $r['body']['item']['consent_expiration_time'] ) ) {
			$upd['consent_expires'] = gmdate( 'Y-m-d H:i:s', strtotime( (string) $r['body']['item']['consent_expiration_time'] ) );
		}
		if ( ! empty( $r['body']['item']['error']['error_code'] ) ) {
			$code                 = (string) $r['body']['item']['error']['error_code'];
			$upd['status']        = AJCore_Finance_Plaid::status_for_error( $code );
			$upd['error_code']    = $code;
			$upd['error_message'] = (string) ( $r['body']['item']['error']['error_message'] ?? '' );
		}
		$db->update( AJCore_Finance_Store::t( 'items' ), $upd, array( 'id' => (int) $item['id'] ) );

		$tbl  = AJCore_Finance_Store::t( 'accounts' );
		$seen = array();
		foreach ( (array) ( $r['body']['accounts'] ?? array() ) as $a ) {
			$ext = (string) ( $a['account_id'] ?? '' );
			if ( '' === $ext ) {
				continue;
			}
			$seen[] = $ext;
			$b      = isset( $a['balances'] ) ? (array) $a['balances'] : array();
			$row    = array(
				'item_id'           => (int) $item['id'],
				'name'              => substr( (string) ( $a['name'] ?? '' ), 0, 191 ),
				'official_name'     => substr( (string) ( $a['official_name'] ?? '' ), 0, 191 ),
				'mask'              => substr( (string) ( $a['mask'] ?? '' ), 0, 16 ),
				'type'              => (string) ( $a['type'] ?? '' ),
				'subtype'           => (string) ( $a['subtype'] ?? '' ),
				'currency'          => (string) ( $b['iso_currency_code'] ?? ( $b['unofficial_currency_code'] ?? 'USD' ) ),
				'balance_current'   => isset( $b['current'] ) ? (float) $b['current'] : null,
				'balance_available' => isset( $b['available'] ) ? (float) $b['available'] : null,
				'balance_limit'     => isset( $b['limit'] ) ? (float) $b['limit'] : null,
				'balance_at'        => $now,
				'data'              => wp_json_encode( $a ),
				'last_seen'         => $now,
				'closed_at'         => null,
			);
			$cur = $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE provider = 'plaid' AND external_id = %s", $ext ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $cur ) {
				$db->update( $tbl, $row, array( 'id' => (int) $cur ) );
			} else {
				$db->insert( $tbl, array_merge( $row, array( 'provider' => 'plaid', 'external_id' => $ext, 'first_seen' => $now ) ) );
			}
		}
		// An account Plaid stops returning is marked closed, never deleted.
		foreach ( (array) $db->get_results( $db->prepare( "SELECT id, external_id FROM `{$tbl}` WHERE item_id = %d AND closed_at IS NULL", (int) $item['id'] ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! in_array( $row['external_id'], $seen, true ) ) {
				$db->update( $tbl, array( 'closed_at' => $now ), array( 'id' => (int) $row['id'] ) );
			}
		}
		return '';
	}

	private static function set_status( $item, $code, $message ) {
		AJCore_Finance_Store::db()->update(
			AJCore_Finance_Store::t( 'items' ),
			array( 'status' => AJCore_Finance_Plaid::status_for_error( $code ), 'error_code' => substr( (string) $code, 0, 64 ), 'error_message' => $message ),
			array( 'id' => (int) $item['id'] )
		);
	}

	// ── transactions ────────────────────────────────────────────────────────────

	/** Sync one item. Returns the sync_runs row, or WP_Error when it cannot start. */
	public static function run( $item_id, $trigger = 'manual' ) {
		AJCore_Finance_Store::ensure_schema();
		$item = AJCore_Finance_Store::item( $item_id );
		if ( ! $item || $item['removed_at'] ) {
			return new WP_Error( 'fin_item', 'Not found or removed.' );
		}
		if ( ! AJCore_Finance_Store::is_owner( $item ) ) {
			return new WP_Error( 'fin_owner', 'This institution syncs on ' . $item['owner_site'] . '.' );
		}
		if ( 'import' === $item['provider'] ) {
			return new WP_Error( 'fin_import', 'This account is filled from statement imports (Finance → Import statement), not synced.' );
		}
		if ( 'simplefin' === $item['provider'] ) {
			$wait = AJCore_Finance_SimpleFIN::wait_reason( $item, $trigger );
			if ( '' !== $wait ) {
				return new WP_Error( 'fin_wait', $wait );
			}
		}
		if ( ! self::lock( $item ) ) {
			return new WP_Error( 'fin_locked', 'A sync for this institution is already running.' );
		}
		$db     = AJCore_Finance_Store::db();
		$runs   = AJCore_Finance_Store::t( 'sync_runs' );
		$now    = AJCore_Finance_Store::now();
		$db->insert( $runs, array( 'item_id' => (int) $item['id'], 'site' => AJCore_Finance_Store::site(), 'trigger_type' => $trigger, 'started_at' => $now, 'status' => 'running' ) );
		$run_id = (int) $db->insert_id;
		$counts = array( 'added' => 0, 'modified' => 0, 'removed' => 0, 'pages' => 0 );
		$errors = array();
		$more   = false;
		try {
			if ( 'simplefin' === $item['provider'] ) {
				AJCore_Finance_SimpleFIN::sync( $item, $counts, $errors ); // backfill continues on the next 6-hourly run
			} else {
				$acct_err = self::refresh_accounts( $item );
				if ( '' !== $acct_err ) {
					$errors[] = 'accounts: ' . $acct_err;
				}
				$item = AJCore_Finance_Store::item( $item_id );
				if ( in_array( $item['status'], array( 'ok' ), true ) ) {
					$more = self::pull( $item, $counts, $errors );
				}
			}
		} catch ( \Throwable $e ) {
			$errors[] = $e->getMessage();
		}
		$total  = $counts['added'] + $counts['modified'] + $counts['removed'];
		$status = $errors ? ( $total ? 'partial' : 'failed' ) : 'ok';
		if ( ! empty( $counts['added'] ) || ! empty( $counts['modified'] ) ) {
			$counts['ruled'] = AJCore_Finance_Store::apply_rules(); // new rows get their rule category straight away
		}
		$db->update( $runs, array( 'finished_at' => AJCore_Finance_Store::now(), 'status' => $status, 'counts' => AJCore_Finance_Store::json( $counts + array( 'more' => $more ) ), 'errors' => $errors ? AJCore_Finance_Store::json( $errors ) : null ), array( 'id' => $run_id ) );
		$upd = array( 'last_sync_at' => AJCore_Finance_Store::now(), 'lock_until' => null );
		if ( 'failed' !== $status ) {
			$upd['last_success_at'] = AJCore_Finance_Store::now();
		}
		$db->update( AJCore_Finance_Store::t( 'items' ), $upd, array( 'id' => (int) $item_id ) );
		if ( $more ) {
			self::schedule_soon( $item_id, 60 ); // hit the time or page limit: carry on shortly from the saved cursor
		}
		return self::run_out( $db->get_row( $db->prepare( "SELECT * FROM `{$runs}` WHERE id = %d", $run_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Page through /transactions/sync. Returns true when Plaid still has more (stopped at a limit). */
	private static function pull( array $item, array &$counts, array &$errors ) {
		$token   = AJCore_Finance_Store::decrypt( $item['access_token'] );
		$cursor  = (string) $item['cursor_value'];
		$start   = $cursor;
		$t0      = time();
		$retried = false;
		$map     = self::account_map( (int) $item['id'] );
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			if ( time() - $t0 > self::MAX_SECS ) {
				return true;
			}
			$r = AJCore_Finance_Plaid::transactions_sync( $token, $cursor );
			if ( '' !== $r['error'] ) {
				if ( 'TRANSACTIONS_SYNC_MUTATION_DURING_PAGINATION' === $r['error_code'] && ! $retried ) {
					$cursor  = $start; // Plaid's rule: restart this pagination from where it began
					$retried = true;
					continue;
				}
				if ( 'PRODUCT_NOT_READY' !== $r['error_code'] ) {
					self::set_status( $item, $r['error_code'], $r['error'] );
					$errors[] = 'transactions: ' . $r['error'];
				}
				return false;
			}
			$b = (array) $r['body'];
			foreach ( (array) ( $b['added'] ?? array() ) as $t ) {
				$map = self::upsert_txn( $item, $t, $map, $counts, 'added' );
			}
			foreach ( (array) ( $b['modified'] ?? array() ) as $t ) {
				$map = self::upsert_txn( $item, $t, $map, $counts, 'modified' );
			}
			foreach ( (array) ( $b['removed'] ?? array() ) as $t ) {
				$counts['removed'] += self::remove_txn( (string) ( $t['transaction_id'] ?? '' ) );
			}
			$counts['pages']++;
			$cursor = (string) ( $b['next_cursor'] ?? $cursor );
			$upd    = array( 'cursor_value' => $cursor );
			if ( isset( $b['transactions_update_status'] ) && 'HISTORICAL_UPDATE_COMPLETE' === $b['transactions_update_status'] ) {
				$upd['history_complete'] = 1;
			}
			AJCore_Finance_Store::db()->update( AJCore_Finance_Store::t( 'items' ), $upd, array( 'id' => (int) $item['id'] ) );
			if ( empty( $b['has_more'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Plaid account_id => our account id, for one item. */
	/** external_id → account id; 0 for an account staff removed (its transactions are skipped). */
	private static function account_map( $item_id ) {
		$db  = AJCore_Finance_Store::db();
		$out = array();
		foreach ( (array) $db->get_results( $db->prepare( 'SELECT id, external_id, excluded_at FROM `' . AJCore_Finance_Store::t( 'accounts' ) . "` WHERE item_id = %d", $item_id ), ARRAY_A ) as $a ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$out[ $a['external_id'] ] = $a['excluded_at'] ? 0 : (int) $a['id'];
		}
		return $out;
	}

	private static function upsert_txn( array $item, array $t, array $map, array &$counts, $kind ) {
		$ext = (string) ( $t['transaction_id'] ?? '' );
		$acc = (string) ( $t['account_id'] ?? '' );
		if ( '' === $ext || '' === $acc || ( isset( $map[ $acc ] ) && 0 === $map[ $acc ] ) ) {
			return $map; // removed by staff: not imported again
		}
		if ( ! isset( $map[ $acc ] ) ) {
			// Account appeared after the last accounts read (rare): re-read accounts once.
			self::refresh_accounts( $item );
			$map = self::account_map( (int) $item['id'] );
			if ( empty( $map[ $acc ] ) ) {
				return $map;
			}
		}
		$db   = AJCore_Finance_Store::db();
		$tbl  = AJCore_Finance_Store::t( 'transactions' );
		$now  = AJCore_Finance_Store::now();
		$pfc  = isset( $t['personal_finance_category'] ) ? (array) $t['personal_finance_category'] : array();
		$amt  = isset( $t['amount'] ) ? (float) $t['amount'] : 0.0;
		$hash = sha1( wp_json_encode( $t ) );
		$row  = array(
			'account_id'          => $map[ $acc ],
			'item_id'             => (int) $item['id'],
			'pending_external_id' => (string) ( $t['pending_transaction_id'] ?? '' ),
			'posted_date'         => substr( (string) ( $t['date'] ?? gmdate( 'Y-m-d' ) ), 0, 10 ),
			'authorized_date'     => ! empty( $t['authorized_date'] ) ? substr( (string) $t['authorized_date'], 0, 10 ) : null,
			'amount'              => round( -$amt, 2 ),
			'provider_amount'     => round( $amt, 2 ),
			'currency'            => (string) ( $t['iso_currency_code'] ?? ( $t['unofficial_currency_code'] ?? 'USD' ) ),
			'name'                => substr( (string) ( $t['name'] ?? '' ), 0, 255 ),
			'merchant'            => substr( (string) ( $t['merchant_name'] ?? '' ), 0, 191 ),
			'category_primary'    => substr( (string) ( $pfc['primary'] ?? '' ), 0, 64 ),
			'category_detailed'   => substr( (string) ( $pfc['detailed'] ?? '' ), 0, 128 ),
			'payment_channel'     => substr( (string) ( $t['payment_channel'] ?? '' ), 0, 32 ),
			'pending'             => ! empty( $t['pending'] ) ? 1 : 0,
			'data'                => wp_json_encode( $t ),
			'hash'                => $hash,
			'updated_at'          => $now,
			'removed_at'          => null,
			'removed_reason'      => '',
		);
		$cur = $db->get_row( $db->prepare( "SELECT id, hash FROM `{$tbl}` WHERE source = 'plaid' AND external_id = %s", $ext ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $cur ) {
			if ( $cur['hash'] !== $hash ) {
				$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
				$counts['modified']++;
			}
		} else {
			$db->insert( $tbl, array_merge( $row, array( 'source' => 'plaid', 'external_id' => $ext, 'first_seen' => $now ) ) );
			$counts['added']++;
		}
		// The pending row this one replaces (if Plaid's removal of it comes later or never), flagged now.
		if ( '' !== $row['pending_external_id'] ) {
			$db->query( $db->prepare( "UPDATE `{$tbl}` SET removed_at = %s, removed_reason = 'posted' WHERE source = 'plaid' AND external_id = %s AND removed_at IS NULL", $now, $row['pending_external_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			AJCore_Finance_Store::carry_edits( 'plaid', $row['pending_external_id'], $ext );
		}
		return $map;
	}

	private static function remove_txn( $ext ) {
		if ( '' === $ext ) {
			return 0;
		}
		$db  = AJCore_Finance_Store::db();
		$tbl = AJCore_Finance_Store::t( 'transactions' );
		// A posted row naming it as its pending transaction means it was replaced, not dropped.
		$posted = (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$tbl}` WHERE source = 'plaid' AND pending_external_id = %s", $ext ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return (int) $db->query( $db->prepare( "UPDATE `{$tbl}` SET removed_at = %s, removed_reason = %s WHERE source = 'plaid' AND external_id = %s AND removed_at IS NULL", AJCore_Finance_Store::now(), $posted ? 'posted' : 'provider_removed', $ext ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function run_out( $run ) {
		if ( ! $run ) {
			return null;
		}
		$run['id']      = (int) $run['id'];
		$run['item_id'] = (int) $run['item_id'];
		$run['counts']  = AJCore_Finance_Store::unjson( $run['counts'] );
		$run['errors']  = AJCore_Finance_Store::unjson( $run['errors'] );
		return $run;
	}

	private static function lock( array $item ) {
		$db  = AJCore_Finance_Store::db();
		$now = AJCore_Finance_Store::now();
		// Atomic: only one request can move lock_until forward when it is empty or stale.
		return (bool) $db->query( $db->prepare( 'UPDATE `' . AJCore_Finance_Store::t( 'items' ) . '` SET lock_until = %s WHERE id = %d AND ( lock_until IS NULL OR lock_until < %s )', gmdate( 'Y-m-d H:i:s', time() + 300 ), (int) $item['id'], $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	// ── webhook ─────────────────────────────────────────────────────────────────

	/**
	 * Plaid webhook: a nudge only. Nothing in the body is trusted beyond the item id; it schedules a sync of that item
	 * (which reads everything from Plaid itself). The URL carries this site's webhook key; other posts are ignored.
	 */
	public static function webhook( WP_REST_Request $req ) {
		$key = AJCore_Finance_Store::webhook_key();
		if ( '' === $key || ! hash_equals( $key, (string) $req->get_param( 'k' ) ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		$b    = $req->get_json_params();
		$ext  = is_array( $b ) ? sanitize_text_field( (string) ( $b['item_id'] ?? '' ) ) : '';
		$item = '' !== $ext ? AJCore_Finance_Store::item_by_ext( 'plaid', $ext ) : null;
		if ( $item && ! $item['removed_at'] && AJCore_Finance_Store::is_owner( $item ) ) {
			self::schedule_soon( (int) $item['id'], 15 );
		}
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}
}
