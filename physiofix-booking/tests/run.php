<?php
/**
 * Plain PHP tests for the booking logic (no WordPress needed): php tests/run.php
 */
define( 'PFB_TESTING', true );
require __DIR__ . '/../includes/class-pfb-config.php';
require __DIR__ . '/../includes/class-pfb-availability.php';
require __DIR__ . '/../includes/class-pfb-google.php';
require __DIR__ . '/../includes/class-pfb-booking.php';
require __DIR__ . '/../includes/class-pfb-waitlist.php';
require __DIR__ . '/../includes/class-pfb-mail.php';
require __DIR__ . '/../includes/class-pfb-news.php';
require __DIR__ . '/../includes/class-pfb-texts.php';
require __DIR__ . '/../includes/class-pfb-block.php';

$fail = 0;
$n    = 0;
function check( $name, $cond ) {
	global $fail, $n;
	$n++;
	if ( ! $cond ) {
		$fail++;
		echo "FAIL  $name\n";
	}
}

$tz  = new DateTimeZone( 'Europe/Sofia' );
$at  = function ( $s ) use ( $tz ) {
	return ( new DateTimeImmutable( $s, $tz ) )->getTimestamp();
};
// Schedules as the plugin builds them from the saved settings.
$sch = function ( $id ) {
	$h = array();
	for ( $d = 0; $d < 7; $d++ ) {
		$h[ $d ] = PFB_Config::hours_of( $id, $d );
	}
	return array( 'hours' => $h, 'step' => PFB_Config::person( $id )['step'], 'off' => PFB_Config::off_for( $id ) );
};
$all = array();
foreach ( array( 'rm', 'nk', 'aa', 'ig', 'zd' ) as $id ) {
	$all[ $id ] = $sch( $id );
}

/* --- availability --- */
// Tuesday 8 Dec 2026, 07:00: whole day ahead.
$now  = new DateTimeImmutable( '2026-12-08 07:00', $tz );
$busy = array(
	'nk' => array(
		array( $at( '2026-12-08 08:00' ), $at( '2026-12-08 11:00' ) ), // "не"
		array( $at( '2026-12-08 12:00' ), $at( '2026-12-08 13:00' ) ), // a client
	),
);
$s = PFB_Availability::slots( $busy, 60, $now, 1, 0, $all );
$t = $s['nk']['2026-12-08'];
check( 'first free after a block', '11:00' === $t[0] );
check( '11:30 would overlap 12:00 client', ! in_array( '11:30', $t, true ) );
check( '13:00 free right after client', in_array( '13:00', $t, true ) );
check( 'last 60-min start is 19:00 (closes 20:00)', '19:00' === end( $t ) );
$s30 = PFB_Availability::slots( $busy, 30, $now, 1, 0, $all );
check( '30-min service fits 11:30–12:00', in_array( '11:30', $s30['nk']['2026-12-08'], true ) );

// Lead time: at 10:10 with 120 min lead, nothing before 12:10.
$s = PFB_Availability::slots( array( 'rm' => array() ), 60, new DateTimeImmutable( '2026-12-08 10:10', $tz ), 1, 120, $all );
check( 'lead time respected', '12:30' === $s['rm']['2026-12-08'][0] );

// Sunday hours 10–19; 90-min service last start 17:30.
$s = PFB_Availability::slots( array( 'ig' => array() ), 90, new DateTimeImmutable( '2026-12-13 06:00', $tz ), 1, 0, $all );
check( 'sunday opens 10:00', '10:00' === $s['ig']['2026-12-13'][0] );
check( 'sunday 90-min last start 17:30', '17:30' === end( $s['ig']['2026-12-13'] ) );

// Albert: online only Tuesday and Wednesday, 08:00 and 09:00.
$s = PFB_Availability::slots( array( 'aa' => array() ), 60, new DateTimeImmutable( '2026-12-07 06:00', $tz ), 7, 0, $all );
check( 'Albert only Tue and Wed', array( '2026-12-08', '2026-12-09' ) === array_keys( $s['aa'] ) );
check( 'Albert 08:00 and 09:00', array( '08:00', '09:00' ) === $s['aa']['2026-12-08'] );
$s = PFB_Availability::slots( array( 'aa' => array( array( $at( '2026-12-08 09:00' ), $at( '2026-12-08 10:00' ) ) ) ), 60, new DateTimeImmutable( '2026-12-07 06:00', $tz ), 3, 0, $all );
check( 'Albert booked 09:00 leaves 08:00', array( '08:00' ) === $s['aa']['2026-12-08'] );
$s = PFB_Availability::slots( array( 'aa' => array() ), 90, new DateTimeImmutable( '2026-12-07 06:00', $tz ), 3, 0, $all );
check( 'Albert 90-min only at 08:00', array( '08:00' ) === $s['aa']['2026-12-08'] );

// Split day and a 60-minute step.
$sp = array( 'x' => array( 'hours' => array( 2 => PFB_Config::ranges( '08:00-12:00, 14:00-16:00' ) ), 'step' => 60, 'off' => array() ) );
$s  = PFB_Availability::slots( array( 'x' => array() ), 60, $now, 1, 0, $sp );
check( 'lunch break respected', array( '08:00', '09:00', '10:00', '11:00', '14:00', '15:00' ) === $s['x']['2026-12-08'] );

// Whole-day leave in the calendar hides the day.
$s = PFB_Availability::slots( array( 'nk' => array( array( $at( '2026-12-09 06:00' ), $at( '2026-12-09 21:00' ) ) ) ), 60, $now, 3, 0, $all );
check( 'calendar leave hides the day', ! isset( $s['nk']['2026-12-09'] ) && isset( $s['nk']['2026-12-10'] ) );

// Days off entered in the plugin: clinic-wide and personal.
$cfg        = PFB_Config::defaults();
$cfg['off'] = array(
	array( 'from' => '2026-12-24', 'to' => '2026-12-26', 'who' => 'all', 'note' => 'Коледа' ),
	array( 'from' => '2026-12-10', 'to' => '', 'who' => 'ig', 'note' => '' ),
);
PFB_Config::set( $cfg );
$s = PFB_Availability::slots( array( 'nk' => array(), 'ig' => array() ), 60, new DateTimeImmutable( '2026-12-09 06:00', $tz ), 20, 0, array( 'nk' => $sch( 'nk' ), 'ig' => $sch( 'ig' ) ) );
check( 'clinic holiday closed for all', ! isset( $s['nk']['2026-12-24'] ) && ! isset( $s['ig']['2026-12-26'] ) && isset( $s['nk']['2026-12-27'] ) );
check( 'personal day off only for her', ! isset( $s['ig']['2026-12-10'] ) && isset( $s['nk']['2026-12-10'] ) );
PFB_Config::set( null );

