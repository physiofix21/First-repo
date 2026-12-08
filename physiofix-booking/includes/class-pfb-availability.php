<?php
/**
 * Works out free start times. Pure logic, no WordPress calls.
 *
 * A start time is offered when:
 *  - the whole service fits inside one of the person's working ranges for that weekday,
 *  - the day is not one of their days off (or a clinic-wide day off),
 *  - nothing in their Google calendar overlaps it (every event counts: a client, "не", "Отпуск" …),
 *  - it is at least the lead time away from now.
 * Start times run from the start of each working range in the person's step (30 or 60 min); a service
 * shorter than the step also gets the times right next to the person's other appointments.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Availability {

	/**
	 * @param array             $busy    staff id => [ [startTs, endTs], … ]
	 * @param int               $minutes service length
	 * @param DateTimeImmutable $now     current time in the clinic's zone
	 * @param int               $days    days ahead, today included
	 * @param int               $lead    minimum minutes from now
	 * @param array             $sched   staff id => [ 'hours' => weekday => [[H:i,H:i],…], 'step' => int, 'off' => [[Ymd,Ymd],…], 'extra' => Ymd => [[H:i,H:i],…] ]
	 * @return array staff id => [ 'Y-m-d' => [ 'H:i', … ] ]   (days with no time left out)
	 */
	public static function slots( array $busy, $minutes, DateTimeImmutable $now, $days, $lead, array $sched ) {
		$out      = array();
		$earliest = $now->getTimestamp() + $lead * 60;
		$today    = $now->setTime( 0, 0 );
		$len      = $minutes * 60;

		foreach ( $busy as $staff => $intervals ) {
			$out[ $staff ] = array();
			$sc            = $sched[ $staff ] ?? array();
			$step          = max( 5, (int) ( $sc['step'] ?? 30 ) ) * 60;
			for ( $i = 0; $i < $days; $i++ ) {
				$day = $today->modify( "+$i day" );
				$key = $day->format( 'Y-m-d' );
				$ranges = self::day_ranges( $sc, $day );
				if ( ! $ranges ) {
					continue;
				}
				$times = array();
				foreach ( $ranges as $r ) {
					$open  = self::at( $day, $r[0] );
					$close = self::at( $day, $r[1] );
					$cand  = array();
					for ( $t = $open; $t + $len <= $close; $t += $step ) {
						$cand[] = $t;
					}
					// A service shorter than the step also fits the gaps next to other times: right after one
					// ends or so that it ends when the next begins (30 min of shockwave at 13:30 before a 14:00).
					// Only where the whole step around it is not free anyway, so a free hour is not split in two.
					if ( $len < $step ) {
						foreach ( $intervals as $iv ) {
							foreach ( array( $iv[1], $iv[0] - $len ) as $t ) {
								$grid = $open + (int) floor( ( $t - $open ) / $step ) * $step;
								if ( $t !== $grid && ! ( $grid + $step <= $close && self::is_free( $intervals, $grid, $grid + $step ) ) ) {
									$cand[] = $t;
								}
							}
						}
					}
					foreach ( $cand as $t ) {
						if ( $t >= $open && $t + $len <= $close && $t >= $earliest && 0 === ( $t - $open ) % 300 && self::is_free( $intervals, $t, $t + $len ) ) {
							$times[] = ( new DateTimeImmutable( '@' . $t ) )->setTimezone( $now->getTimezone() )->format( 'H:i' );
						}
					}
				}
				if ( $times ) {
					$times = array_values( array_unique( $times ) );
					sort( $times );
					$out[ $staff ][ $key ] = $times;
				}
			}
		}
		return $out;
	}

	/**
	 * Days each person works at all (has hours long enough for the service and is not on leave),
	 * booked or not. A day outside these is a day off: there is nothing to wait for.
	 *
	 * @return array staff id => [ 'Y-m-d', … ]
	 */
	public static function workdays( array $staff, $minutes, DateTimeImmutable $now, $days, array $sched ) {
		$out   = array();
		$today = $now->setTime( 0, 0 );
		foreach ( $staff as $id ) {
			$out[ $id ] = array();
			$sc         = $sched[ $id ] ?? array();
			for ( $i = 0; $i < $days; $i++ ) {
				$day = $today->modify( "+$i day" );
				$key = $day->format( 'Y-m-d' );
				foreach ( self::day_ranges( $sc, $day ) as $r ) {
					if ( self::at( $day, $r[1] ) - self::at( $day, $r[0] ) >= $minutes * 60 ) {
						$out[ $id ][] = $key;
						break;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Working ranges of one person on one day. An extra working day wins over
	 * the weekly hours and over days off: someone chose to work that date.
	 */
	public static function day_ranges( array $sc, DateTimeImmutable $day ) {
		$key = $day->format( 'Y-m-d' );
		if ( ! empty( $sc['extra'][ $key ] ) ) {
			return $sc['extra'][ $key ];
		}
		if ( self::is_off( $sc['off'] ?? array(), $key ) ) {
			return array();
		}
		return $sc['hours'][ (int) $day->format( 'w' ) ] ?? array();
	}

	public static function is_off( array $off, $ymd ) {
		foreach ( $off as $o ) {
			if ( $ymd >= $o[0] && $ymd <= $o[1] ) {
				return true;
			}
		}
		return false;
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

	/** Of the given people, the one with the least booked time between $day_start and $day_end. */
	public static function lightest( array $busy, array $candidates, $day_start, $day_end ) {
		$best      = null;
		$best_load = PHP_INT_MAX;
		foreach ( $candidates as $id ) {
			$load = 0;
			foreach ( $busy[ $id ] ?? array() as $x ) {
				$load += max( 0, min( $x[1], $day_end ) - max( $x[0], $day_start ) );
			}
			if ( $load < $best_load ) {
				$best      = $id;
				$best_load = $load;
			}
		}
		return $best;
	}

	/**
	 * For "anyone free": who would get each time, so the visitor sees the name before booking.
	 * Same rule as booking: among those free, the one with the lightest day.
	 *
	 * @return array date => time => staff id
	 */
	public static function picks( array $busy, array $slots, DateTimeZone $tz ) {
		$out = array();
		foreach ( $slots as $id => $dates ) {
			foreach ( $dates as $date => $times ) {
				foreach ( $times as $t ) {
					$out[ $date ][ $t ][] = $id;
				}
			}
		}
		foreach ( $out as $date => $times ) {
			$day  = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $tz );
			$from = $day->getTimestamp();
			$to   = $day->modify( '+1 day' )->getTimestamp();
			foreach ( $times as $t => $ids ) {
				$out[ $date ][ $t ] = 1 === count( $ids ) ? $ids[0] : self::lightest( $busy, $ids, $from, $to );
			}
			ksort( $out[ $date ] );
		}
		ksort( $out );
		return $out;
	}

	/** Unix time of "H:i" on the given day, in that day's zone (DST-safe; "24:00" is midnight after). */
	public static function at( DateTimeImmutable $day, $hm ) {
		list( $h, $m ) = array_map( 'intval', explode( ':', $hm ) );
		return ( $h >= 24 ? $day->modify( '+1 day' )->setTime( 0, $m ) : $day->setTime( $h, $m ) )->getTimestamp();
	}
}
