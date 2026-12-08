<?php
/**
 * Input checks, the calendar event's shape and the reception's Viber helpers.
 * Pure logic, no WordPress calls.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Booking {

	/**
	 * Checks the visitor's form. Returns [ clean data, errors (field => message) ].
	 */
	public static function validate( array $in ) {
		$e = array();
		$d = array(
			'service' => isset( $in['service'] ) ? (string) $in['service'] : '',
			'staff'   => isset( $in['staff'] ) ? (string) $in['staff'] : '',
			'date'    => isset( $in['date'] ) ? (string) $in['date'] : '',
			'time'    => isset( $in['time'] ) ? (string) $in['time'] : '',
			'name'    => self::clean( isset( $in['name'] ) ? $in['name'] : '', 80 ),
			'phone'   => self::phone( isset( $in['phone'] ) ? $in['phone'] : '' ),
			'email'   => trim( (string) ( isset( $in['email'] ) ? $in['email'] : '' ) ),
			'pkg'     => ! empty( $in['pkg'] ),
			'agree'   => ! empty( $in['agree'] ),
			'news'    => ! empty( $in['news'] ),
		);

		$svc       = PFB_Config::service( $d['service'] );
		// What bothers them, in their words: only for services that ask for it, never required.
		$d['note']  = $svc && ! empty( $svc['q'] ) ? self::clean( $in['note'] ?? '', 500 ) : '';
		$d['areas'] = $svc && ! empty( $svc['zq'] ) ? array_values( array_intersect( PFB_Config::get()['areas'], (array) ( $in['areas'] ?? array() ) ) ) : array();
		if ( ! $svc ) {
			$e['service'] = 'Изберете услуга.';
		} elseif ( 'any' !== $d['staff'] && ! in_array( $d['staff'], PFB_Config::staff_for( $d['service'] ), true ) ) {
			$e['staff'] = 'Този специалист не прави избраната услуга.';
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d['date'] ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $d['time'] ) ) {
			$e['time'] = 'Изберете ден и час.';
		}
		if ( mb_strlen( $d['name'] ) < 3 ) {
			$e['name'] = 'Напишете име и фамилия.';
		}
		if ( ! $d['phone'] ) {
			$e['phone'] = 'Проверете телефона, напр. 0884 025 333 или +44 7700 900123.';
		}
		if ( '' !== $d['email'] && ! filter_var( $d['email'], FILTER_VALIDATE_EMAIL ) ) {
			$e['email'] = 'Проверете имейла или го оставете празен.';
		}
		if ( $d['news'] && ! $d['email'] ) {
			$e['news'] = 'Попълнете имейл, за да получавате новините.';
		}
		if ( ! $d['agree'] ) {
			$e['agree'] = 'Нужно е съгласие, за да запазим часа.';
		}
		return array( $d, $e );
	}

	/** Bulgarian mobile number in +359 form, or '' when it is not one. */
	/**
	 * One form for every way a number is written: Bulgarian mobiles as +3598…, foreign numbers
	 * (with + or 00 in front) as +<country><number>. '' when it is not a phone.
	 */
	public static function phone( $raw ) {
		$p = preg_replace( '/[\s\-\/()]/', '', (string) $raw );
		if ( preg_match( '/^(?:\+359|00359|359|0)(8[7-9]\d{7})$/', $p, $m ) ) {
			return '+359' . $m[1];
		}
		if ( preg_match( '/^(?:\+|00)([1-9]\d{6,14})$/', $p, $m ) && 0 !== strpos( $m[1], '359' ) ) {
			return '+' . $m[1];
		}
		return '';
	}

	const PHONE_RE = '/(?:\+|00)?359[\s\-\/]?8[7-9](?:[\s\-\/]?\d){7}(?!\d)|\b08[7-9](?:[\s\-\/]?\d){7}(?!\d)|(?:\+|\b00)(?!359)[1-9](?:[\s\-\/]?\d){6,14}(?!\d)/';

	/** The first phone written in a calendar title or note: 0888 123 456, +359…, or a foreign one with + / 00. */
	public static function find_phone( $text ) {
		return preg_match( self::PHONE_RE, (string) $text, $m ) ? self::phone( $m[0] ) : '';
	}

	/**
	 * Times written by hand in the calendar become "system" times when the client is known: the
	 * phone in the title belongs to someone who once left an email ($clients: phone => [e, n]), or
	 * the note says "Имейл: …". They then get the same reminder and emails as online bookings.
	 * The service is guessed from the title (its name, or "рехаб" / "масаж" / "консулт…").
	 */
	public static function adopt( array $events, array $clients, $staff ) {
		foreach ( $events as &$ev ) {
			if ( ! empty( $ev['extendedProperties']['private']['pfb'] ) || empty( $ev['start']['dateTime'] ) ) {
				continue;
			}
			$text  = ( $ev['summary'] ?? '' ) . ' ' . ( $ev['description'] ?? '' );
			$phone = self::find_phone( $text );
			$mail  = self::email_of( $ev );
			$known = $phone && isset( $clients[ $phone ] ) ? $clients[ $phone ] : null;
			if ( ! $mail && $known ) {
				$mail = $known['e'];
			}
			if ( ! $mail ) {
				continue;
			}
			$row = self::from_event( $ev );
			$ev['extendedProperties']['private'] = array(
				'pfb'       => '1',
				'pfbManual' => '1',
				'pfbEmail'  => $mail,
				'pfbPhone'  => $phone,
				'pfbName'   => $known && $known['n'] ? $known['n'] : ( $row ? $row['name'] : '' ),
				'pfbSvc'    => self::guess_service( (string) ( $ev['summary'] ?? '' ), $staff ) ?: self::past_service( $known ),
			);
		}
		return $events;
	}

	/**
	 * When the title does not say what the visit is for: what the person came for before, if that
	 * was only rehabilitation or only massage. Both (or nothing known): '' – the emails stay general.
	 */
	public static function past_service( $known ) {
		$r = $known['r'] ?? '';
		$m = $known['m'] ?? '';
		$id = $r && ! $m ? $r : ( $m && ! $r ? $m : '' );
		return $id && PFB_Config::service( $id ) ? $id : '';
	}

	/** Service id from a hand-written title: the longest service name in it, else a key word. */
	public static function guess_service( $title, $staff ) {
		$t    = mb_strtolower( $title );
		$best = '';
		$len  = 0;
		foreach ( PFB_Config::get()['services'] as $s ) {
			$n = mb_strtolower( $s['n'] );
			if ( $s['on'] && mb_strlen( $n ) > $len && false !== mb_strpos( $t, $n ) ) {
				$best = $s['id'];
				$len  = mb_strlen( $n );
			}
		}
		if ( $best ) {
			return $best;
		}
		$keys = array( '/консулт/u' => 'kons', '/рехаб|кинез/u' => 'course', '/масаж/u' => 'massage' );
		foreach ( $keys as $re => $kind ) {
			if ( ! preg_match( $re, $t ) ) {
				continue;
			}
			foreach ( PFB_Config::get()['services'] as $s ) {
				$own = ! $staff || in_array( $staff, PFB_Config::staff_for( $s['id'] ), true );
				$ok  = 'kons' === $kind ? PFB_Config::is_course( $s ) && preg_match( '/консултац/iu', $s['n'] )
					: ( 'course' === $kind ? PFB_Config::is_course( $s ) && ! preg_match( '/консултац/iu', $s['n'] ) : PFB_Config::is_massage( $s ) );
				if ( $s['on'] && $ok && $own ) {
					return $s['id'];
				}
			}
		}
		return '';
	}

	/** The event as it is written to the specialist's calendar (same look as Bookly's). */
	public static function event( array $d, array $svc, $start_ts, $end_ts, $price = null, $now_ts = null ) {
		// What the specialist needs at a glance: what, how much, where it hurts; then contact and when it was booked.
		$desc = $svc['n'] . ' (' . $svc['m'] . ' мин.)'
			. "\nЦена: " . ( ! empty( $d['pkg'] ) ? 'по пакет или ваучер' : ( null === $price ? $svc['p'] : $price ) . ' €' )
			. self::complaint( $d )
			. ( $d['email'] ? "\n\nИмейл: " . $d['email'] : "\n" )
			. "\nЗаписан онлайн: " . self::bg_date( null === $now_ts ? time() : $now_ts ) . ', ' . ( new DateTimeImmutable( '@' . ( null === $now_ts ? time() : $now_ts ) ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->format( 'H:i' ) . ' ч. (physiofix.bg)';
		$tz = new DateTimeZone( PFB_Config::TZ );
		return array(
			'summary'            => '***' . $d['name'] . ' ' . $svc['n'] . ' ' . $d['phone'],
			'description'        => $desc,
			'start'              => array(
				'dateTime' => ( new DateTimeImmutable( '@' . $start_ts ) )->setTimezone( $tz )->format( DATE_RFC3339 ),
				'timeZone' => PFB_Config::TZ,
			),
			'end'                => array(
				'dateTime' => ( new DateTimeImmutable( '@' . $end_ts ) )->setTimezone( $tz )->format( DATE_RFC3339 ),
				'timeZone' => PFB_Config::TZ,
			),
			'extendedProperties' => array(
				'private' => array(
					'pfb'      => '1',
					'pfbName'  => $d['name'],
					'pfbPhone' => $d['phone'],
					'pfbSvc'   => $svc['id'],
					'pfbEmail' => $d['email'],
				) + ( empty( $d['news'] ) ? array() : array( 'pfbNews' => '1' ) ),
			),
		);
	}

	/**
	 * Reads a calendar event for the "Утрешни часове" list.
	 * Returns null for blocks that carry no phone ("не", "Отпуск", "ПОЧИВКА" …).
	 */
	public static function from_event( array $ev ) {
		$sum   = isset( $ev['summary'] ) ? $ev['summary'] : '';
		$priv  = isset( $ev['extendedProperties']['private'] ) ? $ev['extendedProperties']['private'] : array();
		$phone = isset( $priv['pfbPhone'] ) ? $priv['pfbPhone'] : '';
		if ( ! $phone ) {
			$phone = self::find_phone( $sum . ' ' . ( isset( $ev['description'] ) ? $ev['description'] : '' ) );
		}
		if ( ! $phone || empty( $ev['start']['dateTime'] ) ) {
			return null;
		}
		$title = trim( preg_replace( '/^\*+/', '', $sum ) );
		$title = trim( preg_replace( self::PHONE_RE, '', $title ) );
		$name  = isset( $priv['pfbName'] ) ? $priv['pfbName'] : '';
		// Bookly writes "***Име Фамилия Услуга …": the first word is the first name.
		if ( ! $name && preg_match( '/^(\p{Lu}\p{Ll}+)\b/u', $title, $nm ) ) {
			$name = $nm[1];
		}
		return array(
			'id'    => isset( $ev['id'] ) ? $ev['id'] : '',
			'start' => strtotime( $ev['start']['dateTime'] ),
			'end'   => strtotime( $ev['end']['dateTime'] ),
			'title' => $title,
			'name'  => $name,
			'phone' => $phone,
			'link'  => isset( $ev['htmlLink'] ) ? $ev['htmlLink'] : '',
		);
	}

	/** Fills the reminder template. */
	public static function message( $template, array $vars ) {
		$name = trim( isset( $vars['name'] ) ? $vars['name'] : '' );
		$first = $name ? preg_split( '/\s+/u', $name )[0] : '';
		$rep  = array(
			'{име}'        => $first,
			'{дата}'       => isset( $vars['date'] ) ? $vars['date'] : '',
			'{час}'        => isset( $vars['time'] ) ? $vars['time'] : '',
			'{специалист}' => isset( $vars['staff'] ) ? $vars['staff'] : '',
		);
		$msg = strtr( $template, $rep );
		// "Здравейте, !" when the name is unknown reads badly: tidy it.
		return preg_replace( '/\s+([,!.])/u', '$1', preg_replace( '/,\s*!/u', '!', $msg ) );
	}

	/** Bulgarian date like "петък, 5 декември". */
	public static function bg_date( $ts ) {
		$days   = array( 'неделя', 'понеделник', 'вторник', 'сряда', 'четвъртък', 'петък', 'събота' );
		$months = array( 'януари', 'февруари', 'март', 'април', 'май', 'юни', 'юли', 'август', 'септември', 'октомври', 'ноември', 'декември' );
		$d      = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) );
		return $days[ (int) $d->format( 'w' ) ] . ', ' . $d->format( 'j' ) . ' ' . $months[ (int) $d->format( 'n' ) - 1 ];
	}

	/** Secret part of the "cancel or move" link: only the person with the email has it. */
	public static function token( $staff, $event_id, $secret ) {
		return substr( hash_hmac( 'sha256', $staff . '|' . $event_id, $secret ), 0, 24 );
	}

	/** Online cancelling or moving is allowed until the day before (the clinic's rule). */
	public static function can_change( $start_ts, $now_ts ) {
		$day = ( new DateTimeImmutable( '@' . $start_ts ) )->setTimezone( new DateTimeZone( PFB_Config::TZ ) )->setTime( 0, 0 );
		return $now_ts < $day->getTimestamp();
	}

	/** The client's email from an event made by the plugin (older events carry it only in the notes). */
	public static function email_of( array $ev ) {
		$e = $ev['extendedProperties']['private']['pfbEmail'] ?? '';
		if ( ! $e && preg_match( '/Имейл: (\S+@\S+)/u', $ev['description'] ?? '', $m ) ) {
			$e = $m[1];
		}
		return filter_var( $e, FILTER_VALIDATE_EMAIL ) ? $e : '';
	}

	/**
	 * Events of tomorrow that get an email reminder: made online, with an email,
	 * and not booked in the last 12 hours (those just got the confirmation).
	 */
	public static function due_reminders( array $events, $now_ts ) {
		return array_values( array_filter( $events, function ( $ev ) use ( $now_ts ) {
			return ! empty( $ev['extendedProperties']['private']['pfb'] )
				&& 'cancelled' !== ( $ev['status'] ?? '' )
				&& ! empty( $ev['start']['dateTime'] )
				&& self::email_of( $ev )
				&& ( empty( $ev['created'] ) || strtotime( $ev['created'] ) < $now_ts - 12 * 3600 );
		} ) );
	}

	/** "Зона: …" and "Оплакване: …" lines, each on its own line after $lead; '' when neither was given. */
	public static function complaint( array $d, $lead = "\n" ) {
		$out = array();
		if ( ! empty( $d['areas'] ) ) {
			$out[] = 'Зона: ' . implode( ', ', $d['areas'] );
		}
		if ( ! empty( $d['note'] ) ) {
			$out[] = 'Оплакване: ' . $d['note'];
		}
		return $out ? $lead . implode( "\n", $out ) : '';
	}

	/**
	 * Online bookings that ended one to six hours ago and left an email: they get the
	 * "please review us" email. Older ones are skipped, so a late run never writes days later.
	 */
	public static function due_reviews( array $events, $now_ts ) {
		return array_values( array_filter( $events, function ( $ev ) use ( $now_ts ) {
			$end = empty( $ev['end']['dateTime'] ) ? 0 : strtotime( $ev['end']['dateTime'] );
			return ! empty( $ev['extendedProperties']['private']['pfb'] )
				&& 'cancelled' !== ( $ev['status'] ?? '' )
				&& $end && $end <= $now_ts - 3600 && $end > $now_ts - 6 * 3600
				&& self::email_of( $ev );
		} ) );
	}

	const ADDRESS = 'PhysioFix, ул. „Севастопол“ 19, Пловдив';

	/** Title and notes for the visitor's own calendar. */
	private static function cal_text( array $svc, array $person ) {
		return array(
			'PhysioFix – ' . $svc['n'],
			'Специалист: ' . $person['n'] . "\nПромяна или отмяна до предходния ден: 0884 025 333\nhttps://physiofix.bg",
		);
	}

	/** "Add to Google Calendar" link. */
	public static function gcal_url( array $svc, array $person, $from, $to ) {
		list( $title, $notes ) = self::cal_text( $svc, $person );
		return 'https://calendar.google.com/calendar/render?' . http_build_query(
			array(
				'action'   => 'TEMPLATE',
				'text'     => $title,
				'dates'    => gmdate( 'Ymd\THis\Z', $from ) . '/' . gmdate( 'Ymd\THis\Z', $to ),
				'details'  => $notes,
				'location' => self::ADDRESS,
				'ctz'      => PFB_Config::TZ,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/** .ics file for Apple, Outlook and every other calendar, with a reminder 2 hours before. */
	public static function ics( array $svc, array $person, $from, $to ) {
		list( $title, $notes ) = self::cal_text( $svc, $person );
		$esc   = function ( $v ) {
			return str_replace( array( '\\', ';', ',', "\n" ), array( '\\\\', '\\;', '\\,', '\\n' ), $v );
		};
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//PhysioFix//Booking//BG',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:pfb-' . $from . '-' . md5( $svc['id'] . $person['id'] ) . '@physiofix.bg',
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . gmdate( 'Ymd\THis\Z', $from ),
			'DTEND:' . gmdate( 'Ymd\THis\Z', $to ),
			'SUMMARY:' . $esc( $title ),
			'LOCATION:' . $esc( self::ADDRESS ),
			'DESCRIPTION:' . $esc( $notes ),
			'BEGIN:VALARM',
			'ACTION:DISPLAY',
			'DESCRIPTION:' . $esc( $title ),
			'TRIGGER:-PT2H',
			'END:VALARM',
			'END:VEVENT',
			'END:VCALENDAR',
		);
		return implode( "\r\n", array_map( array( __CLASS__, 'fold' ), $lines ) ) . "\r\n";
	}

	/** Lines in .ics files may be at most 75 bytes; split without breaking a UTF-8 letter. */
	public static function fold( $line ) {
		$out = array();
		$max = 75;
		while ( strlen( $line ) > $max ) {
			$part  = mb_strcut( $line, 0, $max, 'UTF-8' );
			$out[] = $part;
			$line  = ' ' . substr( $line, strlen( $part ) );
			$max   = 75;
		}
		$out[] = $line;
		return implode( "\r\n", $out );
	}

	private static function clean( $s, $max ) {
		$s = trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $s ) ) );
		return mb_substr( $s, 0, $max );
	}
}