// Unreadable calendar is stored as fully busy and offers nothing.
$s = PFB_Availability::slots( array( 'zd' => array( array( 0, PHP_INT_MAX ) ) ), 60, $now, 5, 0, $all );
check( 'unreadable calendar offers nothing', array() === $s['zd'] );

// DST: 29 March 2026 clocks go forward; times stay local.
$s = PFB_Availability::slots( array( 'nk' => array() ), 60, new DateTimeImmutable( '2026-03-29 06:00', $tz ), 1, 0, $all );
check( 'DST day keeps local times', '10:00' === $s['nk']['2026-03-29'][0] && '18:00' === end( $s['nk']['2026-03-29'] ) );

// Rumen: Monday to Friday until 17:00, no weekends.
$s = PFB_Availability::slots( array( 'rm' => array() ), 60, new DateTimeImmutable( '2026-12-07 06:00', $tz ), 7, 0, $all );
check( 'Rumen weekdays only', array( '2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11' ) === array_keys( $s['rm'] ) );
check( 'Rumen last start 16:00', '16:00' === end( $s['rm']['2026-12-07'] ) );

// "Всеки свободен" gives the time to the person with the lighter day.
$d0   = $at( '2026-12-08 00:00' );
$d1   = $at( '2026-12-09 00:00' );
$busy = array(
	'rm' => array( array( $at( '2026-12-08 09:00' ), $at( '2026-12-08 10:00' ) ) ),
	'nk' => array( array( $at( '2026-12-08 13:00' ), $at( '2026-12-08 17:00' ) ) ),
);
check( 'lightest day wins', 'rm' === PFB_Availability::lightest( $busy, array( 'nk', 'rm' ), $d0, $d1 ) );
check( 'nobody free', null === PFB_Availability::lightest( $busy, array(), $d0, $d1 ) );

// The name shown for "Всеки свободен" is the one who would get the time.
$pk = PFB_Availability::picks( $busy, array( 'rm' => array( '2026-12-08' => array( '11:00', '15:00' ) ), 'nk' => array( '2026-12-08' => array( '09:00', '11:00' ) ) ), $tz );
check( 'pick only free person', 'nk' === $pk['2026-12-08']['09:00'] && 'rm' === $pk['2026-12-08']['15:00'] );
check( 'pick lighter day when both free', 'rm' === $pk['2026-12-08']['11:00'] );
check( 'picks sorted by time', array( '09:00', '11:00', '15:00' ) === array_keys( $pk['2026-12-08'] ) );
$wk = array( 'rm' => array( 'hours' => array( 1 => array( array( '08:00', '17:00' ) ), 2 => array( array( '08:00', '17:00' ) ), 5 => array( array( '08:00', '08:30' ) ) ), 'off' => array( array( '2026-12-08', '2026-12-08' ) ) ) );
$wd = PFB_Availability::workdays( array( 'rm' ), 60, new DateTimeImmutable( '2026-12-04 15:00', $tz ), 7, $wk );
$tok = PFB_Booking::token( 'rm', 'abc123', 's3cret' );
check( 'token is stable and secret-bound', 24 === strlen( $tok ) && $tok === PFB_Booking::token( 'rm', 'abc123', 's3cret' ) && $tok !== PFB_Booking::token( 'rm', 'abc124', 's3cret' ) && $tok !== PFB_Booking::token( 'rm', 'abc123', 'other' ) );
check( 'can change until the day before', PFB_Booking::can_change( $at( '2026-12-09 10:00' ), $at( '2026-12-08 23:59' ) ) && ! PFB_Booking::can_change( $at( '2026-12-09 10:00' ), $at( '2026-12-09 00:00' ) ) );
check( 'email from properties or from notes', 'a@b.bg' === PFB_Booking::email_of( array( 'extendedProperties' => array( 'private' => array( 'pfbEmail' => 'a@b.bg' ) ) ) ) && 'c@d.bg' === PFB_Booking::email_of( array( 'description' => "Масаж\n\nОнлайн записване\nИмейл: c@d.bg" ) ) && '' === PFB_Booking::email_of( array( 'description' => 'няма' ) ) );
$evs = array(
	array( 'id' => 'a', 'extendedProperties' => array( 'private' => array( 'pfb' => '1', 'pfbEmail' => 'a@b.bg' ) ), 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'created' => '2026-12-01T10:00:00Z' ),
	array( 'id' => 'b', 'extendedProperties' => array( 'private' => array( 'pfb' => '1', 'pfbEmail' => 'a@b.bg' ) ), 'start' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ), 'created' => '2026-12-08T09:00:00Z' ),
	array( 'id' => 'c', 'extendedProperties' => array( 'private' => array( 'pfb' => '1' ) ), 'start' => array( 'dateTime' => '2026-12-09T12:00:00+02:00' ) ),
	array( 'id' => 'd', 'summary' => 'Bookly', 'start' => array( 'dateTime' => '2026-12-09T13:00:00+02:00' ) ),
);
check( 'reminders: online, with email, not just booked', array( 'a' ) === array_column( PFB_Booking::due_reminders( $evs, $at( '2026-12-08 12:00' ) ), 'id' ) );
// Extra working day: Sunday 6 Dec, and Tuesday 8 Dec despite leave, with its own hours.
$wx = $wk;
$wx['rm']['extra'] = array( '2026-12-06' => array( array( '10:00', '13:00' ) ), '2026-12-08' => array( array( '14:00', '16:00' ) ) );
$sx = PFB_Availability::slots( array( 'rm' => array() ), 60, new DateTimeImmutable( '2026-12-04 15:00', $tz ), 7, 0, $wx );
check( 'extra day on a day off gives times', array( '10:00', '10:30', '11:00', '11:30', '12:00' ) === ( $sx['rm']['2026-12-06'] ?? null ) );
check( 'extra day wins over leave, with its own hours', array( '14:00', '14:30', '15:00' ) === ( $sx['rm']['2026-12-08'] ?? null ) );
check( 'extra days count as working days', array( '2026-12-06', '2026-12-07', '2026-12-08' ) === PFB_Availability::workdays( array( 'rm' ), 60, new DateTimeImmutable( '2026-12-04 15:00', $tz ), 7, $wx )['rm'] );
$cx = PFB_Config::sanitize( array( 'staff' => array( array( 'id' => 'rm', 'n' => 'Р' ) ), 'extra' => array(
	array( 'date' => '2026-12-06', 'who' => 'rm', 'hours' => '9.00 - 12:00', 'note' => 'кабинет' ),
	array( 'date' => '2026-12-06', 'who' => 'xx', 'hours' => '9:00-12:00' ),
	array( 'date' => 'утре', 'who' => 'rm', 'hours' => '9:00-12:00' ),
	array( 'date' => '2026-12-07', 'who' => 'rm', 'hours' => 'цял ден' ),
) ) );
check( 'extra days: only valid rows kept, hours tidied', 1 === count( $cx['extra'] ) && '09:00-12:00' === $cx['extra'][0]['hours'] );
$cl = PFB_Config::sanitize( array( 'staff' => array( array( 'id' => 'rm', 'n' => 'Р' ) ),
	'off' => array( array( 'from' => '2026-12-25', 'to' => '2026-12-27', 'who' => 'all', 'note' => 'Коледа', 'live' => true ), array( 'from' => '2026-12-30', 'who' => 'rm', 'note' => 'лично' ) ),
	'extra' => array( array( 'date' => '2026-12-06', 'who' => 'rm', 'hours' => '10-14', 'live' => '1' ), array( 'date' => '2026-12-13', 'who' => 'rm', 'hours' => '10-14' ) ) ) );
