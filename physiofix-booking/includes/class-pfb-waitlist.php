<?php
/**
 * Waiting list: people who want a time that is not free yet.
 *
 * Every 10 minutes the free times are checked; when a time that fits someone
 * becomes free, they get an email with a link to it and the reception gets an
 * email and a row in "Записвания → Списък за изчакване".
 *
 * The first part (matching) is pure logic, tested in tests/run.php.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Waitlist {

	const TYPE  = 'pfb_wait';
	const META  = '_pfb_wait';
	const CRON  = 'pfb_wait_check';
	const PARTS = array(
		'am'  => 'сутрин (до 12:00)',
		'pm'  => 'следобед (12:00–16:00)',
		'eve' => 'вечер (след 16:00)',
	);

	/* ---------- matching (pure) ---------- */

	/** Does "H:i" fall in one of the parts of the day? No parts = any time. */
	public static function fits( $time, array $parts ) {
		if ( ! $parts ) {
			return true;
		}
		$part = $time < '12:00' ? 'am' : ( $time < '16:00' ? 'pm' : 'eve' );
		return in_array( $part, $parts, true );
	}

	/**
	 * Free times that suit one entry, soonest first, as "staff|Y-m-d|H:i".
	 *
	 * @param array        $e     entry: staff ('any' or id), until (Y-m-d), parts, before (unix time of a booked time, or 0)
	 * @param array        $slots staff id => date => [ "H:i", … ] for the entry's service
	 * @param DateTimeZone $tz    clinic time zone
	 */
	public static function candidates( array $e, array $slots, DateTimeZone $tz ) {
		$out = array();
		foreach ( $slots as $staff => $dates ) {
			if ( 'any' !== $e['staff'] && (string) $staff !== $e['staff'] ) {
				continue;
			}
			foreach ( $dates as $date => $times ) {
				if ( $date > $e['until'] ) {
					continue;
				}
				foreach ( $times as $t ) {
					if ( ! self::fits( $t, $e['parts'] ) ) {
						continue;
					}
					if ( ! empty( $e['before'] ) ) {
						$at = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $t, $tz );
						if ( ! $at || $at->getTimestamp() >= $e['before'] ) {
							continue;
						}
					}
					$out[] = $staff . '|' . $date . '|' . $t;
				}
			}
		}
		usort( $out, function ( $a, $b ) {
			return strcmp( substr( $a, strpos( $a, '|' ) ), substr( $b, strpos( $b, '|' ) ) ) ?: strcmp( $a, $b );
		} );
		return $out;
	}

	/** Times that are free now but were not when we last looked: the ones that just opened. */
	public static function opened( array $now, array $seen ) {
		return array_values( array_diff( $now, $seen ) );
	}

	/** "staff|date|time" → [ staff, date, time ]. */
	public static function split( $key ) {
		return explode( '|', $key, 3 );
	}

	/* ---------- storage (WordPress) ---------- */

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'every_10_min' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	public static function register() {
		register_post_type( self::TYPE, array( 'public' => false, 'show_ui' => false, 'rewrite' => false, 'query_var' => false, 'supports' => array( 'title' ) ) );
	}

	public static function every_10_min( $s ) {
		$s['pfb_10min'] = array( 'interval' => 600, 'display' => 'Every 10 minutes' );
		return $s;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 60, 'pfb_10min', self::CRON );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
	}

	/** Adds a person. $e: name, phone, email, svc, staff, until, parts, before. Returns the post id. */
	public static function add( array $e, array $seen ) {
		$e += array( 'email' => '', 'parts' => array(), 'before' => 0 );
		$e['seen']    = $seen;
		$e['hits']    = array();
		$e['status']  = 'wait';
		$e['key']     = wp_generate_password( 20, false );
		$e['created'] = time();
		$id           = wp_insert_post( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'post_title' => $e['name'] ), true );
		if ( is_wp_error( $id ) ) {
			return 0;
		}
		update_post_meta( $id, self::META, $e );
		return $id;
	}

	/** @return array id => entry */
	public static function all( $status = null ) {
		$ids = get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'numberposts' => 500, 'fields' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ) );
		$out = array();
		foreach ( $ids as $id ) {
			$e = get_post_meta( $id, self::META, true );
			if ( is_array( $e ) && ( null === $status || $e['status'] === $status ) ) {
				$out[ $id ] = $e;
			}
		}
		return $out;
	}

	public static function save( $id, array $e ) {
		update_post_meta( $id, self::META, $e );
	}

	public static function close( $id, $status = 'done' ) {
		$e = get_post_meta( $id, self::META, true );
		if ( is_array( $e ) ) {
			$e['status'] = $status;
			$e['closed'] = time();
			self::save( $id, $e );
		}
	}

	/** Someone booked: they are no longer waiting for that service (unless they wait to move an existing time). */
	public static function booked( $phone, $svc ) {
		foreach ( self::all( 'wait' ) as $id => $e ) {
			if ( $e['phone'] === $phone && $e['svc'] === $svc && empty( $e['before'] ) ) {
				self::close( $id, 'booked' );
			}
		}
	}

	/**
	 * The check that runs every 10 minutes.
	 *
	 * @param callable $slots_for function( service id ) => staff => date => times, fresh from Google
	 */
	public static function run( callable $slots_for, $page, $notify ) {
		$tz    = new DateTimeZone( PFB_Config::TZ );
		$today = ( new DateTimeImmutable( 'now', $tz ) )->format( 'Y-m-d' );
		$cache = array();
		$found = 0;
		foreach ( self::all() as $id => $e ) {
			if ( 'wait' !== $e['status'] ) {
				// Personal data is kept only as long as it is useful.
				if ( ( $e['closed'] ?? $e['created'] ) < time() - 30 * DAY_IN_SECONDS ) {
					wp_delete_post( $id, true );
				}
				continue;
			}
			if ( $e['until'] < $today || ( ! empty( $e['before'] ) && $e['before'] < time() ) ) {
				self::close( $id, 'expired' );
				continue;
			}
			$svc = PFB_Config::service( $e['svc'] );
			if ( ! $svc ) {
				continue;
			}
			if ( ! isset( $cache[ $e['svc'] ] ) ) {
				$cache[ $e['svc'] ] = call_user_func( $slots_for, $e['svc'] );
			}
			$now  = self::candidates( $e, $cache[ $e['svc'] ], $tz );
			$new  = self::opened( $now, $e['seen'] );
			// Remember only what is free now: a time that someone takes and then cancels again is news again.
			$e['seen'] = $now;
			if ( $new ) {
				$found++;
				foreach ( $new as $k ) {
					$e['hits'][] = array( $k, time() );
				}
				$e['hits'] = array_slice( $e['hits'], -20 );
				self::tell( $e, $svc, array_slice( $new, 0, 3 ), $page, $notify, $id );
			}
			self::save( $id, $e );
		}
		return $found;
	}

	/** Link that opens the booking form on this time. */
	public static function link( $page, $svc, $key ) {
		list( $staff, $date, $time ) = self::split( $key );
		return $page ? $page . '#pfb=' . rawurlencode( $svc ) . '.' . rawurlencode( $staff ) . '.' . $date . '.' . str_replace( ':', '', $time ) : '';
	}

	public static function label( $key ) {
		list( $staff, $date, $time ) = self::split( $key );
		$p  = PFB_Config::person( $staff );
		$ts = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $time, new DateTimeZone( PFB_Config::TZ ) )->getTimestamp();
		return PFB_Booking::bg_date( $ts ) . ', ' . $time . ' ч. при ' . ( $p ? $p['n'] : $staff );
	}

	private static function tell( array $e, array $svc, array $keys, $page, $notify, $id ) {
		$name = function () { return 'PhysioFix'; };
		add_filter( 'wp_mail_from_name', $name );
		$list = implode( "\n", array_map( array( __CLASS__, 'label' ), $keys ) );
		if ( $e['email'] ) {
			$lines = array();
			$btn   = array();
			foreach ( $keys as $k ) {
				$lines[] = self::label( $k ) . ( $page ? "\n" . ( $btn[ self::link( $page, $svc['id'], $k ) ] = self::link( $page, $svc['id'], $k ) ) : '' );
			}
			$stop = add_query_arg( array( 'id' => $id, 'k' => $e['key'] ), rest_url( 'pfb/v1/wait-stop' ) );
			$body = 'Здравейте, ' . $e['name'] . "!\n\nОсвободи се час за " . $svc['n'] . ":\n\n" . implode( "\n\n", $lines )
				. "\n\nЧасът е за първия, който го запише. Ако не ви е удобен, ще ви пишем пак, ако се освободи друг."
				. ( ! empty( $e['before'] ) ? "\nАко запишете по-ранния час, обадете ни се, за да освободим стария: 0884 025 333." : '' )
				. "\n\nНе искате повече известия: " . $stop . "\n\nБъдете здрави!\nЕкипът на PhysioFix";
			$btn = array_map( function () { return array( 'Запазете този час', 'go' ); }, $btn );
			$btn[ $stop ] = array( 'спрете ги тук', 'link' );
			PFB_Mail::send( $e['email'], 'Освободи се час за ' . $svc['n'] . ' в PhysioFix', $body, $notify ? array( 'Reply-To: PhysioFix <' . $notify . '>' ) : array(), $btn );
		}
		if ( $notify ) {
			$body = 'От списъка за изчакване: ' . $e['name'] . ', ' . $e['phone'] . ( $e['email'] ? ', ' . $e['email'] : '' )
				. "\nУслуга: " . $svc['n'] . ( ! empty( $e['before'] ) ? "\nВече има час: " . PFB_Booking::bg_date( $e['before'] ) . ' – иска по-ранен.' : '' )
				. "\n\nОсвободи се:\n" . $list
				. "\n\n" . ( $e['email'] ? 'Клиентът получи имейл с линк.' : 'Клиентът няма имейл – пишете му във Viber.' )
				. "\nСписък: " . admin_url( 'admin.php?page=pfb-wait' );
			wp_mail( $notify, 'Освободи се час за ' . $e['name'] . ' (списък за изчакване)', $body );
		}
		remove_filter( 'wp_mail_from_name', $name );
	}
}
