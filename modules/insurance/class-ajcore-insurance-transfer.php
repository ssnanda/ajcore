<?php
/**
 * Insurance → import / export of policies as rows (AJOps turns them into CSV and back). One row = one term.
 *
 * Columns (COLS): id, group, policy_type, policy_no, carrier, named_insured, property, property_key, party_key, party_name,
 * effective_date, expiry_date, premium, liability_limit, dwelling_limit, deductible, interested_party, notes.
 *
 * Import maps each row onto what is on file, in this order:
 *   1. id of a policy on file: that policy.
 *   2. Same policy number (no_key) and end date: that term. A term on file with that number and no end date: filled in.
 *   3. Same number, other dates: a new term on the same row (place, tenant / owner and company of the latest term).
 *   4. Otherwise a new policy: the property is matched by key, then by address (AJCore-RA ajcore_insurance_match, then the
 *      street of each Rentec building), the group and owner come from the building. No match: an extra row of its own.
 * A blank cell never erases what is on file. preview() says what each row would do; apply() does it for the rows picked.
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_Transfer {

	const COLS = array( 'id', 'group', 'policy_type', 'policy_no', 'carrier', 'named_insured', 'property', 'property_key', 'party_key', 'party_name', 'effective_date', 'expiry_date', 'premium', 'liability_limit', 'dwelling_limit', 'deductible', 'interested_party', 'notes' );
	const MAX  = 2000;

	/** Fields compared and written on an update (blank in the row = keep). */
	const FIELDS = array( 'policy_type', 'policy_no', 'carrier', 'named_insured', 'effective_date', 'expiry_date', 'premium', 'liability_limit', 'dwelling_limit', 'deductible', 'interested_party' );

	/** Every live policy as rows, latest end first. */
	public static function export() {
		$out = array();
		foreach ( AJCore_Insurance_Store::policies() as $p ) {
			$out[] = array(
				'id'               => (int) $p['id'],
				'group'            => (string) $p['grp'],
				'policy_type'      => (string) $p['policy_type'],
				'policy_no'        => (string) $p['policy_no'],
				'carrier'          => (string) $p['carrier'],
				'named_insured'    => (string) $p['named_insured'],
				'property'         => (string) $p['property_label'],
				'property_key'     => (string) $p['property_key'],
				'party_key'        => (string) $p['party_key'],
				'party_name'       => (string) $p['party_name'],
				'effective_date'   => (string) $p['effective_date'],
				'expiry_date'      => (string) $p['expiry_date'],
				'premium'          => $p['premium'],
				'liability_limit'  => $p['liability_limit'],
				'dwelling_limit'   => $p['dwelling_limit'],
				'deductible'       => $p['deductible'],
				'interested_party' => $p['interested_party'] ? 'yes' : '',
				'notes'            => (string) $p['notes'],
				'status'           => (string) $p['status'],
			);
		}
		return array( 'cols' => self::COLS, 'rows' => $out );
	}

	// ── cleaning ────────────────────────────────────────────────────────────────

	private static function date( $v ) {
		$v = trim( (string) $v );
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $v, $m ) ) {
			list( , $y, $mo, $d ) = $m;
		} elseif ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})$/', $v, $m ) ) {
			list( , $mo, $d, $y ) = $m;
			$y = strlen( $y ) === 2 ? '20' . $y : $y;
		} else {
			return '';
		}
		return checkdate( (int) $mo, (int) $d, (int) $y ) ? sprintf( '%04d-%02d-%02d', $y, $mo, $d ) : '';
	}

	private static function money( $v ) {
		$v = preg_replace( '/[^0-9.]/', '', (string) $v );
		return '' === $v || ! is_numeric( $v ) ? null : round( (float) $v, 2 );
	}

	/** A policy type key from its key, its label or a common name ("Dwelling Fire", "Businessowners Policy"). */
	private static function type( $v ) {
		$v = strtolower( trim( (string) $v ) );
		if ( '' === $v ) {
			return '';
		}
		if ( isset( AJCore_Insurance_Store::TYPES[ $v ] ) ) {
			return $v;
		}
		foreach ( AJCore_Insurance_Store::TYPES as $k => $label ) {
			if ( strtolower( $label ) === $v ) {
				return $k;
			}
		}
		$words = array( 'renter' => 'renters', 'ho4' => 'renters', 'condo' => 'condo', 'ho6' => 'condo', 'dwelling' => 'landlord', 'landlord' => 'landlord', 'fire' => 'landlord', 'homeowner' => 'homeowners', 'ho3' => 'homeowners', 'business' => 'commercial', 'bop' => 'commercial', 'liability' => 'commercial', 'commercial property' => 'property', 'workers' => 'workers_comp', 'auto' => 'auto', 'umbrella' => 'umbrella' );
		foreach ( $words as $w => $k ) {
			if ( false !== strpos( $v, $w ) ) {
				return $k;
			}
		}
		return 'other';
	}

	/** One row as the fields it gives ('' / null = not given). */
	private static function clean( array $r ) {
		$s = static function ( $k, $max = 255 ) use ( $r ) {
			return mb_substr( trim( sanitize_text_field( is_scalar( $r[ $k ] ?? '' ) ? (string) ( $r[ $k ] ?? '' ) : '' ) ), 0, $max );
		};
		$ip  = strtolower( $s( 'interested_party' ) );
		$grp = strtolower( $s( 'group' ) );
		return array(
			'id'               => (int) ( $r['id'] ?? 0 ),
			'group'            => in_array( $grp, AJCore_Insurance_Store::GROUPS, true ) ? $grp : '',
			'policy_type'      => self::type( $s( 'policy_type' ) ),
			'policy_no'        => $s( 'policy_no', 64 ),
			'carrier'          => $s( 'carrier', 128 ),
			'named_insured'    => $s( 'named_insured', 191 ),
			'property'         => $s( 'property' ),
			'property_key'     => preg_match( '/^[\w:-]{1,64}$/', $s( 'property_key' ) ) ? $s( 'property_key' ) : '',
			'party_key'        => preg_match( '/^[\w:-]{1,64}$/', $s( 'party_key' ) ) ? $s( 'party_key' ) : '',
			'party_name'       => $s( 'party_name', 191 ),
			'effective_date'   => self::date( $r['effective_date'] ?? '' ),
			'expiry_date'      => self::date( $r['expiry_date'] ?? '' ),
			'premium'          => self::money( $r['premium'] ?? '' ),
			'liability_limit'  => self::money( $r['liability_limit'] ?? '' ),
			'dwelling_limit'   => self::money( $r['dwelling_limit'] ?? '' ),
			'deductible'       => self::money( $r['deductible'] ?? '' ),
			'interested_party' => '' === $ip ? null : in_array( $ip, array( 'yes', 'y', '1', 'true', 'x' ), true ),
			'notes'            => mb_substr( trim( sanitize_textarea_field( is_scalar( $r['notes'] ?? '' ) ? (string) ( $r['notes'] ?? '' ) : '' ) ), 0, 2000 ),
		);
	}

	// ── matching ────────────────────────────────────────────────────────────────

	private static function norm( $s ) {
		$s = strtolower( (string) $s );
		$s = preg_replace( '/\b(drive)\b/', 'dr', $s );
		$s = preg_replace( '/\b(road)\b/', 'rd', $s );
		$s = preg_replace( '/\b(lane)\b/', 'ln', $s );
		$s = preg_replace( '/\b(court)\b/', 'ct', $s );
		$s = preg_replace( '/\b(street)\b/', 'st', $s );
		$s = preg_replace( '/\b(avenue)\b/', 'ave', $s );
		$s = preg_replace( '/\b(parkway)\b/', 'pkwy', $s );
		$s = preg_replace( '/\b(place)\b/', 'pl', $s );
		$s = preg_replace( '/\b(north)\b/', 'n', $s );
		$s = preg_replace( '/\b(apartment|apt|unit|suite|ste)\b/', '', $s );
		return trim( preg_replace( '/[^a-z0-9]+/', ' ', $s ) );
	}

	/** Street part of a label ("6908 Castello Ln, Charlotte · Unit 2" → "6908 castello ln"). */
	private static function street( $label ) {
		return self::norm( preg_split( '/,| · /', (string) $label )[0] ?? '' );
	}

	/**
	 * Street number, unit and street name, without suffix words: "127 Orchard Trace Ln Apt 7", "127-7 Orchard Trace Ln" and
	 * "127 Orchard Trace Lane #7" all give "127|7|orchard trace". '' = no street number.
	 */
	private static function canon( $label ) {
		$s = strtolower( trim( preg_split( '/,| · /', (string) $label )[0] ?? '' ) );
		if ( ! preg_match( '/^(\d+)(?:-([a-z0-9]+))?\s+(.+)$/', $s, $m ) ) {
			return '';
		}
		$unit = (string) $m[2];
		$rest = $m[3];
		if ( preg_match( '/\s*(?:\b(?:apt|apartment|unit|suite|ste|bldg)\b\.?\s*#?|#)\s*([a-z0-9]+)\s*$/', $rest, $u ) ) {
			$unit = '' !== $unit ? $unit : $u[1];
			$rest = substr( $rest, 0, -strlen( $u[0] ) );
		}
		$words = array_filter( explode( ' ', self::norm( $rest ) ), static function ( $w ) {
			return ! in_array( $w, array( 'dr', 'ln', 'rd', 'ct', 'st', 'ave', 'pkwy', 'pl', 'way', 'blvd', 'cir', 'trl', 'ter', 'hwy', 'loop', 'n', 's', 'e', 'w' ), true );
		} );
		return $m[1] . '|' . ltrim( $unit, '0' ) . '|' . implode( ' ', $words );
	}

	/** Where a new policy goes: grp, party_key, party_name, property_key, property_label, matched (tenant | property | ''). */
	private static function place( array $c ) {
		$ix   = AJCore_Insurance_Mail::index();
		$type = $c['policy_type'];
		$out  = array( 'grp' => '', 'party_key' => $c['party_key'], 'party_name' => $c['party_name'], 'property_key' => $c['property_key'], 'property_label' => $c['property'], 'matched' => '' );
		$bld  = null;
		$ten  = null;
		$pid  = '';
		if ( '' !== $c['property_key'] ) {
			foreach ( AJCore_Insurance_Store::parties()['properties'] as $b ) {
				if ( (string) $b['key'] === $c['property_key'] ) {
					$bld = $b;
				}
			}
		}
		if ( ! $bld && '' !== $c['property'] ) {
			$hit = (array) apply_filters( 'ajcore_insurance_match', array(), array( 'name' => 'renters' === $type ? $c['named_insured'] : '', 'address' => $c['property'], 'email' => '' ) );
			$pid = (string) ( $hit['property_id'] ?? '' );
			$rid = (string) ( $hit['renter_id'] ?? '' );
			$bld = '' !== $pid ? ( $ix['building'][ $pid ] ?? null ) : null;
			$ten = 'renters' === $type && '' !== $rid ? ( $ix['renter'][ $rid ] ?? null ) : null;
			if ( ! $bld ) { // the street of a Rentec building, only when one building has it
				$want = self::street( $c['property'] );
				$same = array_values( array_filter( AJCore_Insurance_Store::parties()['properties'], static function ( $b ) use ( $want ) {
					return '' !== $want && self::street( $b['label'] ) === $want;
				} ) );
				if ( ! $same ) { // "9329 Old Concord Rd Apt K": the building whose street the address starts with
					$same = array_values( array_filter( AJCore_Insurance_Store::parties()['properties'], static function ( $b ) use ( $want ) {
						$st = self::street( $b['label'] );
						return '' !== $st && 0 === strpos( $want . ' ', $st . ' ' );
					} ) );
				}
				if ( ! $same ) { // street number, unit and name alike: "127 Orchard Trace Ln Apt 7" = "127-7 Orchard Trace Ln"
					$key  = self::canon( $c['property'] );
					$same = '' === $key ? array() : array_values( array_filter( AJCore_Insurance_Store::parties()['properties'], static function ( $b ) use ( $key ) {
						return self::canon( $b['label'] ) === $key;
					} ) );
				}
				$bld  = 1 === count( $same ) ? $same[0] : null;
			}
		}
		if ( $ten ) {
			return array( 'grp' => 'renters', 'party_key' => (string) $ten['key'], 'party_name' => (string) $ten['name'], 'property_key' => (string) $ten['property_key'], 'property_label' => (string) $ten['property_label'], 'matched' => 'tenant' );
		}
		if ( $bld && ! in_array( $type, array( 'auto', 'workers_comp', 'umbrella', 'renters' ), true ) ) {
			$ok   = (string) ( $bld['owner_key'] ?? '' );
			$us   = 'ours' === $c['group'] || in_array( $ok, $ix['ours'], true );
			$unit = self::unit_of( $pid, $bld, $c['property'] ); // a unit insured on its own: its own row on Properties
			return array( 'grp' => $us ? 'ours' : 'owners', 'party_key' => $us ? '' : $ok, 'party_name' => $us ? '' : (string) ( $ix['owner'][ $ok ]['name'] ?? '' ),
				'property_key' => $unit ? (string) $unit['key'] : (string) $bld['key'], 'property_label' => $unit ? (string) $unit['label'] : (string) $bld['label'], 'matched' => 'property' );
		}
		$out['grp'] = '' !== $c['group'] ? $c['group'] : ( 'renters' === $type ? 'renters' : 'ours' );
		return $out;
	}

	/**
	 * The unit of $bld an address names ("314 Ardale Dr 2i" → "314 Ardale Dr., High Point · Unit 2I"): the Rentec unit the
	 * address matched, else the one unit whose name is what follows the building's street. null = the building itself.
	 */
	private static function unit_of( $pid, array $bld, $address ) {
		$ix    = AJCore_Insurance_Mail::index();
		$units = array_filter( $ix['place'], static function ( $pl ) use ( $bld ) {
			return (string) $pl['building'] === (string) $bld['key'] && (string) $pl['key'] !== (string) $bld['key'];
		} );
		if ( ! $units ) {
			return null;
		}
		$hit = '' !== (string) $pid ? ( $ix['place'][ (string) $pid ] ?? null ) : null;
		if ( $hit && isset( $units[ (string) $pid ] ) ) {
			return $hit;
		}
		$want = self::norm( $address );
		$st   = self::street( $bld['label'] );
		$rest = 0 === strpos( $want . ' ', $st . ' ' ) ? trim( substr( $want, strlen( $st ) ) ) : '';
		if ( '' === $rest ) {
			return null;
		}
		$same = array_values( array_filter( $units, static function ( $pl ) use ( $rest ) {
			$name = preg_split( '/ · Unit /i', (string) $pl['label'] )[1] ?? '';
			return '' !== $name && self::norm( $name ) === $rest;
		} ) );
		return 1 === count( $same ) ? $same[0] : null;
	}

	/** Policies on file by number: no_key => list, latest end first. */
	private static function by_no( array $policies ) {
		$out = array();
		foreach ( $policies as $p ) {
			$k = AJCore_Insurance_Mail::no_key( $p['policy_no'] );
			if ( '' !== $k ) {
				$out[ $k ][] = $p;
			}
		}
		return $out;
	}

	/** What changes on $cur: only fields the row gives and that differ. */
	private static function changes( array $c, array $cur ) {
		$set = array();
		foreach ( self::FIELDS as $f ) {
			$v = $c[ $f ];
			if ( null === $v || '' === $v ) {
				continue;
			}
			$now = $cur[ $f ];
			$same = in_array( $f, array( 'premium', 'liability_limit', 'dwelling_limit', 'deductible' ), true )
				? null !== $now && abs( (float) $now - (float) $v ) < 0.005
				: ( 'interested_party' === $f ? (bool) $now === (bool) $v : (string) $now === (string) $v );
			if ( ! $same ) {
				$set[ $f ] = $v;
			}
		}
		if ( '' !== $c['notes'] && '' === trim( (string) ( $cur['notes'] ?? '' ) ) ) {
			$set['notes'] = $c['notes'];
		}
		return $set;
	}

	/**
	 * What one row does against $policies (all on file plus what earlier rows of this file made):
	 * action update | term | create | same | error, policy_id, set (fields), where (label), matched, why.
	 */
	private static function plan( array $c, array $policies, array $by_id, array $by_no ) {
		$k = AJCore_Insurance_Mail::no_key( $c['policy_no'] );
		if ( ! $c['id'] && '' === $k && '' === $c['property'] && '' === $c['property_key'] ) {
			return array( 'action' => 'error', 'why' => 'Needs a policy # or a property.' );
		}
		$cur = $c['id'] ? ( $by_id[ $c['id'] ] ?? null ) : null;
		if ( $c['id'] && ! $cur ) {
			return array( 'action' => 'error', 'why' => 'No policy #' . $c['id'] . ' on file.' );
		}
		$terms = '' !== $k ? ( $by_no[ $k ] ?? array() ) : array();
		if ( ! $cur && $terms ) {
			foreach ( $terms as $t ) {
				if ( '' !== $c['expiry_date'] && (string) $t['expiry_date'] === $c['expiry_date'] ) {
					$cur = $t;
					break;
				}
			}
			if ( ! $cur && '' === $c['expiry_date'] ) {
				$cur = $terms[0]; // no dates in the row: the latest term
			}
			if ( ! $cur ) {
				foreach ( $terms as $t ) {
					if ( '' === (string) $t['expiry_date'] && ( '' === (string) $t['effective_date'] || (string) $t['effective_date'] === $c['effective_date'] ) ) {
						$cur = $t; // a term on file without dates yet: this row fills it
						break;
					}
				}
			}
		}
		if ( $cur ) {
			$set = self::changes( $c, $cur );
			return array( 'action' => $set ? 'update' : 'same', 'policy_id' => (int) $cur['id'], 'set' => $set, 'where' => self::where( $cur ), 'matched' => 'policy' );
		}
		if ( $terms ) { // same number, another term: next to the latest one
			$last = $terms[0];
			$in   = array( 'grp' => $last['grp'], 'party_key' => $last['party_key'], 'party_name' => $last['party_name'], 'property_key' => $last['property_key'], 'property_label' => $last['property_label'] );
			foreach ( array( 'carrier', 'policy_type', 'named_insured' ) as $f ) {
				$in[ $f ] = '' !== (string) $c[ $f ] ? $c[ $f ] : (string) $last[ $f ];
			}
			return array( 'action' => 'term', 'policy_id' => 0, 'set' => self::row_in( $c, $in ), 'where' => self::where( $last ), 'matched' => 'policy' );
		}
		$at = self::place( $c );
		$in = array_intersect_key( $at, array_flip( array( 'grp', 'party_key', 'party_name', 'property_key', 'property_label' ) ) );
		return array( 'action' => 'create', 'policy_id' => 0, 'set' => self::row_in( $c, $in ), 'where' => self::where( $at ), 'matched' => $at['matched'],
			'why' => '' === $at['matched'] ? ( '' !== $c['property'] ? 'No Rentec property matched: an extra row of its own.' : 'No property: a company policy.' ) : '' );
	}

	/** Fields for save_policy() of a new policy: the place, then what the row gives. */
	private static function row_in( array $c, array $in ) {
		foreach ( self::FIELDS as $f ) {
			if ( null !== $c[ $f ] && '' !== $c[ $f ] ) {
				$in[ $f ] = $c[ $f ];
			}
		}
		if ( '' !== $c['notes'] ) {
			$in['notes'] = $c['notes'];
		}
		return $in;
	}

	private static function where( array $p ) {
		return trim( (string) ( $p['property_label'] ?? '' ) . ( '' !== (string) ( $p['party_name'] ?? '' ) ? ' · ' . $p['party_name'] : '' ), ' ·' );
	}

	/**
	 * $rows: list of column => value. $pick: row indexes to apply (null = only preview). Rows are planned in order, each
	 * against what the rows before it made, so two rows of one new policy become one policy and its second term.
	 * Returns rows[] (i, action, policy_id, where, matched, changes, why, error), counts.
	 */
	public static function run( array $rows, $pick = null ) {
		AJCore_Insurance_Store::ensure_schema();
		if ( count( $rows ) > self::MAX ) {
			return new WP_Error( 'ajcore_insurance_import', sprintf( 'At most %d rows at a time.', self::MAX ), array( 'status' => 400 ) );
		}
		$apply    = is_array( $pick );
		$pick     = $apply ? array_flip( array_map( 'intval', $pick ) ) : array();
		$policies = array();
		foreach ( AJCore_Insurance_Store::policies() as $p ) {
			$policies[ (int) $p['id'] ] = $p + array( 'notes' => '' );
		}
		$fake   = -1; // planned, not saved (preview): negative ids
		$out    = array();
		$counts = array();
		foreach ( array_values( $rows ) as $i => $raw ) {
			$c    = self::clean( is_array( $raw ) ? $raw : array() );
			$plan = self::plan( $c, $policies, $policies, self::by_no( array_values( $policies ) ) );
			$res  = array( 'i' => $i, 'action' => $plan['action'], 'policy_id' => (int) ( $plan['policy_id'] ?? 0 ), 'where' => (string) ( $plan['where'] ?? '' ), 'matched' => (string) ( $plan['matched'] ?? '' ), 'changes' => array_keys( (array) ( $plan['set'] ?? array() ) ), 'why' => (string) ( $plan['why'] ?? '' ), 'policy_no' => $c['policy_no'], 'expiry_date' => $c['expiry_date'] );
			$do   = in_array( $plan['action'], array( 'update', 'term', 'create' ), true );
			if ( $do && ( ! $apply || isset( $pick[ $i ] ) ) ) {
				$saved = null;
				if ( $apply ) {
					$in    = $plan['set'];
					if ( 'update' !== $plan['action'] ) {
						$in['source'] = 'import';
					}
					$saved = AJCore_Insurance_Store::save_policy( $in, 'update' === $plan['action'] ? $plan['policy_id'] : 0 );
					if ( is_wp_error( $saved ) ) {
						$res['error'] = $saved->get_error_message();
						$saved        = null;
					} else {
						$res['done']      = true;
						$res['policy_id'] = (int) $saved['id'];
						AJCore_Insurance_Store::log( 'import_' . $plan['action'], (int) $saved['id'], 0, $res['changes'] );
					}
				} else { // what it would be, so later rows of this file see it
					$base  = 'update' === $plan['action'] ? $policies[ $plan['policy_id'] ] : array( 'id' => $fake--, 'grp' => '', 'party_key' => '', 'party_name' => '', 'property_key' => '', 'property_label' => '', 'carrier' => '', 'policy_no' => '', 'policy_type' => '', 'named_insured' => '', 'effective_date' => '', 'expiry_date' => '', 'premium' => null, 'liability_limit' => null, 'dwelling_limit' => null, 'deductible' => null, 'interested_party' => false, 'notes' => '' );
					$saved = array_merge( $base, $plan['set'] );
				}
				if ( $saved ) {
					$policies[ (int) $saved['id'] ] = $saved + array( 'notes' => '' );
					uasort( $policies, static function ( $a, $b ) {
						return strcmp( (string) $b['expiry_date'], (string) $a['expiry_date'] );
					} );
				}
			}
			$counts[ $plan['action'] ] = ( $counts[ $plan['action'] ] ?? 0 ) + 1;
			$out[] = $res;
		}
		return array( 'rows' => $out, 'counts' => (object) $counts );
	}
}