check( 'notices stay private unless marked for the site', true === $cl['off'][0]['live'] && false === $cl['off'][1]['live'] && true === $cl['extra'][0]['live'] && false === $cl['extra'][1]['live'] );
PFB_Config::set( array(
	'services' => array(
		array( 'id' => 'a', 'c' => 'Рехабилитация', 'n' => 'А', 'm' => 60, 'p' => 40, 'on' => true ),
		array( 'id' => 'b', 'c' => 'Масажи', 'n' => 'Б', 'm' => 60, 'p' => 40, 'on' => true ),
		array( 'id' => 'c', 'c' => 'Йога', 'n' => 'В', 'm' => 60, 'p' => 40, 'on' => true ),
		array( 'id' => 'd', 'c' => 'Стара', 'n' => 'Г', 'm' => 60, 'p' => 40, 'on' => false ),
	),
	'cats' => array( array( 'c' => 'Масажи', 'd' => 'Мое описание', 'i' => 'heart' ), array( 'c' => 'Празна', 'd' => 'x', 'i' => 'star' ), array( 'c' => 'Масажи', 'd' => 'двойна' ), array( 'c' => 'Йога', 'i' => '<script>' ) ),
) );
$ct = PFB_Config::cats();
check( 'categories: saved order first, then new ones; empty ones dropped', array( 'Масажи', 'Йога', 'Рехабилитация', 'Стара' ) === array_column( $ct, 'c' ) );
check( 'categories: own text and icon kept, unknown icon replaced, old wording as default', 'Мое описание' === $ct[0]['d'] && 'heart' === $ct[0]['i'] && 'dot' === $ct[1]['i'] && 'walk' === $ct[2]['i'] && '' !== $ct[2]['d'] );
check( 'form groups follow the category order and skip inactive ones', array( 'Масажи', 'Йога', 'Рехабилитация' ) === array_column( PFB_Config::services(), 'c' ) );
PFB_Config::set( null );
check( 'hours without minutes are read', '10:00-14:00' === PFB_Config::ranges_text( '10-14' ) && '09:00-13:30' === PFB_Config::ranges_text( '9 до 13:30' ) && '08:00-14:00, 15:00-20:00' === PFB_Config::ranges_text( '8:00-14:00, 15.00 – 20.00' ) );
check( 'workdays: Mon yes, Tue on leave, weekend and too-short Friday no', array( '2026-12-07' ) === $wd['rm'] );

/* --- config --- */
check( 'osteo-aesthetics only Iva', array( 'ig' ) === PFB_Config::staff_for( 'oe' ) );
check( 'lymph drainage only Nikola', array( 'nk' ) === PFB_Config::staff_for( 'mld' ) );
check( 'rehab: Rumen, Nikola, Albert', array( 'rm', 'nk', 'aa' ) === PFB_Config::staff_for( 'reh' ) );
check( 'Rumen not for relaxing massage', ! in_array( 'rm', PFB_Config::staff_for( 'rel' ), true ) );
check( 'Rumen own price', 50.0 === (float) PFB_Config::price( PFB_Config::service( 'kl' ), 'rm' ) && 40.0 === (float) PFB_Config::price( PFB_Config::service( 'kl' ), 'ig' ) );
check( 'no calendar = not bookable', array() === PFB_Config::staff_for( 'kl', true ) );
check( 'hours text cleaned', '08:00-13:00, 14:00-20:00' === PFB_Config::ranges_text( '8.00 - 13:00 ,14:00–20:00, junk' ) );
check( 'bad hours dropped', '' === PFB_Config::ranges_text( '20:00-08:00' ) );

$in                       = PFB_Config::defaults();
$in['services'][]         = array( 'id' => 'new1', 'c' => 'Масажи', 'n' => ' <b>Масаж</b> с камъни ', 'm' => '75', 'p' => '55,50', 'on' => '1' );
$in['services'][]         = array( 'id' => 'kl', 'c' => 'x', 'n' => 'дубликат', 'm' => 60, 'p' => 1, 'on' => 1 );
$in['staff'][4]['cal']    = 'z@example.com';
$in['staff'][4]['s']['new1'] = '';
$in['staff'][4]['s']['ghost'] = 10;
$in['staff'][4]['step']   = 45;
$in['staff'][4]['img']    = 'javascript:alert(1)';
$in['off'][]              = array( 'from' => '2026-12-31', 'to' => '2026-12-30', 'who' => 'nobody' );
$in['off'][]              = array( 'from' => '2026-12-31', 'to' => '2026-12-30', 'who' => 'zd' );
$out                      = PFB_Config::sanitize( $in );
PFB_Config::set( $out );
$new = PFB_Config::service( 'new1' );
check( 'new service cleaned', 'Масаж с камъни' === $new['n'] && 75 === $new['m'] && 55.5 === $new['p'] );
check( 'duplicate id dropped', 'Класически масаж' === PFB_Config::service( 'kl' )['n'] && 16 === count( $out['services'] ) );
check( 'new colleague bookable for new service', array( 'zd' ) === PFB_Config::staff_for( 'new1', true ) );
check( 'empty own price uses base', 55.5 === PFB_Config::price( $new, 'zd' ) );
check( 'unknown service dropped from person', ! array_key_exists( 'ghost', PFB_Config::person( 'zd' )['s'] ) );
check( 'odd step reset to 30', 30 === PFB_Config::person( 'zd' )['step'] );
check( 'unsafe photo address dropped', '' === PFB_Config::person( 'zd' )['img'] );
check( 'days off: bad person dropped, range swapped', array( array( '2026-12-30', '2026-12-31' ) ) === PFB_Config::off_for( 'zd' ) );
PFB_Config::set( null );

