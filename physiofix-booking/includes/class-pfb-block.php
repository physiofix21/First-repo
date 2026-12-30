<?php
/**
 * Black list: people who may not book online after missed visits.
 *
 * - The team marks a missed visit with "Не дойде" on the day page (option pfb_noshow).
 * - After N missed visits in the last 12 months (setting "noshow", 0 = never by itself)
 *   the person is blocked; the team can also add someone by hand.
 * - Blocked people see a polite message in the form and are asked to call
 *   (the next visit is booked by phone, with a deposit).
 * - Unblocking starts the count again: only visits missed after that count.
 *
 * A person is matched by phone (any way it is written) and by email.
 */
defined( 'ABSPATH' ) || defined( 'PFB_TESTING' ) || exit;

class PFB_Block {

	const LIST_OPT  = 'pfb_block';
	const SHOW_OPT  = 'pfb_noshow';
	const CLEAR_OPT = 'pfb_block_clear';
	const YEAR      = 365 * 86400;

	/** Saved values; tests set these to skip the database. */
	public static $mem = null;

	private static function get( $opt ) {
		if ( is_array( self::$mem ) ) {
			return self::$mem[ $opt ] ?? array();
		}
		$v = get_option( $opt );
		return is_array( $v ) ? $v : array();
	}

	private static function put( $opt, array $v ) {
		if ( is_array( self::$mem ) ) {
			self::$mem[ $opt ] = $v;
			return;
		}
		update_option( $opt, $v, false );
	}

	/** Keys a person is known by: "+3598…" and "e:mail@…". */
	public static function keys( $phone, $email ) {
		$out = array();
		$p   = PFB_Booking::phone( $phone );
		if ( $p ) {
			$out[] = $p;
		}
		$e = strtolower( trim( (string) $email ) );
		if ( $e && filter_var( $e, FILTER_VALIDATE_EMAIL ) ) {
			$out[] = 'e:' . $e;
		}
		return $out;
	}

	/** key => [ n name, p phone, e email, t when, why auto|manual, c missed visits ]. */
	public static function all() {
		$l = self::get( self::LIST_OPT );
		uasort( $l, function ( $a, $b ) {
			return ( $b['t'] ?? 0 ) <=> ( $a['t'] ?? 0 );
		} );
		return $l;
	}

	/** The list row for this phone/email, or null. */
	public static function hit( $phone, $email ) {
		$l = self::get( self::LIST_OPT );
		foreach ( self::keys( $phone, $email ) as $k ) {
			if ( isset( $l[ $k ] ) ) {
				return $l[ $k ];
			}
		}
		return null;
	}

	/** event id => [ p, e, n, s start, m marked ]. */
	public static function missed() {
		return self::get( self::SHOW_OPT );
	}

	/** Missed visits of this person that count: last 12 months, after the last unblock. */
	public static function count( $phone, $email, $now = null ) {
		$now   = $now ?: time();
		$keys  = self::keys( $phone, $email );
		$clear = self::get( self::CLEAR_OPT );
		$since = $now - self::YEAR;
		foreach ( $keys as $k ) {
			$since = max( $since, (int) ( $clear[ $k ] ?? 0 ) );
		}
		$n = 0;
		foreach ( self::missed() as $m ) {
			if ( ( $m['m'] ?? 0 ) > $since && array_intersect( $keys, self::keys( $m['p'] ?? '', $m['e'] ?? '' ) ) ) {
				$n++;
			}
		}
		return $n;
	}

	/**
	 * Marks (or unmarks) a visit as missed. Returns the person's count and whether they are blocked now.
	 */
	public static function mark( $id, $phone, $email, $name, $start, $on, $limit, $now = null ) {
		$now  = $now ?: time();
		$list = self::get( self::SHOW_OPT );
		if ( $on ) {
			$list[ $id ] = array( 'p' => PFB_Booking::phone( $phone ), 'e' => strtolower( (string) $email ), 'n' => (string) $name, 's' => (int) $start, 'm' => $now );
		} else {
			unset( $list[ $id ] );
		}
		$list = array_filter( $list, function ( $m ) use ( $now ) {
			return ( $m['m'] ?? 0 ) > $now - self::YEAR;
		} );
		self::put( self::SHOW_OPT, $list );
		$c = self::count( $phone, $email, $now );
		if ( $on && $limit > 0 && $c >= $limit && ! self::hit( $phone, $email ) ) {
			// One visit may have only the phone, another only the email: block by both.
			$keys = self::keys( $phone, $email );
			foreach ( $list as $m ) {
				if ( array_intersect( $keys, self::keys( $m['p'] ?? '', $m['e'] ?? '' ) ) ) {
					$phone = PFB_Booking::phone( $phone ) ? $phone : ( $m['p'] ?? '' );
					$email = $email ? $email : ( $m['e'] ?? '' );
				}
			}
			self::add( $phone, $email, $name, 'auto', $c, $now );
		}
		return array( 'count' => $c, 'blocked' => (bool) self::hit( $phone, $email ) );
	}

	public static function add( $phone, $email, $name, $why = 'manual', $c = 0, $now = null ) {
		$keys = self::keys( $phone, $email );
		if ( ! $keys ) {
			return false;
		}
		$l   = self::get( self::LIST_OPT );
		$row = array( 'n' => trim( (string) $name ), 'p' => PFB_Booking::phone( $phone ), 'e' => strtolower( trim( (string) $email ) ), 't' => $now ?: time(), 'why' => $why, 'c' => (int) $c );
		foreach ( $keys as $k ) {
			$l[ $k ] = $row;
		}
		self::put( self::LIST_OPT, $l );
		return true;
	}

	/** Takes the person off the list (all their keys) and starts their count again. */
	public static function remove( $key, $now = null ) {
		$l   = self::get( self::LIST_OPT );
		$row = $l[ $key ] ?? null;
		$ks  = $row ? array_merge( array( $key ), self::keys( $row['p'] ?? '', $row['e'] ?? '' ) ) : array( $key );
		$cl  = self::get( self::CLEAR_OPT );
		foreach ( array_unique( $ks ) as $k ) {
			unset( $l[ $k ] );
			$cl[ $k ] = $now ?: time();
		}
		self::put( self::LIST_OPT, $l );
		self::put( self::CLEAR_OPT, $cl );
	}

	/** One row per person (a person with phone and email is stored under both keys). */
	public static function people() {
		$out  = array();
		$seen = array();
		foreach ( self::all() as $k => $r ) {
			$id = ( $r['p'] ?? '' ) . '|' . ( $r['e'] ?? '' ) . '|' . ( $r['t'] ?? 0 );
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[ $k ]   = $r;
		}
		return $out;
	}
}
