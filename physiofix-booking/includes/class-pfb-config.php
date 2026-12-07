<?php
/**
 * Services, team, working hours and days off.
 *
 * Everything here is edited in WordPress (Записвания → Услуги и екип) and stored in
 * the option "pfb_config". The values below are only the starting point used until
 * the first save. No private address (calendar IDs) lives in code.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Config {

	const TZ     = 'Europe/Sofia';
	const OPTION = 'pfb_config';

	/** @var array|null set in tests, or cached after the first read */
	private static $cfg = null;

	public static function set( $cfg ) {
		self::$cfg = null === $cfg ? null : self::sanitize( $cfg );
	}

	public static function get() {
		if ( null === self::$cfg ) {
			$saved     = function_exists( 'get_option' ) ? get_option( self::OPTION ) : null;
			self::$cfg = is_array( $saved ) ? self::sanitize( $saved ) : self::defaults();
		}
		return self::$cfg;
	}

	/* ---------- the clinic as it is today ---------- */

	public static function defaults() {
		$clinic = array(
			'0' => '10:00-19:00',
			'1' => '08:00-20:00',
			'2' => '08:00-20:00',
			'3' => '08:00-20:00',
			'4' => '08:00-20:00',
			'5' => '08:00-20:00',
			'6' => '09:00-19:00',
		);
		$svc = array(
			array( 'reh', 'Рехабилитация и кинезитерапия', 'Рехабилитация с преглед и лечение', 60, 40 ),
			array( 'kon', 'Рехабилитация и кинезитерапия', 'Консултация', 30, 30 ),
			array( 'kl', 'Масажи', 'Класически масаж', 60, 40 ),
			array( 'lech', 'Масажи', 'Лечебен масаж на гръб', 60, 40 ),
			array( 'lech2', 'Масажи', 'Лечебен масаж на цяло тяло', 90, 60 ),
			array( 'sp', 'Масажи', 'Спортен масаж', 60, 40 ),
			array( 'dt', 'Масажи', 'Дълбокотъканен масаж', 60, 40 ),
			array( 'rel', 'Масажи', 'Релаксиращ масаж', 60, 40 ),
			array( 'chs', 'Масажи', 'Частичен масаж (гръб или крака)', 30, 30 ),
			array( 'ac', 'Масажи', 'Антицелулитен масаж', 40, 35 ),
			array( 'acp', 'Масажи', 'Антицелулитен масаж + пресотерапия', 60, 42 ),
			array( 'mld', 'Масажи', 'Мануален лимфен дренаж', 60, 40 ),
			array( 'pres', 'Апаратни и естетични процедури', 'Пресотерапия с компресионни ботуши', 30, 20 ),
			array( 'sw', 'Апаратни и естетични процедури', 'Радиална шокуейв терапия', 30, 30 ),
			array( 'oe', 'Апаратни и естетични процедури', 'Остеоестетика на лице', 90, 75 ),
		);
		$services = array();
		foreach ( $svc as $s ) {
			$services[] = array( 'id' => $s[0], 'c' => $s[1], 'n' => $s[2], 'm' => $s[3], 'p' => $s[4], 'on' => true );
		}
		$mas  = array_fill_keys( array( 'kl', 'lech', 'lech2', 'sp', 'dt', 'rel', 'chs', 'ac', 'acp', 'pres' ), null );
		$img  = 'https://physiofix.bg/wp-content/uploads/';
		$none = array_fill_keys( array( '0', '1', '2', '3', '4', '5', '6' ), '' );
		return array(
			'services' => $services,
			'staff'    => array(
				array(
					'id' => 'rm', 'n' => 'Румен Михайлов', 'r' => 'Специалист рехабилитация, основател', 'on' => true, 'cal' => '', 'step' => 30,
					'img' => $img . '2025/10/6A0A8703-scaled-1-1-683x1024.jpg',
					'hours' => array( '1' => '08:00-17:00', '2' => '08:00-17:00', '3' => '08:00-17:00', '4' => '08:00-17:00', '5' => '08:00-17:00' ) + $none,
					's' => array( 'reh' => 50, 'kon' => 35, 'kl' => 50, 'lech' => 50, 'sp' => 50, 'sw' => null ),
				),
				array(
					'id' => 'nk', 'n' => 'Никола Къев', 'r' => 'Рехабилитация, масажи и лимфен дренаж', 'on' => true, 'cal' => '', 'step' => 30,
					'img' => $img . '2025/10/6A0A8734-scaled-1-1-682x1024.jpg', 'hours' => $clinic,
					's' => array( 'reh' => null, 'kon' => null, 'mld' => null, 'sw' => null ) + $mas,
				),
				array(
					'id' => 'aa', 'n' => 'Алберт Албаадж', 'r' => 'Рехабилитация и масажи', 'on' => true, 'cal' => '', 'step' => 60,
					'img' => $img . '2026/04/pixelcut-export-scaled-e17611246016960-fixedsize-683x1024.png',
					'hours' => array( '2' => '08:00-10:00', '3' => '08:00-10:00' ) + $none,
					's' => array( 'reh' => null, 'kon' => null ) + $mas,
				),
				array(
					'id' => 'ig', 'n' => 'Ива Горняшка', 'r' => 'Масажи и остеоестетика на лице', 'on' => true, 'cal' => '', 'step' => 30,
					'img' => $img . '2025/10/6A0A9979-копие-1-scaled-e1777037532359-263x300.jpg', 'hours' => $clinic,
					's' => $mas + array( 'oe' => null ),
				),
				array(
					'id' => 'zd', 'n' => 'Златка Димитрова', 'r' => 'Специалист масажи', 'on' => true, 'cal' => '', 'step' => 30,
					'img' => '', 'hours' => $clinic, 's' => $mas,
				),
			),
			'off'      => array(),
			'extra'    => array(),
		);
	}

	/* ---------- checks everything that comes from the admin form ---------- */

	public static function sanitize( $in ) {
		$out = array( 'services' => array(), 'staff' => array(), 'off' => array(), 'extra' => array() );
		$ids = array();
		foreach ( (array) ( $in['services'] ?? array() ) as $s ) {
			$id = self::id( $s['id'] ?? '' );
			$n  = self::text( $s['n'] ?? '', 120 );
			if ( ! $id || '' === $n || isset( $ids[ $id ] ) ) {
				continue;
			}
			$ids[ $id ]        = true;
			$out['services'][] = array(
				'id' => $id,
				'c'  => self::text( $s['c'] ?? '', 80 ) ?: 'Други',
				'n'  => $n,
				'm'  => max( 10, min( 480, (int) ( $s['m'] ?? 60 ) ) ),
				'p'  => self::num( $s['p'] ?? 0 ) ?? 0,
				'on' => ! empty( $s['on'] ),
			);
		}
		$sids = array();
		foreach ( (array) ( $in['staff'] ?? array() ) as $p ) {
			$id = self::id( $p['id'] ?? '' );
			$n  = self::text( $p['n'] ?? '', 80 );
			if ( ! $id || '' === $n || isset( $sids[ $id ] ) ) {
				continue;
			}
			$sids[ $id ] = true;
			$hours       = array();
			for ( $d = 0; $d < 7; $d++ ) {
				$hours[ (string) $d ] = self::ranges_text( $p['hours'][ (string) $d ] ?? ( $p['hours'][ $d ] ?? '' ) );
			}
			$svc = array();
			foreach ( (array) ( $p['s'] ?? array() ) as $sid => $price ) {
				if ( isset( $ids[ $sid ] ) ) {
					$svc[ $sid ] = self::num( $price );
				}
			}
			$img            = trim( (string) ( $p['img'] ?? '' ) );
			$out['staff'][] = array(
				'id'    => $id,
				'n'     => $n,
				'r'     => self::text( $p['r'] ?? '', 120 ),
				'on'    => ! empty( $p['on'] ),
				'cal'   => self::text( $p['cal'] ?? '', 200 ),
				'img'   => preg_match( '#^https?://#i', $img ) ? $img : '',
				'step'  => in_array( (int) ( $p['step'] ?? 30 ), array( 15, 30, 60 ), true ) ? (int) ( $p['step'] ?? 30 ) : 30,
				'hours' => $hours,
				's'     => $svc,
			);
		}
		foreach ( (array) ( $in['off'] ?? array() ) as $o ) {
			$from = (string) ( $o['from'] ?? '' );
			$to   = (string) ( $o['to'] ?? '' ) ?: $from;
			$who  = (string) ( $o['who'] ?? 'all' );
			if ( ! self::is_date( $from ) || ! self::is_date( $to ) || ( 'all' !== $who && ! isset( $sids[ $who ] ) ) ) {
				continue;
			}
			if ( $to < $from ) {
				list( $from, $to ) = array( $to, $from );
			}
			$out['off'][] = array( 'from' => $from, 'to' => $to, 'who' => $who, 'note' => self::text( $o['note'] ?? '', 80 ), 'live' => ! empty( $o['live'] ) );
		}
		usort( $out['off'], function ( $a, $b ) {
			return strcmp( $a['from'], $b['from'] );
		} );
		// Extra working days: one person, one date, the hours of that date (they replace the usual ones).
		foreach ( (array) ( $in['extra'] ?? array() ) as $x ) {
			$date  = (string) ( $x['date'] ?? '' );
			$who   = (string) ( $x['who'] ?? '' );
			$hours = self::ranges_text( $x['hours'] ?? '' );
			if ( ! self::is_date( $date ) || ! isset( $sids[ $who ] ) || '' === $hours ) {
				continue;
			}
			$out['extra'][] = array( 'date' => $date, 'who' => $who, 'hours' => $hours, 'note' => self::text( $x['note'] ?? '', 80 ), 'live' => ! empty( $x['live'] ) );
		}
		usort( $out['extra'], function ( $a, $b ) {
			return strcmp( $a['date'], $b['date'] );
		} );
		return $out;
	}

	/** "8:00-14:00, 15:00 - 20:00" → "08:00-14:00, 15:00-20:00"; anything unreadable is dropped. */
	public static function ranges_text( $s ) {
		$parts = array();
		foreach ( self::ranges( $s ) as $r ) {
			$parts[] = $r[0] . '-' . $r[1];
		}
		return implode( ', ', $parts );
	}

	/** Parses working hours text into [[ 'H:i', 'H:i' ], …]. */
	public static function ranges( $s ) {
		$out = array();
		// "8:00-14:00", "8.00 – 14.00", also "10-14" and "10 до 14" (whole hours).
		if ( preg_match_all( '/(\d{1,2})(?:[:.](\d{2}))?\s*(?:ч\.?)?\s*(?:[-–—]|до)\s*(\d{1,2})(?:[:.](\d{2}))?/u', (string) $s, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				$x += array( 2 => '', 4 => '' );
				$a = sprintf( '%02d:%02d', $x[1], (int) $x[2] );
				$b = sprintf( '%02d:%02d', $x[3], (int) $x[4] );
				if ( $x[1] <= 24 && $x[3] <= 24 && (int) $x[2] < 60 && (int) $x[4] < 60 && $a < $b ) {
					$out[] = array( $a, $b );
				}
			}
		}
		return $out;
	}

	/* ---------- reading ---------- */

	/** Active services, grouped by category in the order they were entered. */
	public static function services( $only_bookable = false ) {
		$groups = array();
		foreach ( self::get()['services'] as $s ) {
			if ( ! $s['on'] || ( $only_bookable && ! self::staff_for( $s['id'], true ) ) ) {
				continue;
			}
			if ( ! isset( $groups[ $s['c'] ] ) ) {
				$groups[ $s['c'] ] = array( 'c' => $s['c'], 'items' => array() );
			}
			$groups[ $s['c'] ]['items'][] = $s;
		}
		return array_values( $groups );
	}

	public static function service( $id ) {
		foreach ( self::get()['services'] as $s ) {
			if ( $s['id'] === $id && $s['on'] ) {
				return $s;
			}
		}
		return null;
	}

	/** Active staff; with $bookable, only those who have a calendar set. */
	public static function staff( $bookable = false ) {
		return array_values( array_filter( self::get()['staff'], function ( $p ) use ( $bookable ) {
			return $p['on'] && ( ! $bookable || '' !== $p['cal'] );
		} ) );
	}

	public static function person( $id ) {
		foreach ( self::get()['staff'] as $p ) {
			if ( $p['id'] === $id ) {
				return $p;
			}
		}
		return null;
	}

	/** Staff ids who do this service, in team order. */
	public static function staff_for( $service_id, $bookable = false ) {
		$out = array();
		foreach ( self::staff( $bookable ) as $p ) {
			if ( array_key_exists( $service_id, $p['s'] ) ) {
				$out[] = $p['id'];
			}
		}
		return $out;
	}

	/** Price of a service at a person: their own price if set, else the service's. */
	public static function price( array $service, $staff_id ) {
		$p = self::person( $staff_id );
		return ( $p && isset( $p['s'][ $service['id'] ] ) ) ? $p['s'][ $service['id'] ] : $service['p'];
	}

	/** A price typed in the form ("45", "45,50", "") → number, or null when empty. */
	public static function num( $v ) {
		$v = is_string( $v ) ? str_replace( ',', '.', trim( $v ) ) : $v;
		return ( '' === $v || null === $v || ! is_numeric( $v ) ) ? null : round( max( 0, (float) $v ), 2 ) + 0;
	}

	/** Working ranges of a person on a weekday: [[ 'H:i', 'H:i' ], …]. */
	public static function hours_of( $staff_id, $weekday ) {
		$p = self::person( $staff_id );
		return $p ? self::ranges( $p['hours'][ (string) $weekday ] ?? '' ) : array();
	}

	/** Days off of a person as [fromYmd, toYmd] pairs (clinic-wide ones included). */
	public static function off_for( $staff_id ) {
		$out = array();
		foreach ( self::get()['off'] as $o ) {
			if ( 'all' === $o['who'] || $o['who'] === $staff_id ) {
				$out[] = array( $o['from'], $o['to'] );
			}
		}
		return $out;
	}

	/** Extra working days of a person: 'Y-m-d' => [[ 'H:i', 'H:i' ], …]. */
	public static function extra_for( $staff_id ) {
		$out = array();
		foreach ( self::get()['extra'] ?? array() as $x ) {
			if ( $x['who'] === $staff_id ) {
				$out[ $x['date'] ] = array_merge( $out[ $x['date'] ] ?? array(), self::ranges( $x['hours'] ) );
			}
		}
		return $out;
	}

	/* ---------- helpers ---------- */

	private static function id( $s ) {
		$s = strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $s ) );
		return substr( $s, 0, 40 );
	}

	private static function text( $s, $max ) {
		$s = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $s ) ) );
		return mb_substr( $s, 0, $max );
	}

	private static function is_date( $s ) {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s ) && checkdate( (int) substr( $s, 5, 2 ), (int) substr( $s, 8, 2 ), (int) substr( $s, 0, 4 ) );
	}
}