/* --- booking --- */
check( 'phone 0884 025 333', '+359884025333' === PFB_Booking::phone( '0884 025 333' ) );
check( 'phone +359 88 9441210', '+359889441210' === PFB_Booking::phone( '+359 88 9441210' ) );
check( 'phone landline rejected', '' === PFB_Booking::phone( '032 123 456' ) );

list( $d, $e ) = PFB_Booking::validate( array( 'service' => 'mld', 'staff' => 'rm', 'date' => '2026-12-08', 'time' => '10:00', 'name' => 'Ив', 'phone' => '123', 'email' => 'x', 'agree' => false ) );
check( 'validate catches all', isset( $e['staff'], $e['name'], $e['phone'], $e['email'], $e['agree'] ) );
list( $d, $e ) = PFB_Booking::validate( array( 'service' => 'kl', 'staff' => 'any', 'date' => '2026-12-08', 'time' => '10:00', 'name' => ' Мария  <b>Петрова</b> ', 'phone' => '0888 123 456', 'email' => '', 'agree' => true ) );
check( 'validate ok', ! $e && 'Мария Петрова' === $d['name'] && '+359888123456' === $d['phone'] );

$ev = PFB_Booking::event( $d, PFB_Config::service( 'kl' ), $at( '2026-12-08 10:00' ), $at( '2026-12-08 11:00' ) );
check( 'event summary like Bookly', '***Мария Петрова Класически масаж +359888123456' === $ev['summary'] );
$evd = PFB_Booking::event( array( 'name' => 'М', 'phone' => '+359888123456', 'email' => 'm@x.bg', 'pkg' => false, 'areas' => array( 'Кръст' ), 'note' => 'болка' ), PFB_Config::service( 'reh' ), $at( '2026-12-10 10:00' ), $at( '2026-12-10 11:00' ), 50, $at( '2026-12-08 14:32' ) );
check( 'event notes: service, price, area, email, when booked', "Рехабилитация с преглед и лечение (60 мин.)\nЦена: 50 €\nЗона: Кръст\nОплакване: болка\n\nИмейл: m@x.bg\nЗаписан онлайн: вторник, 8 декември, 14:32 ч. (physiofix.bg)" === $evd['description'] && 'm@x.bg' === PFB_Booking::email_of( $evd ) );
check( 'event local time', '2026-12-08T10:00:00+02:00' === $ev['start']['dateTime'] );

$cq = PFB_Config::sanitize( array( 'services' => array(
	array( 'id' => 'a', 'c' => 'Рехабилитация', 'n' => 'Консултация', 'on' => true ),
	array( 'id' => 'b', 'c' => 'Мануален лимфен дренаж', 'n' => 'Дренаж при оток', 'on' => true, 'q' => true ),
	array( 'id' => 'c', 'c' => 'Рехабилитация', 'n' => 'Консултация', 'on' => true, 'q' => true, 'zq' => false ),
) ) );
check( 'pain area asked where the complaint is, but not for lymph or swelling; own choice kept', true === $cq['services'][0]['zq'] && false === $cq['services'][1]['zq'] && true === $cq['services'][1]['q'] && false === $cq['services'][2]['zq'] );
list( $dn ) = PFB_Booking::validate( array( 'service' => 'kl', 'note' => 'болка' ) );
check( 'no complaint kept for a massage', '' === $dn['note'] );
list( $dn ) = PFB_Booking::validate( array( 'service' => 'reh', 'note' => " Болка в  кръста\n<b>2 седмици</b> " ) );
$evn = PFB_Booking::event( $dn + array( 'name' => 'А', 'phone' => '+359888123456' ), PFB_Config::service( 'reh' ), $at( '2026-12-08 10:00' ), $at( '2026-12-08 11:00' ) );
check( 'complaint for a check-up goes into the event', 'Болка в кръста 2 седмици' === $dn['note'] && false !== strpos( $evn['description'], 'Оплакване: Болка в кръста 2 седмици' ) && ! empty( PFB_Config::service( 'reh' )['q'] ) && ! empty( PFB_Config::service( 'kon' )['q'] ) );

list( $da ) = PFB_Booking::validate( array( 'service' => 'reh', 'areas' => array( 'Коляно', 'Кръст', 'Корем', '<b>' ), 'note' => '' ) );
check( 'pain areas: only known ones, in the usual order', array( 'Кръст', 'Коляно' ) === $da['areas'] && "\nЗона: Кръст, Коляно" === PFB_Booking::complaint( $da ) );
list( $da ) = PFB_Booking::validate( array( 'service' => 'kl', 'areas' => array( 'Кръст' ) ) );
check( 'no pain areas for a massage', array() === $da['areas'] );
$cz = PFB_Config::get();
foreach ( $cz['staff'] as &$pz ) {
	if ( 'aa' === $pz['id'] ) {
		$pz['z'] = array( 'Кръст', 'Коляно', 'Нещо' );
	}
}
unset( $pz );
PFB_Config::set( $cz );
check( 'areas a person works with: unknown ones dropped', array( 'Кръст', 'Коляно' ) === PFB_Config::person( 'aa' )['z'] && array() === PFB_Config::person( 'rm' )['z'] );
check( 'pain area narrows the specialists, none ticked = all', array( 'rm', 'nk' ) === PFB_Config::staff_for( 'reh', false, 'Врат' ) && array( 'rm', 'nk', 'aa' ) === PFB_Config::staff_for( 'reh', false, 'Кръст' ) && array( 'rm', 'nk', 'aa' ) === PFB_Config::staff_for( 'reh' ) );
PFB_Config::set( null );
$rv  = function ( $end, $mail = 'a@b.bg', $pfb = '1' ) { return array( 'id' => $end, 'end' => array( 'dateTime' => $end ), 'extendedProperties' => array( 'private' => array( 'pfb' => $pfb, 'pfbEmail' => $mail ) ) ); };
$due = PFB_Booking::due_reviews( array( $rv( '2026-12-08T10:00:00+02:00' ), $rv( '2026-12-08T11:30:00+02:00' ), $rv( '2026-12-08T04:00:00+02:00' ), $rv( '2026-12-08T09:00:00+02:00', '' ), $rv( '2026-12-08T09:30:00+02:00', 'a@b.bg', '' ) ), $at( '2026-12-08 11:45' ) );
check( 'review email: an hour after the end, with email, online only, not days later', array( '2026-12-08T10:00:00+02:00' ) === array_column( $due, 'id' ) );

