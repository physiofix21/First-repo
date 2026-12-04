<?php
/**
 * Services, staff and opening hours.
 *
 * Calendar IDs are NOT kept here: they are entered in the WordPress admin
 * (Настройки → PhysioFix записване), so no private address lives in code.
 */
if ( ! defined( 'ABSPATH' ) && ! defined( 'PFB_TESTING' ) ) {
	exit;
}

class PFB_Config {

	/** Minutes between possible start times. */
	const STEP = 30;

	/** Time zone of the clinic. */
	const TZ = 'Europe/Sofia';

	/**
	 * Opening hours per weekday (0 = Sunday … 6 = Saturday), as [open, close] in "H:i".
	 * A day set to null is closed.
	 */
	public static function hours() {
		$h = array(
			0 => array( '10:00', '19:00' ),
			1 => array( '08:00', '20:00' ),
			2 => array( '08:00', '20:00' ),
			3 => array( '08:00', '20:00' ),
			4 => array( '08:00', '20:00' ),
			5 => array( '08:00', '20:00' ),
			6 => array( '09:00', '19:00' ),
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'pfb_hours', $h ) : $h;
	}

	/**
	 * Services grouped by category. m = minutes, p = price €, pr = price at Румен Михайлов.
	 */
	public static function services() {
		$s = array(
			array(
				'c'     => 'Рехабилитация и кинезитерапия',
				'items' => array(
					array( 'id' => 'reh', 'n' => 'Рехабилитация с преглед и лечение', 'm' => 60, 'p' => 40, 'pr' => 50 ),
					array( 'id' => 'kon', 'n' => 'Консултация', 'm' => 30, 'p' => 30, 'pr' => 35 ),
				),
			),
			array(
				'c'     => 'Масажи',
				'items' => array(
					array( 'id' => 'kl', 'n' => 'Класически масаж', 'm' => 60, 'p' => 40, 'pr' => 50 ),
					array( 'id' => 'lech', 'n' => 'Лечебен масаж на гръб', 'm' => 60, 'p' => 40, 'pr' => 50 ),
					array( 'id' => 'lech2', 'n' => 'Лечебен масаж на цяло тяло', 'm' => 90, 'p' => 60 ),
					array( 'id' => 'sp', 'n' => 'Спортен масаж', 'm' => 60, 'p' => 40, 'pr' => 50 ),
					array( 'id' => 'dt', 'n' => 'Дълбокотъканен масаж', 'm' => 60, 'p' => 40 ),
					array( 'id' => 'rel', 'n' => 'Релаксиращ масаж', 'm' => 60, 'p' => 40 ),
					array( 'id' => 'chs', 'n' => 'Частичен масаж (гръб или крака)', 'm' => 30, 'p' => 30 ),
					array( 'id' => 'ac', 'n' => 'Антицелулитен масаж', 'm' => 40, 'p' => 35 ),
					array( 'id' => 'acp', 'n' => 'Антицелулитен масаж + пресотерапия', 'm' => 60, 'p' => 42 ),
					array( 'id' => 'mld', 'n' => 'Мануален лимфен дренаж', 'm' => 60, 'p' => 40 ),
				),
			),
			array(
				'c'     => 'Апаратни и естетични процедури',
				'items' => array(
					array( 'id' => 'pres', 'n' => 'Пресотерапия с компресионни ботуши', 'm' => 30, 'p' => 20 ),
					array( 'id' => 'sw', 'n' => 'Радиална шокуейв терапия', 'm' => 30, 'p' => 30 ),
					array( 'id' => 'oe', 'n' => 'Остеоестетика на лице', 'm' => 90, 'p' => 75 ),
				),
			),
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'pfb_services', $s ) : $s;
	}

	/** Staff who take online bookings, and the services each one does. */
	public static function staff() {
		$mas = array( 'kl', 'lech', 'lech2', 'sp', 'dt', 'rel', 'chs', 'ac', 'acp', 'pres' );
		$img = 'https://physiofix.bg/wp-content/uploads/';
		$s   = array(
			array(
				'id'  => 'rm',
				'n'   => 'Румен Михайлов',
				'r'   => 'Специалист рехабилитация, основател',
				'img' => $img . '2025/10/6A0A8703-scaled-1-1-683x1024.jpg',
				's'   => array( 'reh', 'kon', 'kl', 'lech', 'sp', 'sw' ),
			),
			array(
				'id'  => 'nk',
				'n'   => 'Никола Къев',
				'r'   => 'Рехабилитация, масажи и лимфен дренаж',
				'img' => $img . '2025/10/6A0A8734-scaled-1-1-682x1024.jpg',
				's'   => array_merge( array( 'reh', 'kon', 'mld', 'sw' ), $mas ),
			),
			array(
				'id'  => 'aa',
				'n'   => 'Алберт Албаадж',
				'r'   => 'Рехабилитация и масажи',
				'img' => $img . '2026/04/pixelcut-export-scaled-e17611246016960-fixedsize-683x1024.png',
				's'   => array_merge( array( 'reh', 'kon' ), $mas ),
			),
			array(
				'id'  => 'ig',
				'n'   => 'Ива Горняшка',
				'r'   => 'Масажи и остеоестетика на лице',
				'img' => $img . '2025/10/6A0A9979-копие-1-scaled-e1777037532359-263x300.jpg',
				's'   => array_merge( $mas, array( 'oe' ) ),
			),
			array(
				'id'  => 'zd',
				'n'   => 'Златка Димитрова',
				'r'   => 'Специалист масажи',
				'img' => '',
				's'   => $mas,
			),
		);
		return function_exists( 'apply_filters' ) ? apply_filters( 'pfb_staff', $s ) : $s;
	}

	public static function service( $id ) {
		foreach ( self::services() as $g ) {
			foreach ( $g['items'] as $it ) {
				if ( $it['id'] === $id ) {
					$it['c'] = $g['c'];
					return $it;
				}
			}
		}
		return null;
	}

	public static function person( $id ) {
		foreach ( self::staff() as $p ) {
			if ( $p['id'] === $id ) {
				return $p;
			}
		}
		return null;
	}

	/** Staff ids who do this service. */
	public static function staff_for( $service_id ) {
		$out = array();
		foreach ( self::staff() as $p ) {
			if ( in_array( $service_id, $p['s'], true ) ) {
				$out[] = $p['id'];
			}
		}
		return $out;
	}

	/** Price for a service at a given person. */
	public static function price( $service, $staff_id ) {
		return ( 'rm' === $staff_id && ! empty( $service['pr'] ) ) ? $service['pr'] : $service['p'];
	}
}
