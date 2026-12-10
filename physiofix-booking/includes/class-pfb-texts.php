<?php
/**
 * The clinic's own words in the client emails. Each email has a subject, an opening text and a
 * closing text that can be changed in "Записвания → Текстове на имейлите"; the details of the
 * time (service, specialist, date, price, address) and the buttons are always added by the plugin,
 * so they cannot be lost by an edit. An empty field means the original text.
 */
defined( 'ABSPATH' ) || defined( 'PFB_TESTING' ) || exit;

class PFB_Texts {

	const OPT  = 'pfb_texts';
	const SIGN = 'Екипът на PhysioFix';

	/** Saved texts for the tests (no WordPress there). */
	public static $saved = null;

	/** key => [ title, when it goes, what the plugin adds between the two texts ] */
	public static function emails() {
		return array(
			'book'     => array( 'Потвърждение на час', 'Веднага след онлайн записване.', 'услуга, специалист, дата и час, цена, адрес, бутони „Google Календар“, „iPhone / Outlook“ и „Отмяна или промяна“' ),
			'remind'   => array( 'Напомняне за часа', 'В деня преди часа, след 10:00.', 'услуга, специалист, дата и час, адрес и бутон „Отмяна или промяна“' ),
			'recall'   => array( '„Как сте?“ след рехабилитация', 'Около 3 седмици след последния час, ако няма записан нов.', 'бутон „Запишете час“' ),
			'recall_m' => array( 'Напомняне за масаж', 'Около 2 седмици след масажа, ако няма записан нов.', 'бутон „Запишете масаж“' ),
		);
	}

	/** The original texts. */
	public static function defaults() {
		return array(
			'book'     => array(
				'subj'  => 'Вашият час в PhysioFix – {кога}',
				'intro' => 'Записахме ви час в PhysioFix:',
				'outro' => 'До скоро!',
			),
			'remind'   => array(
				'subj'  => 'Напомняне: утре в {час} ч. в PhysioFix',
				'intro' => 'Напомняме ви за часа утре в PhysioFix:',
				'outro' => 'До скоро!',
			),
			'recall'   => array(
				'subj'  => 'Как сте след посещението в PhysioFix?',
				'intro' => "Минаха около {преди} от посещението ви в PhysioFix при {специалист}. Как се чувствате?\n\nАко болката се връща или искате да продължите с лечението и упражненията, може да запишете час онлайн или на 0884 025 333:",
				'outro' => "Ако вече сте добре – чудесно, радваме се за вас!\n\nБъдете здрави!",
			),
			'recall_m' => array(
				'subj'  => 'Време ли е за следващия масаж?',
				'intro' => "Минаха около {преди} от масажа ви в PhysioFix при {специалист}.\n\nРедовният масаж поддържа мускулите отпуснати и помага да не се връщат схващанията и болките. Ако искате да запишете следващия, може онлайн или на 0884 025 333:",
				'outro' => 'Бъдете здрави!',
			),
		);
	}

	/** Words in braces that are replaced, with what they mean. */
	public static function words() {
		return array(
			'{име}'        => 'името на клиента',
			'{услуга}'     => 'услугата',
			'{специалист}' => 'специалистът',
			'{кога}'       => 'датата и часът, напр. „петък, 12 декември, 10:00 ч.“',
			'{час}'        => 'само часът, напр. „10:00“',
			'{преди}'      => 'колко време е минало, напр. „три седмици“',
		);
	}

	/** The texts in use: the saved ones, the original where a field was left empty. */
	public static function get( $key ) {
		$all   = function_exists( 'get_option' ) ? get_option( self::OPT ) : self::$saved;
		$saved = is_array( $all ) && isset( $all[ $key ] ) && is_array( $all[ $key ] ) ? $all[ $key ] : array();
		$out   = array();
		foreach ( self::defaults()[ $key ] as $f => $v ) {
			$t         = isset( $saved[ $f ] ) ? trim( str_replace( "\r", '', (string) $saved[ $f ] ) ) : '';
			$out[ $f ] = '' !== $t ? $t : $v;
		}
		return $out;
	}

	/** Cleans what was typed in the admin page: plain text only, at most 2000 characters a field. */
	public static function clean( array $in ) {
		$out = array();
		foreach ( self::defaults() as $key => $def ) {
			foreach ( $def as $f => $v ) {
				$t = isset( $in[ $key ][ $f ] ) ? (string) $in[ $key ][ $f ] : '';
				$t = trim( preg_replace( "/\n{3,}/", "\n\n", str_replace( "\r", '', ( function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $t ) : strip_tags( $t ) ) ) ) );
				if ( 'subj' === $f ) {
					$t = preg_replace( '/\s+/u', ' ', $t );
				}
				$t = mb_substr( $t, 0, 'subj' === $f ? 150 : 2000 );
				// The original text is not stored: a later version may improve it.
				if ( '' !== $t && $t !== $v ) {
					$out[ $key ][ $f ] = $t;
				}
			}
		}
		return $out;
	}

	/** Puts the values in place of {име}, {специалист} …; "при {специалист}" goes away when there is none. */
	public static function fill( $text, array $vars ) {
		foreach ( self::words() as $w => $label ) {
			$v = trim( (string) ( $vars[ trim( $w, '{}' ) ] ?? '' ) );
			if ( '' === $v ) {
				$text = preg_replace( '/[ \t]*(?:(?<!\S)(?:при|с|за|на)[ \t]+)?' . preg_quote( $w, '/' ) . '/u', '', $text );
			} else {
				$text = str_replace( $w, $v, $text );
			}
		}
		return preg_replace( '/[ \t]+([.,!?:])/u', '$1', $text );
	}

	public static function subject( $key, array $vars ) {
		return self::fill( self::get( $key )['subj'], $vars );
	}

	/**
	 * The whole letter: greeting, opening text, what the plugin adds ($middle), closing text and
	 * the signature. $glue "\n" keeps $middle in the opening's last paragraph (a link right after
	 * "…на 0884 025 333:" becomes a button there).
	 */
	public static function body( $key, $name, array $vars, $middle = '', $glue = "\n\n" ) {
		$t     = self::get( $key );
		$intro = self::fill( $t['intro'], $vars );
		if ( '' === $middle && "\n" === $glue ) {
			$intro = preg_replace( '/:\s*$/u', '.', $intro );
		}
		$outro = self::fill( $t['outro'], $vars );
		return 'Здравейте' . ( '' !== trim( (string) $name ) ? ', ' . trim( $name ) : '' ) . "!\n\n"
			. $intro . ( '' !== $middle ? $glue . $middle : '' )
			. "\n\n" . ( '' !== $outro ? $outro . "\n" : '' ) . self::SIGN;
	}
}