$row = PFB_Booking::from_event( array( 'id' => 'a', 'summary' => '***Нина Масаж Класически масаж/Цяло тяло - 60min +359895000000', 'start' => array( 'dateTime' => '2026-12-08T14:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-08T15:00:00+02:00' ) ) );
check( 'reads Bookly event phone', $row && '+359895000000' === $row['phone'] );
check( 'first name from Bookly title', 'Нина' === $row['name'] );
check( 'phone removed from title', 'Нина Масаж Класически масаж/Цяло тяло - 60min' === $row['title'] );
check( 'skips block without phone', null === PFB_Booking::from_event( array( 'summary' => 'не', 'start' => array( 'dateTime' => '2026-12-08T09:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-08T11:00:00+02:00' ) ) ) );
check( 'reads our event', '+359888123456' === PFB_Booking::from_event( $ev + array( 'id' => 'b' ) )['phone'] );

$tpl = 'Здравейте, {име}! Часът е утре, {дата}, от {час} ч. при {специалист}.';
check( 'message with name', 'Здравейте, Мария! Часът е утре, вторник, 8 декември, от 10:00 ч. при Ива Горняшка.' === PFB_Booking::message( $tpl, array( 'name' => 'Мария Петрова', 'date' => PFB_Booking::bg_date( $at( '2026-12-08 10:00' ) ), 'time' => '10:00', 'staff' => 'Ива Горняшка' ) ) );
check( 'message without name', 0 === strpos( PFB_Booking::message( $tpl, array( 'name' => '', 'date' => 'x', 'time' => 'y', 'staff' => 'z' ) ), 'Здравейте! ' ) );

/* --- Google client with a fake HTTP layer --- */
$pk = openssl_pkey_new( array( 'private_key_bits' => 2048 ) );
openssl_pkey_export( $pk, $pem );
$pub  = openssl_pkey_get_details( $pk )['key'];
$key  = array( 'client_email' => 'booking@test.iam.gserviceaccount.com', 'private_key' => $pem );
check( 'parse key ok', is_array( PFB_Google::parse_key( json_encode( $key ) ) ) );
check( 'parse key bad', is_string( PFB_Google::parse_key( '{"a":1}' ) ) );

