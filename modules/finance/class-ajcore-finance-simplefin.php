<?php
/**
 * SimpleFIN Bridge provider (paid by the user at SimpleFIN: $1.50/month or $15/year; up to 25 institutions).
 * Protocol: https://www.simplefin.org/protocol.html; Bridge: https://beta-bridge.simplefin.org/ (developer guide /info/developers).
 *
 * - Setup Token (Base64 claim URL, single use) → POST → Access URL with Basic-auth credentials. The Access URL is the
 *   credential: stored encrypted in aj_fin_items.access_token (one item = one Access URL, covering many institutions).
 * - GET {access}/accounts?version=2&start-date&end-date&pending=1: at most 90 days a request; about 24 requests a day
 *   (going far over disables the token), so items sync every 6 hours, and history is filled backwards one 90-day window
 *   at a time (up to 730 days) across runs.
 * - Amount sign: positive = money in (same as our `amount`). Transaction ids are unique within an account, so
 *   external_id is "<account id>:<txn id>".
 * - Pending transactions are imported (pending=1 on the recent window) and fixed once posted: if the posted one keeps the
 *   same id the row is updated in place (pending = 0); if SimpleFIN drops it (posted under a new id, or cancelled) the
 *   pending row is flagged 'pending_gone' on the next recent fetch. The recent window always reaches back to the oldest
 *   open pending row (within 90 days), so every pending row is re-checked until it is settled.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Finance_SimpleFIN {

	const SITE          = 'https://beta-bridge.simplefin.org/';
	const PRICE         = 'Paid: $1.50 per month or $15 per year (SimpleFIN Bridge, up to 25 institutions)';
	const WINDOW_DAYS   = 90;
	const OVERLAP_DAYS  = 5;
	const HISTORY_DAYS  = 730;
	const CRON_EVERY    = 21600; // 6 hours
	const MANUAL_GAP    = 1200;  // 20 minutes between manual syncs
	const BACKFILL_STEP = 3;     // older windows per run

	/** Claim a Setup Token: returns the Access URL or WP_Error. */
	public static function claim( $setup_token ) {
		$url = base64_decode( preg_replace( '/\s+/', '', (string) $setup_token ), true );
		if ( ! $url || 0 !== strpos( $url, 'https://' ) || ! wp_http_validate_url( $url ) ) {
			return new WP_Error( 'fin_sfin', 'That is not a SimpleFIN Setup Token (it should decode to an https claim URL).' );
		}
		$res = wp_safe_remote_post( $url, array( 'timeout' => 30, 'headers' => array( 'Content-Length' => '0' ), 'body' => '' ) );
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'fin_sfin', 'SimpleFIN claim failed: ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 403 === $code ) {
			return new WP_Error( 'fin_sfin', 'SimpleFIN refused the Setup Token: it was already used or does not exist. If you did not use it yourself, disable it at SimpleFIN Bridge and create a new one.' );
		}
		$access = trim( (string) wp_remote_retrieve_body( $res ) );
		if ( 200 !== $code || 0 !== strpos( $access, 'https://' ) || false === strpos( $access, '@' ) ) {
			return new WP_Error( 'fin_sfin', 'SimpleFIN claim returned HTTP ' . $code . ' without an access URL.' );
		}
		return $access;
	}

	/** GET /accounts. Returns array( status, body|null, error ). */
	public static function accounts( $access_url, array $params ) {
		$p = wp_parse_url( $access_url );
		if ( empty( $p['host'] ) || empty( $p['user'] ) || 'https' !== ( $p['scheme'] ?? '' ) ) {
			return array( 'status' => 0, 'body' => null, 'error' => 'Stored SimpleFIN access URL is invalid; add the connection again.' );
		}
		$base = 'https://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . rtrim( (string) ( $p['path'] ?? '' ), '/' ) . '/accounts';
		$res  = wp_safe_remote_get(
			add_query_arg( array_merge( array( 'version' => 2 ), $params ), $base ),
			array(
				'timeout'     => 60,
				'redirection' => 3,
				'headers'     => array( 'Authorization' => 'Basic ' . base64_encode( rawurldecode( $p['user'] ) . ':' . rawurldecode( (string) ( $p['pass'] ?? '' ) ) ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return array( 'status' => 0, 'body' => null, 'error' => $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( 402 === $code ) {
			return array( 'status' => 402, 'body' => null, 'error' => 'SimpleFIN says payment is required: check the SimpleFIN Bridge subscription.' );
		}
		if ( 403 === $code ) {
			return array( 'status' => 403, 'body' => null, 'error' => 'SimpleFIN refused access: the token was disabled at SimpleFIN Bridge, or it is wrong. Add the connection again with a new Setup Token.' );
		}
		if ( 200 !== $code || ! is_array( $data ) ) {
			return array( 'status' => $code, 'body' => null, 'error' => 'SimpleFIN returned HTTP ' . $code . '.' );
		}
		return array( 'status' => 200, 'body' => $data, 'error' => '' );
	}

	/** Messages SimpleFIN asks apps to show (errlist, and the older errors array). Sanitized. */
	public static function messages( array $body ) {
		$out = array();
		foreach ( (array) ( $body['errlist'] ?? array() ) as $e ) {
			if ( is_array( $e ) && ! empty( $e['msg'] ) ) {
				$out[] = sanitize_text_field( (string) $e['msg'] );
			}
		}
		foreach ( (array) ( $body['errors'] ?? array() ) as $e ) {
			if ( is_string( $e ) && '' !== $e ) {
				$out[] = sanitize_text_field( $e );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/** Whether a SimpleFIN item may sync now (rate limit). Returns '' or the reason it may not. */
	public static function wait_reason( array $item, $trigger ) {
		$last = $item['last_sync_at'] ? strtotime( $item['last_sync_at'] . ' UTC' ) : 0;
		$gap  = in_array( $trigger, array( 'manual', 'reconnect' ), true ) ? self::MANUAL_GAP : ( 'link' === $trigger ? 0 : self::CRON_EVERY - 300 );
		if ( $last && time() - $last < $gap ) {
			return 'SimpleFIN allows about 24 requests a day; this connection synced ' . human_time_diff( $last ) . ' ago. Try again in ' . human_time_diff( time(), $last + $gap ) . '.';
		}
		return '';
	}

	/**
	 * One sync run: recent window (since last success minus overlap, at most 90 days), then up to BACKFILL_STEP older
	 * windows until 730 days back or an empty window. Returns true when backfill still has more to do.
	 */
	public static function sync( array $item, array &$counts, array &$errors ) {
		$access = AJCore_Finance_Store::decrypt( $item['access_token'] );
		$state  = AJCore_Finance_Store::unjson( $item['cursor_value'] );
		$now    = time();
		$since  = $item['last_success_at'] ? strtotime( $item['last_success_at'] . ' UTC' ) - self::OVERLAP_DAYS * DAY_IN_SECONDS : 0;
		$start  = max( $now - self::WINDOW_DAYS * DAY_IN_SECONDS, $since ? $since : 0 );
		if ( ! $since ) {
			$start = $now - self::WINDOW_DAYS * DAY_IN_SECONDS;
		}
		// Reach back to the oldest pending row still open, so it is re-checked (and settled) on this run.
		$db     = AJCore_Finance_Store::db();
		$oldest = $db->get_var( $db->prepare( 'SELECT MIN(posted_date) FROM `' . AJCore_Finance_Store::t( 'transactions' ) . "` WHERE source = 'simplefin' AND item_id = %d AND pending = 1 AND removed_at IS NULL", (int) $item['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $oldest ) {
			$start = max( $now - self::WINDOW_DAYS * DAY_IN_SECONDS, min( $start, strtotime( $oldest . ' 00:00:00' ) - DAY_IN_SECONDS ) );
		}

		$r = self::window( $item, $access, $start, $now + DAY_IN_SECONDS, true, $counts, $errors );
		if ( false === $r ) {
			return false;
		}
		if ( ! isset( $state['backfill_before'] ) ) {
			$state['backfill_before'] = $start;
		}
		$floor = $now - self::HISTORY_DAYS * DAY_IN_SECONDS;
		for ( $i = 0; $i < self::BACKFILL_STEP && empty( $state['done'] ); $i++ ) {
			$end = (int) $state['backfill_before'];
			if ( $end <= $floor ) {
				$state['done'] = true;
				break;
			}
			$from = max( $floor, $end - self::WINDOW_DAYS * DAY_IN_SECONDS );
			$n    = self::window( $item, $access, $from, $end, false, $counts, $errors );
			if ( false === $n ) {
				break;
			}
			$state['backfill_before'] = $from;
			if ( 0 === $n ) {
				$state['done'] = true; // the bank has nothing older
			}
		}
		$upd = array( 'cursor_value' => AJCore_Finance_Store::json( $state ) );
		if ( ! empty( $state['done'] ) ) {
			$upd['history_complete'] = 1;
		}
		AJCore_Finance_Store::db()->update( AJCore_Finance_Store::t( 'items' ), $upd, array( 'id' => (int) $item['id'] ) );
		return empty( $state['done'] );
	}

	/** Fetch one date window, store accounts and transactions. Returns the number of transactions seen, or false on error. */
	private static function window( array $item, $access, $from, $to, $recent, array &$counts, array &$errors ) {
		$params = array( 'start-date' => (int) $from, 'end-date' => (int) $to );
		if ( $recent ) {
			$params['pending'] = 1;
		}
		$r = self::accounts( $access, $params );
		$db = AJCore_Finance_Store::db();
		if ( '' !== $r['error'] ) {
			$db->update( AJCore_Finance_Store::t( 'items' ), array( 'status' => 403 === $r['status'] ? 'disconnected' : 'error', 'error_code' => 'HTTP_' . $r['status'], 'error_message' => $r['error'] ), array( 'id' => (int) $item['id'] ) );
			$errors[] = 'SimpleFIN: ' . $r['error'];
			return false;
		}
		$body = $r['body'];
		$msgs = self::messages( $body );
		$db->update( AJCore_Finance_Store::t( 'items' ), array( 'status' => 'ok', 'error_code' => $msgs ? 'SIMPLEFIN_MESSAGE' : '', 'error_message' => $msgs ? implode( ' · ', $msgs ) : null ), array( 'id' => (int) $item['id'] ) );
		foreach ( $msgs as $m ) {
			$errors[] = 'SimpleFIN: ' . $m;
		}
		$conns = array();
		foreach ( (array) ( $body['connections'] ?? array() ) as $c ) {
			if ( isset( $c['conn_id'] ) ) {
				$conns[ (string) $c['conn_id'] ] = (string) ( $c['name'] ?? ( $c['org_name'] ?? '' ) );
			}
		}
		$seen = 0;
		$now  = AJCore_Finance_Store::now();
		$tt   = AJCore_Finance_Store::t( 'transactions' );
		$excluded = AJCore_Finance_Store::excluded_accounts();
		foreach ( (array) ( $body['accounts'] ?? array() ) as $a ) {
			$acc_id = self::upsert_account( $item, $a, $conns, $recent );
			if ( ! $acc_id || in_array( $acc_id, $excluded, true ) ) {
				continue; // removed by staff: not imported again
			}
			$pending_seen = array();
			foreach ( (array) ( $a['transactions'] ?? array() ) as $t ) {
				$seen++;
				$ext = self::txn( $item, $acc_id, (string) $a['id'], $t, $counts );
				if ( $ext && ! empty( $t['pending'] ) ) {
					$pending_seen[] = $ext;
				}
			}
			if ( $recent ) {
				// Pending rows of this account in this window that SimpleFIN no longer returns: posted under a new id, or dropped.
				$sql = $db->prepare( "SELECT id, external_id FROM `{$tt}` WHERE source = 'simplefin' AND account_id = %d AND pending = 1 AND removed_at IS NULL AND posted_date >= %s", $acc_id, wp_date( 'Y-m-d', (int) $from ) ); // phpcs:ignore WordPress.DB.PreparedSQL
				foreach ( (array) $db->get_results( $sql, ARRAY_A ) as $p ) {
					if ( ! in_array( $p['external_id'], $pending_seen, true ) ) {
						$db->update( $tt, array( 'removed_at' => $now, 'removed_reason' => 'pending_gone' ), array( 'id' => (int) $p['id'] ) );
						$counts['removed']++;
					}
				}
			}
		}
		$counts['pages']++;
		return $seen;
	}

	private static function upsert_account( array $item, array $a, array $conns, $with_balance ) {
		$ext = (string) ( $a['id'] ?? '' );
		if ( '' === $ext ) {
			return 0;
		}
		$db   = AJCore_Finance_Store::db();
		$tbl  = AJCore_Finance_Store::t( 'accounts' );
		$now  = AJCore_Finance_Store::now();
		$conn = (string) ( $a['conn_id'] ?? '' );
		$row  = array(
			'item_id'     => (int) $item['id'],
			'name'        => substr( sanitize_text_field( (string) ( $a['name'] ?? '' ) ), 0, 191 ),
			'institution' => substr( sanitize_text_field( $conns[ $conn ] ?? (string) ( $a['conn_name'] ?? ( $a['org']['name'] ?? '' ) ) ), 0, 191 ),
			'currency'    => preg_match( '/^[A-Z]{3}$/', (string) ( $a['currency'] ?? '' ) ) ? (string) $a['currency'] : 'USD',
			'last_seen'   => $now,
			'closed_at'   => null,
		);
		if ( $with_balance ) {
			$row['balance_current']   = isset( $a['balance'] ) && is_numeric( $a['balance'] ) ? (float) $a['balance'] : null;
			$row['balance_available'] = isset( $a['available-balance'] ) && is_numeric( $a['available-balance'] ) ? (float) $a['available-balance'] : null;
			$row['balance_at']        = ! empty( $a['balance-date'] ) ? gmdate( 'Y-m-d H:i:s', (int) $a['balance-date'] ) : $now;
			$copy                     = $a;
			unset( $copy['transactions'] );
			$row['data'] = wp_json_encode( $copy );
		}
		$cur = $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE provider = 'simplefin' AND external_id = %s", $ext ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $cur ) {
			$db->update( $tbl, $row, array( 'id' => (int) $cur ) );
			return (int) $cur;
		}
		// SimpleFIN does not say what kind of account it is; a guess from the name, changeable on the Accounts page.
		$row['type'] = preg_match( '/credit|card|amex|visa|mastercard|discover/i', $row['name'] . ' ' . $row['institution'] ) ? 'credit' : 'depository';
		$db->insert( $tbl, array_merge( $row, array( 'provider' => 'simplefin', 'external_id' => $ext, 'first_seen' => $now ) ) );
		return (int) $db->insert_id;
	}

	/** Upsert one transaction; returns its external_id or ''. */
	private static function txn( array $item, $acc_id, $acc_ext, array $t, array &$counts ) {
		$id = (string) ( $t['id'] ?? '' );
		if ( '' === $id || ! isset( $t['amount'] ) || ! is_numeric( $t['amount'] ) ) {
			return '';
		}
		$ext  = substr( $acc_ext . ':' . $id, 0, 191 );
		$ts   = ! empty( $t['posted'] ) ? (int) $t['posted'] : ( ! empty( $t['transacted_at'] ) ? (int) $t['transacted_at'] : time() );
		$amt  = round( (float) $t['amount'], 2 );
		$db   = AJCore_Finance_Store::db();
		$tbl  = AJCore_Finance_Store::t( 'transactions' );
		$now  = AJCore_Finance_Store::now();
		$hash = sha1( wp_json_encode( $t ) );
		$row  = array(
			'account_id'      => $acc_id,
			'item_id'         => (int) $item['id'],
			'posted_date'     => wp_date( 'Y-m-d', $ts ),
			'authorized_date' => ! empty( $t['transacted_at'] ) ? wp_date( 'Y-m-d', (int) $t['transacted_at'] ) : null,
			'amount'          => $amt,
			'provider_amount' => $amt,
			'name'            => substr( sanitize_text_field( (string) ( $t['description'] ?? '' ) ), 0, 255 ),
			'merchant'        => substr( sanitize_text_field( (string) ( $t['payee'] ?? '' ) ), 0, 191 ),
			'pending'         => ! empty( $t['pending'] ) ? 1 : 0,
			'data'            => wp_json_encode( $t ),
			'hash'            => $hash,
			'updated_at'      => $now,
			'removed_at'      => null,
			'removed_reason'  => '',
		);
		$cur = $db->get_row( $db->prepare( "SELECT id, hash FROM `{$tbl}` WHERE source = 'simplefin' AND external_id = %s", $ext ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $cur ) {
			if ( $cur['hash'] !== $hash ) {
				$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
				$counts['modified']++;
			}
		} else {
			$db->insert( $tbl, array_merge( $row, array( 'source' => 'simplefin', 'external_id' => $ext, 'first_seen' => $now ) ) );
			$counts['added']++;
		}
		return $ext;
	}
}
