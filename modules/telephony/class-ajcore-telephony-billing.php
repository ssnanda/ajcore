<?php
/**
 * Telephony billing: subscriptions, invoices (Zoom billing API when the account allows it, otherwise CSV / PDF /
 * manual import) and the cost model.
 *
 * Cost states, everywhere: actual = from an invoice line; estimate = contract unit price x quantity; unknown = no price.
 * Shared or unallocated invoice lines stay their own lines; nothing is spread across numbers or users.
 * Invoice originals are kept in uploads/ajcore-private/telephony/ (web access denied) on the site that imported them
 * and served through the REST API only.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Telephony_Billing {

	const CATEGORIES = array( 'zoom_phone', 'meetings', 'webinars', 'rooms', 'contact_center', 'other' );
	const LINE_TYPES = array( 'license', 'number', 'device_rental', 'add_on', 'metered', 'international', 'messaging', 'tax', 'regulatory_fee', 'credit', 'discount', 'proration', 'one_time', 'other' );

	// ── subscriptions ───────────────────────────────────────────────────────────

	public static function subscriptions( $account_id ) {
		$db   = AJCore_Telephony_Store::db();
		$rows = (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'subscriptions' ) . '` WHERE account_id = %d ORDER BY category, product', $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( array( __CLASS__, 'sub_out' ), $rows );
	}

	public static function sub_out( $r ) {
		$r['id']            = (int) $r['id'];
		$r['qty_purchased'] = null === $r['qty_purchased'] ? null : (int) $r['qty_purchased'];
		$r['unit_price']    = null === $r['unit_price'] ? null : (float) $r['unit_price'];
		$r['monthly']       = self::monthly( $r );
		return $r;
	}

	/** Monthly equivalent of a subscription, or null when price or quantity is unknown. */
	public static function monthly( $s ) {
		if ( null === $s['unit_price'] || null === $s['qty_purchased'] || 'active' !== $s['status'] ) {
			return null;
		}
		$m = (float) $s['unit_price'] * (int) $s['qty_purchased'];
		return round( 'year' === $s['billing_interval'] ? $m / 12 : $m, 2 );
	}

	public static function save_subscription( array $in, $account_id ) {
		$db  = AJCore_Telephony_Store::db();
		$tbl = AJCore_Telephony_Store::t( 'subscriptions' );
		$id  = isset( $in['id'] ) ? (int) $in['id'] : 0;
		if ( $id && ! empty( $in['delete'] ) ) {
			$db->delete( $tbl, array( 'id' => $id ) );
			return array( 'deleted' => $id );
		}
		$row = array( 'updated_at' => AJCore_Telephony_Store::now() );
		$map = array( 'category' => 'key', 'product' => 'text', 'plan_key' => 'text', 'billing_interval' => 'key', 'status' => 'key', 'note' => 'text', 'renewal_date' => 'date', 'commitment_end' => 'date', 'qty_purchased' => 'int', 'unit_price' => 'num' );
		foreach ( $map as $k => $type ) {
			if ( ! array_key_exists( $k, $in ) ) {
				continue;
			}
			$v = $in[ $k ];
			if ( 'int' === $type ) {
				$v = '' === (string) $v || null === $v ? null : (int) $v;
			} elseif ( 'num' === $type ) {
				$v = '' === (string) $v || null === $v ? null : round( (float) $v, 4 );
			} elseif ( 'date' === $type ) {
				$v = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? (string) $v : null;
			} elseif ( 'key' === $type ) {
				$v = sanitize_key( (string) $v );
			} else {
				$v = sanitize_text_field( (string) $v );
			}
			$row[ $k ] = $v;
		}
		if ( $id ) {
			$cur = $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( ! $cur ) {
				return new WP_Error( 'tel_sub', 'Subscription not found.', array( 'status' => 404 ) );
			}
			self::log_sub_changes( $cur, $row, 'manual' );
			$db->update( $tbl, $row, array( 'id' => $id ) );
		} else {
			$row['account_id'] = $account_id;
			$row['source']     = 'manual';
			$row['as_of']      = AJCore_Telephony_Store::today();
			$db->insert( $tbl, $row );
			$id = (int) $db->insert_id;
		}
		return self::sub_out( $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	private static function log_sub_changes( $cur, $new, $source ) {
		foreach ( array( 'unit_price', 'qty_purchased', 'status', 'renewal_date', 'billing_interval' ) as $f ) {
			if ( ! array_key_exists( $f, $new ) ) {
				continue;
			}
			$old = null === $cur[ $f ] ? '' : (string) ( 'unit_price' === $f ? round( (float) $cur[ $f ], 4 ) : $cur[ $f ] );
			$nv  = null === $new[ $f ] ? '' : (string) $new[ $f ];
			if ( $old !== $nv ) {
				AJCore_Telephony_Store::db()->insert( AJCore_Telephony_Store::t( 'subscription_log' ), array( 'subscription_id' => (int) $cur['id'], 'field' => $f, 'old_value' => $old, 'new_value' => $nv, 'source' => $source, 'changed_on' => AJCore_Telephony_Store::today() ) );
			}
		}
	}

	/** Zoom calling plans -> one subscription row per plan type (purchased qty from Zoom; price stays manual). */
	public static function sync_plans_to_subscriptions( $account_id, array $plans ) {
		$db  = AJCore_Telephony_Store::db();
		$tbl = AJCore_Telephony_Store::t( 'subscriptions' );
		foreach ( $plans as $p ) {
			if ( ! isset( $p['type'] ) ) {
				continue;
			}
			$key = 'plan:' . $p['type'];
			$qty = isset( $p['subscribed'] ) ? (int) $p['subscribed'] : null;
			$cur = $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE account_id = %d AND plan_key = %s", $account_id, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			$row = array( 'qty_purchased' => $qty, 'product' => isset( $p['name'] ) ? substr( (string) $p['name'], 0, 191 ) : $key, 'updated_at' => AJCore_Telephony_Store::now() );
			if ( $cur ) {
				self::log_sub_changes( $cur, $row, 'api' );
				$db->update( $tbl, $row, array( 'id' => (int) $cur['id'] ) );
			} else {
				$db->insert( $tbl, array_merge( $row, array( 'account_id' => $account_id, 'category' => 'zoom_phone', 'plan_key' => $key, 'source' => 'api', 'as_of' => AJCore_Telephony_Store::today() ) ) );
			}
		}
	}

	/**
	 * Zoom billing API, only when the probe says it answers (usually master accounts only). Stores the plan document on
	 * the account and imports invoices not seen before. Returns counts or null.
	 */
	public static function sync_billing_api( $acct ) {
		$out = array();
		if ( AJCore_Telephony_Zoom::can( $acct, 'plans' ) ) {
			$r = AJCore_Telephony_Zoom::call( 'GET', '/accounts/me/plans' );
			if ( '' === $r['error'] ) {
				$identity                  = AJCore_Telephony_Store::unjson( $acct['identity'] );
				$identity['billing_plans'] = $r['body'];
				AJCore_Telephony_Store::db()->update( AJCore_Telephony_Store::t( 'accounts' ), array( 'identity' => AJCore_Telephony_Store::json( $identity ) ), array( 'id' => (int) $acct['id'] ) );
				$out['plans'] = 1;
			}
		}
		if ( 'no' !== AJCore_Telephony_Zoom::cap_state( $acct, 'billing_invoices' ) ) { // rate_limited: try; a 429 again just imports nothing
			$r   = AJCore_Telephony_Zoom::list_all( '/accounts/me/billing/invoices', 'invoices', 5 );
			$new = 0;
			foreach ( $r['items'] as $inv ) {
				$no = (string) ( isset( $inv['invoice_number'] ) ? $inv['invoice_number'] : ( isset( $inv['id'] ) ? $inv['id'] : '' ) );
				if ( '' === $no || self::find_duplicate( (int) $acct['id'], $no, '' ) ) {
					continue;
				}
				$lines = array();
				if ( ! empty( $inv['id'] ) ) {
					$d = AJCore_Telephony_Zoom::call( 'GET', '/accounts/me/billing/invoices/' . rawurlencode( (string) $inv['id'] ) );
					foreach ( (array) ( isset( $d['body']['invoice_items'] ) ? $d['body']['invoice_items'] : array() ) as $it ) {
						$desc    = (string) ( isset( $it['item'] ) ? $it['item'] : ( isset( $it['description'] ) ? $it['description'] : ( isset( $it['name'] ) ? $it['name'] : '' ) ) );
						$lines[] = array(
							'description'  => $desc,
							'qty'          => isset( $it['quantity'] ) ? $it['quantity'] : null,
							'unit_price'   => isset( $it['unit_price'] ) ? $it['unit_price'] : null,
							'amount'       => isset( $it['total_amount'] ) ? $it['total_amount'] : ( isset( $it['amount'] ) ? $it['amount'] : 0 ),
							'period_start' => isset( $it['start_date'] ) ? $it['start_date'] : null,
							'period_end'   => isset( $it['end_date'] ) ? $it['end_date'] : null,
						);
					}
				}
				$res = self::create_invoice(
					(int) $acct['id'],
					array(
						'source'       => 'api',
						'invoice_no'   => $no,
						'invoice_date' => isset( $inv['invoice_date'] ) ? substr( (string) $inv['invoice_date'], 0, 10 ) : '',
						'total'        => isset( $inv['total_amount'] ) ? $inv['total_amount'] : null,
						'currency'     => isset( $inv['currency'] ) ? $inv['currency'] : 'USD',
						'paid_status'  => isset( $inv['balance'] ) ? ( (float) $inv['balance'] > 0 ? 'unpaid' : 'paid' ) : 'unknown',
						'lines'        => $lines,
					)
				);
				if ( ! is_wp_error( $res ) ) {
					$new++;
				}
			}
			$out['invoices_new'] = $new;
		}
		return $out ? $out : null;
	}

	// ── invoices ────────────────────────────────────────────────────────────────

	public static function classify( $desc ) {
		$d   = strtolower( (string) $desc );
		$cat = 'other';
		if ( preg_match( '/phone|calling|pbx|\bdid\b|toll|number|metered|international|sms|mms|messag|desk phone|hot desk|common area|e911|911/', $d ) ) {
			$cat = 'zoom_phone';
		} elseif ( preg_match( '/webinar|events/', $d ) ) {
			$cat = 'webinars';
		} elseif ( preg_match( '/room|whiteboard/', $d ) ) {
			$cat = 'rooms';
		} elseif ( preg_match( '/contact center/', $d ) ) {
			$cat = 'contact_center';
		} elseif ( preg_match( '/meeting|zoom (pro|business|one)|workplace|large meeting|cloud recording|license/', $d ) ) {
			$cat = 'meetings';
		}
		$type = 'other';
		$rules = array(
			'tax'            => '/\btax(es)?\b|\bvat\b|\bgst\b/',
			'regulatory_fee' => '/regulatory|universal service|\busf\b|e911 fee|911 fee|recovery fee|surcharge|\bfee\b/',
			'credit'         => '/credit|refund/',
			'discount'       => '/discount|promo|coupon/',
			'proration'      => '/prorat|partial period/',
			'one_time'       => '/one[- ]?time|setup|activation|porting fee/',
			'device_rental'  => '/rental|hardware as a service|haas|device lease/',
			'messaging'      => '/\bsms\b|\bmms\b|messag/',
			'metered'        => '/metered|usage|per minute|minutes/',
			'international'  => '/international/',
			'number'         => '/additional (phone )?number|phone number|\bdid\b|toll[- ]?free number/',
			'add_on'         => '/add[- ]?on|power pack|recording|hot desk|common area/',
			'license'        => '/license|plan|unlimited|metered plan|pro\b|business|seat|global select|subscription/',
		);
		foreach ( $rules as $t => $re ) {
			if ( preg_match( $re, $d ) ) {
				$type = $t;
				break;
			}
		}
		return array( $cat, $type );
	}

	public static function find_duplicate( $account_id, $invoice_no, $hash ) {
		$db  = AJCore_Telephony_Store::db();
		$tbl = AJCore_Telephony_Store::t( 'billing_docs' );
		if ( '' !== (string) $invoice_no ) {
			$id = $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE account_id = %d AND invoice_no = %s LIMIT 1", $account_id, $invoice_no ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $id ) {
				return (int) $id;
			}
		}
		if ( '' !== (string) $hash ) {
			$id = $db->get_var( $db->prepare( "SELECT id FROM `{$tbl}` WHERE account_id = %d AND content_hash = %s LIMIT 1", $account_id, $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			if ( $id ) {
				return (int) $id;
			}
		}
		return 0;
	}

	private static function money( $v ) {
		if ( null === $v || '' === (string) $v ) {
			return null;
		}
		$s   = trim( (string) $v );
		$neg = ( 0 === strpos( $s, '-' ) ) || ( '(' === substr( $s, 0, 1 ) );
		$n   = (float) preg_replace( '/[^\d.]/', '', $s );
		return round( $neg ? -$n : $n, 4 );
	}

	private static function date( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return null;
		}
		$t = strtotime( $v );
		return $t ? gmdate( 'Y-m-d', $t ) : null;
	}

	/**
	 * Create one invoice with its lines. $in: source, invoice_no, invoice_date, period_start, period_end, currency, subtotal,
	 * tax, total, paid_status, note, lines[] (description, qty, unit_price, amount, category?, line_type?, period_*), file
	 * (array name, path, hash). Duplicate (same invoice number or same file) returns WP_Error 409 with the existing id.
	 */
	public static function create_invoice( $account_id, array $in ) {
		AJCore_Telephony_Store::ensure_schema();
		$no   = sanitize_text_field( (string) ( isset( $in['invoice_no'] ) ? $in['invoice_no'] : '' ) );
		$hash = isset( $in['file']['hash'] ) ? (string) $in['file']['hash'] : ( isset( $in['content_hash'] ) ? (string) $in['content_hash'] : '' );
		$dup  = self::find_duplicate( $account_id, $no, $hash );
		if ( $dup ) {
			return new WP_Error( 'tel_duplicate', 'This invoice is already imported (#' . $dup . ').', array( 'status' => 409, 'existing_id' => $dup ) );
		}
		$lines = array();
		$sum   = 0.0;
		$tax   = 0.0;
		foreach ( (array) ( isset( $in['lines'] ) ? $in['lines'] : array() ) as $l ) {
			$desc = sanitize_text_field( (string) ( isset( $l['description'] ) ? $l['description'] : '' ) );
			$amt  = self::money( isset( $l['amount'] ) ? $l['amount'] : null );
			if ( '' === $desc && null === $amt ) {
				continue;
			}
			list( $cat, $type ) = self::classify( $desc );
			$cat     = ! empty( $l['category'] ) && in_array( $l['category'], self::CATEGORIES, true ) ? $l['category'] : $cat;
			$type    = ! empty( $l['line_type'] ) && in_array( $l['line_type'], self::LINE_TYPES, true ) ? $l['line_type'] : $type;
			$amt     = null === $amt ? 0.0 : $amt;
			$lines[] = array(
				'category'     => $cat,
				'line_type'    => $type,
				'description'  => substr( $desc, 0, 255 ),
				'qty'          => self::money( isset( $l['qty'] ) ? $l['qty'] : null ),
				'unit_price'   => self::money( isset( $l['unit_price'] ) ? $l['unit_price'] : null ),
				'amount'       => round( $amt, 2 ),
				'period_start' => self::date( isset( $l['period_start'] ) ? $l['period_start'] : '' ),
				'period_end'   => self::date( isset( $l['period_end'] ) ? $l['period_end'] : '' ),
			);
			$sum += $amt;
			if ( 'tax' === $type ) {
				$tax += $amt;
			}
		}
		$total = self::money( isset( $in['total'] ) ? $in['total'] : null );
		$db    = AJCore_Telephony_Store::db();
		$doc   = array(
			'account_id'   => $account_id,
			'source'       => in_array( isset( $in['source'] ) ? $in['source'] : '', array( 'api', 'pdf', 'csv', 'manual' ), true ) ? $in['source'] : 'manual',
			'invoice_no'   => substr( $no, 0, 64 ),
			'invoice_date' => self::date( isset( $in['invoice_date'] ) ? $in['invoice_date'] : '' ),
			'period_start' => self::date( isset( $in['period_start'] ) ? $in['period_start'] : '' ),
			'period_end'   => self::date( isset( $in['period_end'] ) ? $in['period_end'] : '' ),
			'currency'     => strtoupper( substr( sanitize_key( isset( $in['currency'] ) ? $in['currency'] : 'usd' ), 0, 3 ) ),
			'subtotal'     => isset( $in['subtotal'] ) && '' !== (string) $in['subtotal'] ? self::money( $in['subtotal'] ) : ( $lines ? round( $sum - $tax, 2 ) : null ),
			'tax'          => isset( $in['tax'] ) && '' !== (string) $in['tax'] ? self::money( $in['tax'] ) : ( $lines ? round( $tax, 2 ) : null ),
			'total'        => null !== $total ? $total : ( $lines ? round( $sum, 2 ) : null ),
			'paid_status'  => in_array( isset( $in['paid_status'] ) ? $in['paid_status'] : '', array( 'paid', 'unpaid', 'partial', 'unknown' ), true ) ? $in['paid_status'] : 'unknown',
			'file_name'    => isset( $in['file']['name'] ) ? substr( sanitize_file_name( $in['file']['name'] ), 0, 191 ) : '',
			'file_path'    => isset( $in['file']['path'] ) ? (string) $in['file']['path'] : '',
			'file_site'    => isset( $in['file']['path'] ) ? AJCore_Telephony_Store::site() : '',
			'content_hash' => $hash,
			'note'         => sanitize_text_field( (string) ( isset( $in['note'] ) ? $in['note'] : '' ) ),
			'created_by'   => AJCore_Telephony_Store::user_login(),
			'created_at'   => AJCore_Telephony_Store::now(),
			'updated_at'   => AJCore_Telephony_Store::now(),
		);
		$db->insert( AJCore_Telephony_Store::t( 'billing_docs' ), $doc );
		$doc_id = (int) $db->insert_id;
		foreach ( $lines as $l ) {
			$l['doc_id'] = $doc_id;
			$db->insert( AJCore_Telephony_Store::t( 'billing_lines' ), $l );
		}
		AJCore_Telephony_Store::log_change( $account_id, 0, 'invoice_import', array( 'invoice_no' => $no, 'source' => $doc['source'] ), null, null, 'ok', array( 'doc_id' => $doc_id, 'lines' => count( $lines ) ) );
		return self::invoice( $doc_id );
	}

	public static function invoice( $id ) {
		$db  = AJCore_Telephony_Store::db();
		$doc = $db->get_row( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'billing_docs' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $doc ) {
			return null;
		}
		$doc            = self::doc_out( $doc );
		$doc['lines']   = array_map( static function ( $l ) {
			$l['id']         = (int) $l['id'];
			$l['amount']     = (float) $l['amount'];
			$l['qty']        = null === $l['qty'] ? null : (float) $l['qty'];
			$l['unit_price'] = null === $l['unit_price'] ? null : (float) $l['unit_price'];
			return $l;
		}, (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'billing_lines' ) . '` WHERE doc_id = %d ORDER BY id', $id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $doc;
	}

	private static function doc_out( $d ) {
		$d['id']       = (int) $d['id'];
		$d['total']    = null === $d['total'] ? null : (float) $d['total'];
		$d['tax']      = null === $d['tax'] ? null : (float) $d['tax'];
		$d['subtotal'] = null === $d['subtotal'] ? null : (float) $d['subtotal'];
		$d['has_file'] = '' !== $d['file_path'];
		$d['file_here'] = '' !== $d['file_path'] && AJCore_Telephony_Store::site() === $d['file_site'];
		unset( $d['file_path'] );
		return $d;
	}

	public static function invoices( $account_id ) {
		$db = AJCore_Telephony_Store::db();
		return array_map( array( __CLASS__, 'doc_out' ), (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'billing_docs' ) . '` WHERE account_id = %d ORDER BY invoice_date DESC, id DESC', $account_id ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/** Edit header fields, line categories/types, or delete (lines and file go too). */
	public static function update_invoice( $id, array $in ) {
		$db  = AJCore_Telephony_Store::db();
		$tbl = AJCore_Telephony_Store::t( 'billing_docs' );
		$doc = $db->get_row( $db->prepare( "SELECT * FROM `{$tbl}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $doc ) {
			return new WP_Error( 'tel_invoice', 'Invoice not found.', array( 'status' => 404 ) );
		}
		if ( ! empty( $in['delete'] ) ) {
			$db->delete( AJCore_Telephony_Store::t( 'billing_lines' ), array( 'doc_id' => $id ) );
			$db->delete( $tbl, array( 'id' => $id ) );
			$path = self::file_abs( $doc );
			if ( $path && file_exists( $path ) ) {
				self::trash_file( $path );
			}
			AJCore_Telephony_Store::log_change( (int) $doc['account_id'], 0, 'invoice_delete', array( 'id' => $id, 'invoice_no' => $doc['invoice_no'] ), $doc, null, 'ok', null );
			return array( 'deleted' => $id );
		}
		$row = array( 'updated_at' => AJCore_Telephony_Store::now() );
		foreach ( array( 'invoice_no', 'note' ) as $k ) {
			if ( isset( $in[ $k ] ) ) {
				$row[ $k ] = sanitize_text_field( (string) $in[ $k ] );
			}
		}
		foreach ( array( 'invoice_date', 'period_start', 'period_end' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = self::date( $in[ $k ] );
			}
		}
		foreach ( array( 'total', 'tax', 'subtotal' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$row[ $k ] = self::money( $in[ $k ] );
			}
		}
		if ( isset( $in['paid_status'] ) && in_array( $in['paid_status'], array( 'paid', 'unpaid', 'partial', 'unknown' ), true ) ) {
			$row['paid_status'] = $in['paid_status'];
		}
		$db->update( $tbl, $row, array( 'id' => $id ) );
		foreach ( (array) ( isset( $in['lines'] ) ? $in['lines'] : array() ) as $l ) {
			if ( empty( $l['id'] ) ) {
				continue;
			}
			$u = array();
			if ( isset( $l['category'] ) && in_array( $l['category'], self::CATEGORIES, true ) ) {
				$u['category'] = $l['category'];
			}
			if ( isset( $l['line_type'] ) && in_array( $l['line_type'], self::LINE_TYPES, true ) ) {
				$u['line_type'] = $l['line_type'];
			}
			if ( array_key_exists( 'resource_id', $l ) ) {
				$u['resource_id'] = $l['resource_id'] ? (int) $l['resource_id'] : null;
			}
			if ( $u ) {
				$db->update( AJCore_Telephony_Store::t( 'billing_lines' ), $u, array( 'id' => (int) $l['id'], 'doc_id' => $id ) );
			}
		}
		return self::invoice( $id );
	}

	// ── files ───────────────────────────────────────────────────────────────────

	private static function dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'ajcore-private/telephony';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php // Silence.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/** Keep an uploaded original. Returns array( name, path (relative), hash ) or WP_Error. */
	public static function store_file( array $upload ) {
		if ( empty( $upload['tmp_name'] ) || ! is_uploaded_file( $upload['tmp_name'] ) ) {
			return new WP_Error( 'tel_file', 'No file received.' );
		}
		$name = sanitize_file_name( (string) $upload['name'] );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'pdf', 'csv' ), true ) ) {
			return new WP_Error( 'tel_file', 'Only PDF or CSV invoices are accepted.' );
		}
		if ( (int) $upload['size'] > 20 * MB_IN_BYTES ) {
			return new WP_Error( 'tel_file', 'File is larger than 20 MB.' );
		}
		$hash = hash_file( 'sha256', $upload['tmp_name'] );
		$rel  = gmdate( 'Y' ) . '/' . substr( $hash, 0, 16 ) . '-' . wp_generate_password( 8, false ) . '.' . $ext;
		$abs  = self::dir() . '/' . $rel;
		wp_mkdir_p( dirname( $abs ) );
		if ( ! move_uploaded_file( $upload['tmp_name'], $abs ) ) {
			return new WP_Error( 'tel_file', 'Could not store the file.' );
		}
		return array( 'name' => $name, 'path' => $rel, 'hash' => $hash, 'abs' => $abs );
	}

	public static function file_abs( $doc ) {
		if ( empty( $doc['file_path'] ) || AJCore_Telephony_Store::site() !== $doc['file_site'] ) {
			return '';
		}
		$abs = self::dir() . '/' . ltrim( str_replace( '..', '', (string) $doc['file_path'] ), '/' );
		return $abs;
	}

	public static function file_payload( $id ) {
		$db  = AJCore_Telephony_Store::db();
		$doc = $db->get_row( $db->prepare( 'SELECT * FROM `' . AJCore_Telephony_Store::t( 'billing_docs' ) . '` WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( ! $doc || '' === $doc['file_path'] ) {
			return new WP_Error( 'tel_file', 'No original file for this invoice.', array( 'status' => 404 ) );
		}
		$abs = self::file_abs( $doc );
		if ( '' === $abs ) {
			return new WP_Error( 'tel_file', 'The original is stored on ' . $doc['file_site'] . '.', array( 'status' => 404 ) );
		}
		if ( ! file_exists( $abs ) ) {
			return new WP_Error( 'tel_file', 'The original file is missing.', array( 'status' => 404 ) );
		}
		$ext = strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) );
		return array( 'name' => $doc['file_name'], 'mime' => 'pdf' === $ext ? 'application/pdf' : 'text/csv', 'data' => base64_encode( (string) file_get_contents( $abs ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/** Move a file into a .trash folder next to it rather than deleting it. */
	private static function trash_file( $abs ) {
		$trash = self::dir() . '/.trash';
		wp_mkdir_p( $trash );
		@rename( $abs, $trash . '/' . gmdate( 'Ymd-His' ) . '-' . basename( $abs ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Parse an invoice CSV. Headers are matched loosely (Invoice Number, Invoice Date, Description/Item/Product, Quantity,
	 * Unit Price, Amount/Total, Start/End Date). Rows are grouped by invoice number when the file has that column.
	 * Returns array of invoices (header fields + lines) or WP_Error.
	 */
	public static function parse_csv( $abs, array $defaults ) {
		$fh = fopen( $abs, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			return new WP_Error( 'tel_csv', 'Could not read the CSV.' );
		}
		$head = fgetcsv( $fh );
		if ( ! $head ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'tel_csv', 'The CSV is empty.' );
		}
		$head = array_map( static function ( $h ) {
			return strtolower( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $h ) ) );
		}, $head );
		$syn  = array(
			'invoice_no'   => array( 'invoice number', 'invoice #', 'invoice no', 'invoice id', 'invoice' ),
			'invoice_date' => array( 'invoice date', 'billing date', 'date' ),
			'description'  => array( 'description', 'item', 'product', 'charge description', 'item description', 'name', 'plan' ),
			'qty'          => array( 'quantity', 'qty', 'units' ),
			'unit_price'   => array( 'unit price', 'price', 'rate', 'unit cost', 'list price' ),
			'amount'       => array( 'amount', 'line total', 'total', 'extended amount', 'net amount', 'charge', 'total amount' ),
			'period_start' => array( 'start date', 'service start', 'period start', 'from' ),
			'period_end'   => array( 'end date', 'service end', 'period end', 'to' ),
		);
		$col  = array();
		foreach ( $syn as $field => $names ) {
			foreach ( $names as $n ) {
				$i = array_search( $n, $head, true );
				if ( false !== $i && ! in_array( $i, $col, true ) ) {
					$col[ $field ] = $i;
					break;
				}
			}
		}
		if ( ! isset( $col['description'] ) || ! isset( $col['amount'] ) ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'tel_csv', 'The CSV needs a description column and an amount column. Found: ' . implode( ', ', $head ) );
		}
		$groups = array();
		while ( false !== ( $row = fgetcsv( $fh ) ) ) {
			if ( ! array_filter( $row, 'strlen' ) ) {
				continue;
			}
			$v  = static function ( $f ) use ( $row, $col ) {
				return isset( $col[ $f ] ) && isset( $row[ $col[ $f ] ] ) ? trim( (string) $row[ $col[ $f ] ] ) : '';
			};
			$no = '' !== $v( 'invoice_no' ) ? $v( 'invoice_no' ) : (string) ( isset( $defaults['invoice_no'] ) ? $defaults['invoice_no'] : '' );
			if ( ! isset( $groups[ $no ] ) ) {
				$groups[ $no ] = array_merge( $defaults, array( 'invoice_no' => $no, 'invoice_date' => '' !== $v( 'invoice_date' ) ? $v( 'invoice_date' ) : ( isset( $defaults['invoice_date'] ) ? $defaults['invoice_date'] : '' ), 'lines' => array() ) );
			}
			$groups[ $no ]['lines'][] = array( 'description' => $v( 'description' ), 'qty' => $v( 'qty' ), 'unit_price' => $v( 'unit_price' ), 'amount' => $v( 'amount' ), 'period_start' => $v( 'period_start' ), 'period_end' => $v( 'period_end' ) );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array_values( $groups );
	}

	// ── cost model ──────────────────────────────────────────────────────────────

	/** Unit price lookup: plan:<type> and 'numbers' subscription rows. */
	public static function price_book( $account_id ) {
		$book = array();
		foreach ( self::subscriptions( $account_id ) as $s ) {
			if ( '' !== $s['plan_key'] && null !== $s['unit_price'] && 'active' === $s['status'] ) {
				$book[ $s['plan_key'] ] = array( 'price' => 'year' === $s['billing_interval'] ? $s['unit_price'] / 12 : $s['unit_price'], 'product' => $s['product'] );
			}
		}
		return $book;
	}

	/** Known monthly cost of one resource: array( amount|null, state estimate|unknown, basis ). */
	public static function resource_cost( array $r, array $book ) {
		if ( 'user' === $r['kind'] || 'common_area' === $r['kind'] ) {
			$total = 0.0;
			$basis = array();
			$known = false;
			foreach ( (array) ( isset( $r['data']['calling_plans'] ) ? $r['data']['calling_plans'] : array() ) as $p ) {
				$k = 'plan:' . ( isset( $p['type'] ) ? $p['type'] : '' );
				if ( isset( $book[ $k ] ) ) {
					$total  += $book[ $k ]['price'];
					$basis[] = $book[ $k ]['product'];
					$known   = true;
				} else {
					$basis[] = ( isset( $p['name'] ) ? $p['name'] : $k ) . ' (no price)';
				}
			}
			return array( $known ? round( $total, 2 ) : null, $known ? 'estimate' : 'unknown', implode( ', ', $basis ) );
		}
		if ( 'number' === $r['kind'] ) {
			if ( isset( self::included_numbers( (int) $r['account_id'] )[ (string) $r['external_id'] ] ) ) {
				return array( 0.0, 'estimate', 'Included with the calling plan' );
			}
			$k = ( isset( $r['data']['number_type'] ) && 'tollfree' === strtolower( str_replace( array( '-', '_', ' ' ), '', (string) $r['data']['number_type'] ) ) ) && isset( $book['numbers_tollfree'] ) ? 'numbers_tollfree' : 'numbers';
			return isset( $book[ $k ] ) ? array( round( $book[ $k ]['price'], 2 ), 'estimate', $book[ $k ]['product'] ) : array( null, 'unknown', 'Set a price on a subscription with plan key "numbers"' );
		}
		return array( null, 'unknown', '' );
	}

	/**
	 * Numbers that come with a calling plan: each plan license on a user or common area includes one number, taken to be
	 * the holder's first listed number (one per plan). Everything else is an extra number billed on its own.
	 * Returns external number id => true. Cached per request.
	 */
	public static function included_numbers( $account_id ) {
		static $cache = array();
		if ( isset( $cache[ $account_id ] ) ) {
			return $cache[ $account_id ];
		}
		$db  = AJCore_Telephony_Store::db();
		$rt  = AJCore_Telephony_Store::t( 'resources' );
		$out = array();
		foreach ( (array) $db->get_col( $db->prepare( "SELECT data FROM `{$rt}` WHERE account_id = %d AND kind IN ('user','common_area') AND removed_at IS NULL", $account_id ) ) as $json ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$d     = AJCore_Telephony_Store::unjson( $json );
			$plans = isset( $d['calling_plans'] ) ? count( (array) $d['calling_plans'] ) : 0;
			foreach ( array_slice( (array) ( isset( $d['phone_numbers'] ) ? $d['phone_numbers'] : array() ), 0, $plans ) as $n ) {
				if ( is_array( $n ) && ! empty( $n['id'] ) ) {
					$out[ (string) $n['id'] ] = true;
				}
			}
		}
		return ( $cache[ $account_id ] = $out );
	}

	public static function summary( $account_id, array $filters = array() ) {
		$db    = AJCore_Telephony_Store::db();
		$subs  = self::subscriptions( $account_id );
		$book  = self::price_book( $account_id );
		$rt    = AJCore_Telephony_Store::t( 'resources' );

		// Recurring estimate from subscriptions.
		$monthly_known = 0.0;
		$unknown_subs  = 0;
		foreach ( $subs as $s ) {
			if ( 'active' !== $s['status'] ) {
				continue;
			}
			if ( null === $s['monthly'] ) {
				$unknown_subs++;
			} else {
				$monthly_known += $s['monthly'];
			}
		}

		// Licenses: purchased vs assigned (Zoom calling plans).
		$plans = array();
		foreach ( (array) $db->get_results( $db->prepare( "SELECT * FROM `{$rt}` WHERE account_id = %d AND kind = 'calling_plan' AND removed_at IS NULL", $account_id ), ARRAY_A ) as $p ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$d       = AJCore_Telephony_Store::unjson( $p['data'] );
			$sub     = isset( $d['subscribed'] ) ? (int) $d['subscribed'] : null;
			$asg     = isset( $d['assigned'] ) ? (int) $d['assigned'] : null;
			$k       = 'plan:' . $p['external_id'];
			$unused  = null !== $sub && null !== $asg ? max( 0, $sub - $asg ) : null;
			$plans[] = array( 'type' => $p['external_id'], 'name' => $p['name'], 'purchased' => $sub, 'assigned' => $asg, 'unused' => $unused, 'unit_price' => isset( $book[ $k ] ) ? round( $book[ $k ]['price'], 2 ) : null );
		}

		// Numbers.
		$nums = $db->get_row( $db->prepare( "SELECT SUM(status = 'assigned') AS assigned, SUM(status <> 'assigned') AS unassigned, SUM(status <> 'assigned' AND hold <> '') AS held FROM `{$rt}` WHERE account_id = %d AND kind = 'number' AND removed_at IS NULL", $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Actual spend from invoices.
		$dt     = AJCore_Telephony_Store::t( 'billing_docs' );
		$lt     = AJCore_Telephony_Store::t( 'billing_lines' );
		$from   = ! empty( $filters['from'] ) ? $filters['from'] : gmdate( 'Y-m-01', strtotime( '-11 months' ) );
		$to     = ! empty( $filters['to'] ) ? $filters['to'] : gmdate( 'Y-m-d' );
		$months = (array) $db->get_results( $db->prepare( "SELECT DATE_FORMAT(invoice_date, '%%Y-%%m') AS month, SUM(total) AS total, COUNT(*) AS invoices FROM `{$dt}` WHERE account_id = %d AND invoice_date BETWEEN %s AND %s GROUP BY month ORDER BY month", $account_id, $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$by_cat = (array) $db->get_results( $db->prepare( "SELECT l.category, l.line_type, SUM(l.amount) AS amount FROM `{$lt}` l JOIN `{$dt}` d ON d.id = l.doc_id WHERE d.account_id = %d AND d.invoice_date BETWEEN %s AND %s GROUP BY l.category, l.line_type ORDER BY amount DESC", $account_id, $from, $to ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$ytd    = (float) $db->get_var( $db->prepare( "SELECT COALESCE(SUM(total),0) FROM `{$dt}` WHERE account_id = %d AND invoice_date >= %s", $account_id, gmdate( 'Y-01-01' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$last12 = (float) $db->get_var( $db->prepare( "SELECT COALESCE(SUM(total),0) FROM `{$dt}` WHERE account_id = %d AND invoice_date >= %s", $account_id, gmdate( 'Y-m-d', strtotime( '-12 months' ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$latest = $db->get_row( $db->prepare( "SELECT id, invoice_no, invoice_date, total, source, updated_at FROM `{$dt}` WHERE account_id = %d ORDER BY invoice_date DESC, id DESC LIMIT 1", $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		// Anomalies: latest invoice vs average of the 3 before it (> 15%), and unclassified lines.
		$anomalies = array();
		$recent    = (array) $db->get_results( $db->prepare( "SELECT invoice_no, invoice_date, total FROM `{$dt}` WHERE account_id = %d AND total IS NOT NULL ORDER BY invoice_date DESC LIMIT 4", $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( count( $recent ) >= 2 ) {
			$head = array_shift( $recent );
			$avg  = array_sum( array_map( static function ( $r ) {
				return (float) $r['total'];
			}, $recent ) ) / count( $recent );
			if ( $avg > 0 && abs( (float) $head['total'] - $avg ) / $avg > 0.15 ) {
				$anomalies[] = array( 'type' => 'invoice_change', 'message' => sprintf( 'Invoice %s (%s) is %s%% %s the previous average ($%s vs $%s).', $head['invoice_no'], $head['invoice_date'], round( abs( (float) $head['total'] - $avg ) / $avg * 100 ), (float) $head['total'] > $avg ? 'above' : 'below', number_format( (float) $head['total'], 2 ), number_format( $avg, 2 ) ) );
			}
		}
		$other = (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$lt}` l JOIN `{$dt}` d ON d.id = l.doc_id WHERE d.account_id = %d AND l.line_type = 'other'", $account_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $other ) {
			$anomalies[] = array( 'type' => 'unclassified', 'message' => $other . ' invoice line(s) have no type; set one on the invoice.' );
		}

		// Price changes: subscription log + invoice unit prices changing per description.
		$changes = array();
		$sl      = AJCore_Telephony_Store::t( 'subscription_log' );
		$st      = AJCore_Telephony_Store::t( 'subscriptions' );
		foreach ( (array) $db->get_results( $db->prepare( "SELECT s.product, l.old_value, l.new_value, l.changed_on, l.source FROM `{$sl}` l JOIN `{$st}` s ON s.id = l.subscription_id WHERE s.account_id = %d AND l.field = 'unit_price' ORDER BY l.changed_on DESC LIMIT 50", $account_id ), ARRAY_A ) as $c ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$changes[] = array( 'product' => $c['product'], 'from' => $c['old_value'], 'to' => $c['new_value'], 'date' => $c['changed_on'], 'source' => 'subscription (' . $c['source'] . ')' );
		}
		$prev = array();
		foreach ( (array) $db->get_results( $db->prepare( "SELECT l.description, l.unit_price, d.invoice_date, d.invoice_no FROM `{$lt}` l JOIN `{$dt}` d ON d.id = l.doc_id WHERE d.account_id = %d AND l.unit_price IS NOT NULL AND l.line_type IN ('license','number','add_on','device_rental') ORDER BY d.invoice_date ASC", $account_id ), ARRAY_A ) as $l ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$k = strtolower( $l['description'] );
			if ( isset( $prev[ $k ] ) && abs( (float) $prev[ $k ] - (float) $l['unit_price'] ) > 0.001 ) {
				$changes[] = array( 'product' => $l['description'], 'from' => (string) (float) $prev[ $k ], 'to' => (string) (float) $l['unit_price'], 'date' => $l['invoice_date'], 'source' => 'invoice ' . $l['invoice_no'] );
			}
			$prev[ $k ] = $l['unit_price'];
		}

		// Renewals within 120 days.
		$renewals = array_values( array_filter( $subs, static function ( $s ) {
			return ! empty( $s['renewal_date'] ) && $s['renewal_date'] >= gmdate( 'Y-m-d' ) && $s['renewal_date'] <= gmdate( 'Y-m-d', strtotime( '+120 days' ) );
		} ) );

		return array(
			'monthly_recurring_estimate' => round( $monthly_known, 2 ),
			'subscriptions_without_price' => $unknown_subs,
			'annual_recurring_estimate'  => round( $monthly_known * 12, 2 ),
			'actual_ytd'                 => round( $ytd, 2 ),
			'actual_last_12_months'      => round( $last12, 2 ),
			'months'                     => $months,
			'by_category'                => $by_cat,
			'latest_invoice'             => $latest,
			'plans'                      => $plans,
			'numbers'                    => array( 'assigned' => (int) ( $nums['assigned'] ?? 0 ), 'unassigned' => (int) ( $nums['unassigned'] ?? 0 ), 'held' => (int) ( $nums['held'] ?? 0 ), 'included' => count( self::included_numbers( $account_id ) ), 'extra' => max( 0, (int) ( $nums['assigned'] ?? 0 ) + (int) ( $nums['unassigned'] ?? 0 ) - count( self::included_numbers( $account_id ) ) ), 'unit_price' => isset( $book['numbers'] ) ? round( $book['numbers']['price'], 2 ) : null ),
			'anomalies'                  => $anomalies,
			'price_changes'              => array_slice( $changes, 0, 50 ),
			'renewals'                   => $renewals,
			'savings'                    => self::savings( $account_id, $plans, $book ),
		);
	}

	/** Potential savings (estimates / unknown) and confirmed savings (offboarding reductions verified on an invoice). */
	public static function savings( $account_id, array $plans, array $book ) {
		$db        = AJCore_Telephony_Store::db();
		$rt        = AJCore_Telephony_Store::t( 'resources' );
		$potential = array();
		foreach ( $plans as $p ) {
			if ( $p['unused'] ) {
				$potential[] = array( 'type' => 'unused_license', 'label' => $p['unused'] . ' unused ' . $p['name'], 'qty' => $p['unused'], 'monthly' => null === $p['unit_price'] ? null : round( $p['unused'] * $p['unit_price'], 2 ), 'state' => null === $p['unit_price'] ? 'unknown' : 'estimate' );
			}
		}
		$idle = (array) $db->get_results( $db->prepare( "SELECT id, number, hold, data FROM `{$rt}` WHERE account_id = %d AND kind = 'number' AND status <> 'assigned' AND removed_at IS NULL", $account_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $idle ) {
			$held  = count( array_filter( $idle, static function ( $n ) {
				return '' !== $n['hold'];
			} ) );
			$price = isset( $book['numbers'] ) ? $book['numbers']['price'] : null;
			$potential[] = array( 'type' => 'idle_numbers', 'label' => count( $idle ) . ' unassigned number(s)' . ( $held ? " ({$held} held on purpose)" : '' ), 'qty' => count( $idle ), 'monthly' => null === $price ? null : round( count( $idle ) * $price, 2 ), 'state' => null === $price ? 'unknown' : 'estimate', 'note' => 'Numbers included with a calling plan may cost nothing; check the invoice.' );
		}
		$inactive = (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$rt}` WHERE account_id = %d AND kind = 'user' AND removed_at IS NULL AND status NOT IN ('activate','active','') AND data LIKE %s", $account_id, '%calling_plans%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $inactive ) {
			$potential[] = array( 'type' => 'inactive_users', 'label' => $inactive . ' inactive phone user(s) still holding a calling plan', 'qty' => $inactive, 'monthly' => null, 'state' => 'unknown' );
		}
		$devices = (int) $db->get_var( $db->prepare( "SELECT COUNT(*) FROM `{$rt}` WHERE account_id = %d AND kind = 'device' AND removed_at IS NULL AND parent_ref = ''", $account_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $devices ) {
			$potential[] = array( 'type' => 'unassigned_devices', 'label' => $devices . ' unassigned device(s); check for rental charges', 'qty' => $devices, 'monthly' => null, 'state' => 'unknown' );
		}
		$at        = AJCore_Telephony_Store::t( 'offboard_actions' );
		$confirmed = (float) $db->get_var( "SELECT COALESCE(SUM(monthly_amount),0) FROM `{$at}` WHERE reduces_bill = 1 AND status = 'done' AND verified_doc_id IS NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$pending   = (float) $db->get_var( "SELECT COALESCE(SUM(monthly_amount),0) FROM `{$at}` WHERE reduces_bill = 1 AND enabled = 1 AND verified_doc_id IS NULL AND status IN ('pending','manual_pending','done')" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$pending_n = (int) $db->get_var( "SELECT COUNT(*) FROM `{$at}` WHERE reduces_bill = 1 AND enabled = 1 AND verified_doc_id IS NULL AND status IN ('pending','manual_pending','done')" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array(
			'potential'               => $potential,
			'potential_monthly_known' => round( array_sum( array_map( static function ( $p ) {
				return (float) $p['monthly'];
			}, $potential ) ), 2 ),
			'confirmed_monthly'       => round( $confirmed, 2 ),
			'pending_monthly'         => round( $pending, 2 ),
			'pending_count'           => $pending_n,
		);
	}
}