$calls = array();
$http  = function ( $m, $url, $headers, $body ) use ( &$calls, $pub ) {
	$calls[] = array( $m, $url, $headers, $body );
	if ( false !== strpos( $url, 'oauth2' ) ) {
		parse_str( $body, $f );
		list( $h, $c, $s ) = explode( '.', $f['assertion'] );
		$ok = 1 === openssl_verify( "$h.$c", base64_decode( strtr( $s, '-_', '+/' ) ), $pub, 'sha256WithRSAEncryption' );
		return $ok ? array( 200, '{"access_token":"T","expires_in":3600}' ) : array( 400, '{"error_description":"bad sig"}' );
	}
	if ( false !== strpos( $url, 'freeBusy' ) ) {
		return array( 200, json_encode( array( 'calendars' => array(
			'a@x' => array( 'busy' => array( array( 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z' ) ) ),
			'b@x' => array( 'errors' => array( array( 'reason' => 'notFound' ) ) ),
		) ) ) );
	}
	return array( 403, '{"error":{"message":"Forbidden"}}' );
};
$g    = new PFB_Google( $key, $http );
// Google's short "Internal error" is tried again for reading, never for writing.
$saved = $calls;
$n500  = 0;
$flaky = function ( $m, $u, $h, $b ) use ( &$n500, $http ) {
	if ( false === strpos( $u, 'oauth2' ) && $n500 < 1 ) {
		$n500++;
		return array( 500, '{"error":{"message":"Internal error encountered."}}' );
	}
	return $http( $m, $u, $h, $b );
};
$gf = new PFB_Google( $key, $flaky );
check( 'Google 500 once: read tried again', is_array( $gf->busy( array( 'a@x' ), $now, $now->modify( '+1 day' ) )['a@x'] ) );
$n500 = 0;
$wrote = 0;
$gw = new PFB_Google( $key, function ( $m, $u, $h, $b ) use ( &$wrote, $flaky ) {
	if ( 'POST' === $m && false !== strpos( $u, '/events' ) ) {
		$wrote++;
	}
	return $flaky( $m, $u, $h, $b );
} );
try {
	$gw->insert( 'a@x', array( 'summary' => 'x' ) );
} catch ( RuntimeException $ex ) {
}
check( 'Google 500 on writing: not repeated', 1 === $wrote );
$calls = $saved;
$b    = $g->busy( array( 'a@x', 'b@x' ), $now, $now->modify( '+1 day' ) );
check( 'JWT signature valid and token used', 'Bearer T' === $calls[1][2]['Authorization'] );
check( 'freeBusy parsed', array( array( $at( '2026-12-08 10:00' ), $at( '2026-12-08 11:00' ) ) ) === $b['a@x'] );
check( 'not shared calendar reported', is_string( $b['b@x'] ) );
$threw = false;
try {
	$g->insert( 'a@x', $ev );
} catch ( RuntimeException $ex ) {
	$threw = false !== strpos( $ex->getMessage(), 'Forbidden' );
}
check( 'API error raised', $threw );
check( 'token reused', 1 === count( array_filter( $calls, function ( $c ) {
	return false !== strpos( $c[1], 'oauth2' );
} ) ) );

// "Add to my calendar".
$f   = $at( '2026-12-08 10:00' );
$ics = PFB_Booking::ics( array( 'id' => 'kl', 'n' => 'Класически масаж, 60 мин; тест' ), array( 'id' => 'rm', 'n' => 'Румен Михайлов' ), $f, $f + 3600 );
check( 'ics time in UTC', false !== strpos( $ics, "DTSTART:20261208T080000Z\r\n" ) && false !== strpos( $ics, "DTEND:20261208T090000Z\r\n" ) );
check( 'ics escapes commas and semicolons', false !== strpos( str_replace( "\r\n ", '', $ics ), 'масаж\, 60 мин\; тест' ) );
check( 'ics lines at most 75 bytes', max( array_map( 'strlen', explode( "\r\n", $ics ) ) ) <= 75 );
check( 'ics folding keeps letters whole', false !== mb_check_encoding( $ics, 'UTF-8' ) && false !== strpos( str_replace( "\r\n ", '', $ics ), 'Румен Михайлов' ) );
$g = PFB_Booking::gcal_url( array( 'id' => 'kl', 'n' => 'Класически масаж' ), array( 'id' => 'rm', 'n' => 'Румен Михайлов' ), $f, $f + 3600 );
check( 'google link dates', false !== strpos( $g, 'dates=20261208T080000Z%2F20261208T090000Z' ) );

// Waiting list.
$sl = array(
	'nk' => array( '2026-12-08' => array( '09:00', '13:00', '17:00' ), '2026-12-10' => array( '10:00' ) ),
	'ig' => array( '2026-12-08' => array( '11:00' ) ),
);
$w = array( 'staff' => 'any', 'until' => '2026-12-09', 'parts' => array(), 'before' => 0 );
check( 'wait: any staff up to the date', array( 'nk|2026-12-08|09:00', 'ig|2026-12-08|11:00', 'nk|2026-12-08|13:00', 'nk|2026-12-08|17:00' ) === PFB_Waitlist::candidates( $w, $sl, $tz ) );
check( 'wait: one specialist only', array( 'ig|2026-12-08|11:00' ) === PFB_Waitlist::candidates( array( 'staff' => 'ig' ) + $w, $sl, $tz ) );
check( 'wait: parts of the day', array( 'nk|2026-12-08|13:00', 'nk|2026-12-08|17:00' ) === PFB_Waitlist::candidates( array( 'parts' => array( 'pm', 'eve' ) ) + $w, $sl, $tz ) );
check( 'wait: only earlier than the booked time', array( 'nk|2026-12-08|09:00', 'ig|2026-12-08|11:00' ) === PFB_Waitlist::candidates( array( 'before' => $at( '2026-12-08 13:00' ), 'until' => '2026-12-30' ) + $w, $sl, $tz ) );
check( 'wait: only times that just opened', array( 'nk|2026-12-08|13:00' ) === PFB_Waitlist::opened( array( 'nk|2026-12-08|09:00', 'nk|2026-12-08|13:00' ), array( 'nk|2026-12-08|09:00' ) ) );
check( 'wait: 12:00 is afternoon, 16:00 evening', PFB_Waitlist::fits( '11:30', array( 'am' ) ) && PFB_Waitlist::fits( '12:00', array( 'pm' ) ) && PFB_Waitlist::fits( '16:00', array( 'eve' ) ) && ! PFB_Waitlist::fits( '15:30', array( 'eve' ) ) );
check( 'next visit: rehabilitation is a course, massage and lymph are not', PFB_Config::is_course( array( 'c' => 'Рехабилитация и кинезитерапия', 'n' => 'Консултация' ) ) && ! PFB_Config::is_course( array( 'c' => 'Масажи', 'n' => 'Спортен масаж' ) ) && ! PFB_Config::is_course( array( 'c' => 'Мануален лимфен дренаж', 'n' => 'Лимфен дренаж' ) ) && ! PFB_Config::is_course( null ) );
$reh = array_values( array_filter( PFB_Config::get()['services'], function ( $x ) { return PFB_Config::is_course( $x ); } ) );
$con = array_values( array_filter( $reh, function ( $x ) { return false !== mb_stripos( $x['n'], 'консултац' ); } ) );
check( 'next visit: after a consultation the treatment, after a treatment the same', $con && false === mb_stripos( PFB_Config::next_service( $con[0] )['n'], 'консултац' ) && PFB_Config::next_service( $con[0] )['c'] === $con[0]['c'] && $reh[0] === PFB_Config::next_service( $reh[0] ) || false !== mb_stripos( $reh[0]['n'], 'консултац' ) );
$h = PFB_Mail::html( 'T', "Здравейте, Мария!\n\nЗапишете тук:\nhttps://x.bg/a?b=1\n\nGoogle: https://x.bg/i?g=1\niPhone: https://x.bg/i\n\nСпрете: https://x.bg/s\n\nКога: утре\n\nБъдете здрави!\nЕкипът", array( 'https://x.bg/a?b=1' => array( 'Запишете час', 'go' ), 'https://x.bg/i' => array( 'iPhone', 'alt' ), 'https://x.bg/i?g=1' => array( 'Google', 'alt' ), 'https://x.bg/s' => array( 'спрете ги', 'link' ) ) );
check( 'html email: buttons instead of long links, the right one of two similar links, plain link kept in text', false !== strpos( $h, '>Запишете час</a>' ) && false !== strpos( $h, 'Запишете тук.' ) && false !== strpos( $h, 'href="https://x.bg/i?g=1" style="display:inline-block' ) && false !== strpos( $h, 'Спрете: <a href="https://x.bg/s"' ) && false === strpos( $h, '>https://x.bg/a' ) && false !== strpos( $h, '<strong>утре</strong>' ) && false !== strpos( $h, 'Здравейте, Мария!' ) );
check( 'massage reminder: massages (also hot stones), not rehabilitation or lymph', PFB_Config::is_massage( array( 'c' => 'Масажи', 'n' => 'Спортен масаж' ) ) && PFB_Config::is_massage( array( 'c' => 'Апаратни и естетични процедури', 'n' => 'Масаж с горещи камъни' ) ) && ! PFB_Config::is_massage( array( 'c' => 'Рехабилитация и кинезитерапия', 'n' => 'Консултация' ) ) && ! PFB_Config::is_massage( array( 'c' => 'Мануален лимфен дренаж', 'n' => 'Лимфен дренаж' ) ) );
check( 'phone: 088 and +359 are the same, foreign numbers with + or 00, nothing else', '+359888123456' === PFB_Booking::phone( '0888 123 456' ) && '+359888123456' === PFB_Booking::phone( '+359 888-123-456' ) && '+359888123456' === PFB_Booking::phone( '0888/123456' ) && '+447700900123' === PFB_Booking::phone( '+44 7700 900123' ) && '+447700900123' === PFB_Booking::phone( '0044 7700 900123' ) && '' === PFB_Booking::phone( '447700900123' ) && '' === PFB_Booking::phone( '+359 32 123 456' ) && '' === PFB_Booking::phone( '12345' ) );
check( 'phone in a calendar title: Bulgarian in any form, foreign only with + or 00, not prices or times', '+359888123456' === PFB_Booking::find_phone( '***Мария рехаб 0888 123 456' ) && '+359888123456' === PFB_Booking::find_phone( 'Мария +359888123456 40лв' ) && '+491512345678' === PFB_Booking::find_phone( 'John +49 151 2345678 масаж' ) && '' === PFB_Booking::find_phone( 'Иван масаж 60 мин 40 € 17:30' ) && '' === PFB_Booking::find_phone( 'John 447700900123' ) );
$clients = array( '+359888123456' => array( 'e' => 'maria@test.bg', 'n' => 'Мария Иванова' ) );
$evs = PFB_Booking::adopt( array(
	array( 'id' => 'm1', 'summary' => 'Мария +359 888 123 456 рехаб', 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ) ),
	array( 'id' => 'm2', 'summary' => 'Петър 0899 111 222 масаж', 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ) ),
	array( 'id' => 'm3', 'summary' => 'Ана 0877 111 222', 'description' => 'Имейл: ana@test.bg', 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ) ),
	array( 'id' => 'm4', 'summary' => 'ПОЧИВКА', 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ) ),
), $clients, '' );
$albert = 'aa';
$pv = function ( $i ) use ( $evs ) { return $evs[ $i ]['extendedProperties']['private'] ?? array(); };
check( 'hand-written times: known phone or "Имейл:" become system times, others stay as they are', 'maria@test.bg' === ( $pv( 0 )['pfbEmail'] ?? '' ) && 'Мария Иванова' === $pv( 0 )['pfbName'] && PFB_Config::is_course( PFB_Config::service( $pv( 0 )['pfbSvc'] ) ) && array() === $pv( 1 ) && 'ana@test.bg' === ( $pv( 2 )['pfbEmail'] ?? '' ) && array() === $pv( 3 ) && PFB_Config::is_course( PFB_Config::service( PFB_Booking::guess_service( 'Мария 0888 рехаб', PFB_Config::staff_for( 'reh' )[0] ?? '' ) ) ) && 1 === count( PFB_Booking::due_reminders( array( $evs[0] + array( 'created' => '2026-12-01T10:00:00Z' ) ), $at( '2026-12-08 11:00' ) ) ) );
check( 'no service in the title: the one from earlier visits if only rehabilitation or only massage, else general', 'reh' === PFB_Booking::past_service( array( 'r' => 'reh' ) ) && 'sp' === PFB_Booking::past_service( array( 'm' => 'sp' ) ) && '' === PFB_Booking::past_service( array( 'r' => 'reh', 'm' => 'sp' ) ) && '' === PFB_Booking::past_service( null ) && 'reh' === ( PFB_Booking::adopt( array( array( 'summary' => 'Мария 0888 123 456', 'start' => array( 'dateTime' => '2026-12-09T10:00:00+02:00' ), 'end' => array( 'dateTime' => '2026-12-09T11:00:00+02:00' ) ) ), array( '+359888123456' => array( 'e' => 'm@t.bg', 'n' => 'Мария', 'r' => 'reh' ) ), '' )[0]['extendedProperties']['private']['pfbSvc'] ) );
$cl = array( '+359888123456' => array( 'e' => 'm@t.bg', 'n' => 'Мария Иванова Петрова', 'r' => 'reh', 'm' => 'sp', 'news' => 1796000000 ), '+359888000000' => array( 'e' => 'x@t.bg', 'n' => 'Иван' ), '+447700900123' => array( 'e' => 'j@t.uk', 'n' => '=HYPERLINK()', 'm' => 'sp', 'news' => 1796000000 ) );
$sub = PFB_News::subscribers( $cl );
$ct  = PFB_News::contact( $sub['+359888123456'], 7 );
$csv = PFB_News::csv( $sub );
check( 'newsletter: only people who ticked the box; groups and names for Brevo; safe CSV', 2 === count( $sub ) && 'рехабилитация, масаж' === PFB_News::groups( $cl['+359888123456'] ) && 'масаж' === PFB_News::groups( $cl['+447700900123'] ) && 'Мария' === $ct['attributes']['FIRSTNAME'] && 'Иванова Петрова' === $ct['attributes']['LASTNAME'] && array( 7 ) === $ct['listIds'] && ! isset( PFB_News::contact( $sub['+359888123456'], 7, true )['attributes']['PFB_USLUGI'] ) && false !== strpos( $csv, '"\'=HYPERLINK()"' ) && false !== strpos( $csv, '"+447700900123"' ) && false === strpos( $csv, 'x@t.bg' ) );
$v = PFB_Booking::validate( array( 'name' => 'Мария Иванова', 'phone' => '0888123456', 'email' => '', 'agree' => 1, 'news' => 1, 'service' => 'reh', 'staff' => 'any', 'date' => '2026-12-09', 'time' => '10:00' ) );
check( 'newsletter box without an email: asks for the email', isset( $v[1]['news'] ) || isset( $v['errors']['news'] ) || ( is_array( $v ) && false !== strpos( json_encode( $v, JSON_UNESCAPED_UNICODE ), 'Попълнете имейл' ) ) );
list( $ir, $is ) = PFB_News::parse( "\xEF\xBB\xBFFirst name;Last name;Phone;Email\nМария;Иванова;0888 123 456;Maria@Abv.bg\nИван;;0899111222;\n;;;john@x.co.uk\n" );
list( $ir2 ) = PFB_News::parse( "Име и фамилия,Телефон,Имейл\n\"Петрова, Ана\",+44 7700 900123,ana@t.bg\n" );
check( 'import from the old platform: columns by name, ; or , , phone in one form, rows without email skipped', 2 === count( $ir ) && 1 === $is && array( 'e' => 'maria@abv.bg', 'n' => 'Мария Иванова', 'p' => '+359888123456' ) === $ir[0] && '' === $ir[1]['p'] && 'Петрова, Ана' === $ir2[0]['n'] && '+447700900123' === $ir2[0]['p'] && 1 === count( PFB_News::subscribers( array( '+1' => array( 'e' => 'a@b.bg', 'news' => 1 ), 'mail:a@b.bg' => array( 'e' => 'a@b.bg', 'news' => 1 ) ) ) ) );
$gap = array( 'rm' => array( array( $at( '2026-12-09 09:00' ), $at( '2026-12-09 13:30' ) ), array( $at( '2026-12-09 14:00' ), $at( '2026-12-09 20:00' ) ) ) );
$one = array( 'rm' => array( 'hours' => array_fill( 0, 7, array( array( '09:00', '20:00' ) ) ), 'step' => 60, 'off' => array(), 'extra' => array() ) );
$g30 = PFB_Availability::slots( $gap, 30, new DateTimeImmutable( '2026-12-08 18:00', $tz ), 2, 0, $one );
$g60 = PFB_Availability::slots( $gap, 60, new DateTimeImmutable( '2026-12-08 18:00', $tz ), 2, 0, $one );
check( 'step 60: a 30-min service fits the half hour 13:30–14:00 next to other times; 60-min services stay on the hour', array( '13:30' ) === ( $g30['rm']['2026-12-09'] ?? null ) && ! isset( $g60['rm']['2026-12-09'] ) );
$free = array( 'rm' => array( array( $at( '2026-12-09 09:00' ), $at( '2026-12-09 10:00' ) ), array( $at( '2026-12-09 11:00' ), $at( '2026-12-09 20:00' ) ) ) );
$f30  = PFB_Availability::slots( $free, 30, new DateTimeImmutable( '2026-12-08 18:00', $tz ), 2, 0, $one );
check( 'step 60: a free whole hour is offered on the hour only, not split into half hours', array( '10:00' ) === ( $f30['rm']['2026-12-09'] ?? null ) );

