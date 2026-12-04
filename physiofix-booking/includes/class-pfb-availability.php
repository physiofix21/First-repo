<?php
/**
 * Works out free start times from busy intervals. Pure logic, no WordPress calls.
 *
 * Rule: every event in a specialist's calendar (a booking, "не", "Отпуск", "ПОЧИВКА" …)
 * makes that time busy. A start time is free when the whole service fits inside opening
 * hours without touching any busy interval.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Availability {

	/**
	 * @param array             $busy     staff id => list of [startTs, endTs] (unix seconds).
	 * @param int               $minutes  service length.
	 * @param DateTimeImmutable $now      current time, in the clinic's time zone.
	 * @param int               $days     how many days ahead, today included.
	 * @param int               $lead     minimum minutes between now and a start time.
	 * @param array             $hours    weekday => [open, close] or null.
	 * @param int               $step     minutes between start times.
	 * @return array staff id => [ 'Y-m-d' => [ 'H:i', … ] ]  (days with no time are left out)
	 */
	public static function slots( array $busy, $minutes, DateTimeImmutable $now, $days, $lead, array $hours, $step = 30 ) {
		$out      = array();
		$earliest = $now->getTimestamp() + $lead * 60;
		$today    = $now->setTime( 0, 0 );

		foreach ( $busy as $staff => $intervals ) {
			$out[ $staff ] = array();
			for ( $i = 0; $i < $days; $i++ ) {
				$day = $today->modify( "+$i day" );
				$h   = isset( $hours[ (int) $day->format( 'w' ) ] ) ? $hours[ (int) $day->format( 'w' ) ] : null;
				if ( ! $h ) {
					continue;
				}
				$open  = self::at( $day, $h[0] );
				$close = self::at( $day, $h[1] );
				$times = array();
				for ( $t = $open; $t + $minutes * 60 <= $close; $t += $step * 60 ) {
					if ( $t < $earliest ) {
						continue;
					}
					if ( self::is_free( $intervals, $t, $t + $minutes * 60 ) ) {
						$times[] = ( new DateTimeImmutable( '@' . $t ) )->setTimezone( $now->getTimezone() )->format( 'H:i' );
					}
				}
				if ( $times ) {
					$out[ $staff ][ $day->format( 'Y-m-d' ) ] = $times;
				}
			}
		}
		return $out;
	}

	/** True when [start, end) overlaps none of the intervals. */
	public static function is_free( array $intervals, $start, $end ) {
		foreach ( $intervals as $iv ) {
			if ( $iv[0] < $end && $iv[1] > $start ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * For "Всеки свободен": among staff free at that time, pick the one with the least
	 * booked time that day, so work spreads evenly. Returns null when nobody is free.
	 */
	public static function pick( array $busy, array $candidates, $start, $end, $day_start, $day_end ) {
		$best      = null;
		$best_load = PHP_INT_MAX;
		foreach ( $candidates as $id ) {
			$iv = isset( $busy[ $id ] ) ? $busy[ $id ] : array();
			if ( ! self::is_free( $iv, $start, $end ) ) {
				continue;
			}
			$load = 0;
			foreach ( $iv as $x ) {
				$load += max( 0, min( $x[1], $day_end ) - max( $x[0], $day_start ) );
			}
			if ( $load < $best_load ) {
				$best      = $id;
				$best_load = $load;
			}
		}
		return $best;
	}

	/** Unix time of "H:i" on the given day, in that day's time zone (DST-safe). */
	public static function at( DateTimeImmutable $day, $hm ) {
		list( $h, $m ) = array_map( 'intval', explode( ':', $hm ) );
		return $day->setTime( $h, $m )->getTimestamp();
	}
}