// Editable email texts: the originals give exactly the letters sent before.
$tv = array( 'име' => 'Мария', 'специалист' => 'Румен', 'преди' => 'три седмици' );
check( 'texts: original "Как сте?" unchanged', "Здравейте, Мария!\n\nМинаха около три седмици от посещението ви в PhysioFix при Румен. Как се чувствате?\n\nАко болката се връща или искате да продължите с лечението и упражненията, може да запишете час онлайн или на 0884 025 333:\nhttps://x.bg/a\n\nАко вече сте добре – чудесно, радваме се за вас!\n\nБъдете здрави!\nЕкипът на PhysioFix" === PFB_Texts::body( 'recall', 'Мария', $tv, 'https://x.bg/a', "\n" ) );
check( 'texts: original confirmation frame', "Здравейте, Мария!\n\nЗаписахме ви час в PhysioFix:\n\nУслуга: X\n\nДо скоро!\nЕкипът на PhysioFix" === PFB_Texts::body( 'book', 'Мария', $tv, 'Услуга: X' ) );
check( 'texts: no specialist drops "при {специалист}"', 'Минаха около три седмици от масажа ви в PhysioFix.' === PFB_Texts::fill( 'Минаха около {преди} от масажа ви в PhysioFix при {специалист}.', array( 'преди' => 'три седмици' ) ) );
check( 'texts: no link, no colon left', false === strpos( PFB_Texts::body( 'recall', '', $tv, '', "\n" ), '333:' ) && 0 === strpos( PFB_Texts::body( 'recall', '', $tv, '', "\n" ), "Здравейте!\n\n" ) );
check( 'texts: subject with time', 'Напомняне: утре в 10:00 ч. в PhysioFix' === PFB_Texts::subject( 'remind', array( 'час' => '10:00' ) ) );
PFB_Texts::$saved = PFB_Texts::clean( array( 'book' => array( 'subj' => "  Часът ви,\n {име}  ", 'intro' => 'Записахме ви час.', 'outro' => "Носете удобни дрехи <b>моля</b>.\r\n\r\n\r\n\r\nДо скоро!" ), 'remind' => array( 'intro' => 'Напомняме ви за часа утре в PhysioFix:' ) ) );
check( 'texts: edited ones stored, originals not', isset( PFB_Texts::$saved['book']['intro'] ) && ! isset( PFB_Texts::$saved['remind'] ) && ! isset( PFB_Texts::$saved['book']['subj_x'] ) );
check( 'texts: edited subject cleaned and filled', 'Часът ви, Мария' === PFB_Texts::subject( 'book', $tv ) );
check( 'texts: edited letter, tags removed, details kept', "Здравейте, Мария!\n\nЗаписахме ви час.\n\nУслуга: X\n\nНосете удобни дрехи моля.\n\nДо скоро!\nЕкипът на PhysioFix" === PFB_Texts::body( 'book', 'Мария', $tv, 'Услуга: X' ) );
check( 'texts: an emptied field falls back to the original', 'Напомняме ви за часа утре в PhysioFix:' === PFB_Texts::get( 'remind' )['intro'] );
PFB_Texts::$saved = null;

// Black list.
PFB_Block::$mem = array();
$T0 = 1800000000;
$r1 = PFB_Block::mark( 'e1', '0888 123 456', 'Ana@X.bg', 'Ана', $T0, true, 2, $T0 );
check( 'block: one miss, not blocked', 1 === $r1['count'] && ! $r1['blocked'] );
$r2 = PFB_Block::mark( 'e2', '+359888123456', '', 'Ана', $T0, true, 2, $T0 + 10 );
check( 'block: second miss (other spelling) blocks', 2 === $r2['count'] && $r2['blocked'] );
check( 'block: found by phone in any form', (bool) PFB_Block::hit( '00359 888 123 456', '' ) );
check( 'block: found by email', (bool) PFB_Block::hit( '', 'ana@x.bg' ) );
check( 'block: other people not blocked', ! PFB_Block::hit( '0888 999 999', 'b@x.bg' ) );
check( 'block: one row per person', 1 === count( PFB_Block::people() ) );
PFB_Block::remove( '+359888123456', $T0 + 20 );
check( 'block: removed by phone, email too', ! PFB_Block::hit( '0888123456', 'ana@x.bg' ) );
check( 'block: count starts again after unblock', 0 === PFB_Block::count( '0888123456', '', $T0 + 30 ) );
$r3 = PFB_Block::mark( 'e3', '0888123456', '', 'Ана', $T0, true, 2, $T0 + 40 );
check( 'block: one new miss after unblock does not block', 1 === $r3['count'] && ! $r3['blocked'] );
PFB_Block::mark( 'e3', '0888123456', '', 'Ана', $T0, false, 2, $T0 + 50 );
check( 'block: unmarking takes the miss back', 0 === PFB_Block::count( '0888123456', '', $T0 + 60 ) );
PFB_Block::mark( 'e4', '0877 111 222', '', 'Иво', $T0, true, 0, $T0 );
PFB_Block::mark( 'e5', '0877 111 222', '', 'Иво', $T0, true, 0, $T0 );
check( 'block: limit 0 never blocks by itself', ! PFB_Block::hit( '0877111222', '' ) );
check( 'block: manual add needs a phone or email', ! PFB_Block::add( '12', 'nope', 'X' ) && PFB_Block::add( '0899 000 111', '', 'Петя' ) && PFB_Block::hit( '+359899000111', '' ) );
check( 'block: misses older than a year do not count', 0 === PFB_Block::count( '0877111222', '', $T0 + 366 * 86400 ) );
PFB_Block::$mem = null;

echo $fail ? "\n$fail of $n failed\n" : "All $n tests passed\n";
exit( $fail ? 1 : 0 );
