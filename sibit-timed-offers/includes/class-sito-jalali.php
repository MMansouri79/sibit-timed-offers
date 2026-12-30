<?php
/**
 * Jalali (Solar Hijri) calendar conversion and admin display helpers.
 *
 * Conversion algorithm adapted from jalaali-js by Behrang Noruzi Niya (MIT).
 * See assets/js/jalali-LICENSE.txt for the license notice.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Presentation/input layer for Jalali dates. Internal storage stays Unix UTC timestamps.
 */
class SITO_Jalali {

	const MIN_YEAR = 1;
	const MAX_YEAR = 3177;

	/**
	 * Truncating integer division (like JavaScript's ~~(a / b)).
	 *
	 * @param int $a Numerator.
	 * @param int $b Denominator.
	 * @return int
	 */
	private static function div( $a, $b ) {
		return intdiv( (int) $a, (int) $b );
	}

	/**
	 * Remainder matching JavaScript's % for negative values.
	 *
	 * @param int $a Numerator.
	 * @param int $b Denominator.
	 * @return int
	 */
	private static function mod( $a, $b ) {
		return (int) $a - self::div( $a, $b ) * (int) $b;
	}

	/**
	 * Jalali year information.
	 *
	 * @param int $jy Jalali year.
	 * @return array{leap:int,gy:int,march:int}
	 */
	private static function jal_cal( $jy ) {
		$jy     = (int) $jy;
		$breaks = array( -61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178 );
		$bl     = count( $breaks );
		$gy     = $jy + 621;
		$leap_j = -14;
		$jp     = $breaks[0];
		$jump   = 0;
		$jm     = 0;
		for ( $i = 1; $i < $bl; $i++ ) {
			$jm   = $breaks[ $i ];
			$jump = $jm - $jp;
			if ( $jy < $jm ) {
				break;
			}
			$leap_j = $leap_j + self::div( $jump, 33 ) * 8 + self::div( self::mod( $jump, 33 ), 4 );
			$jp     = $jm;
		}
		$n = $jy - $jp;
		$leap_j = $leap_j + self::div( $n, 33 ) * 8 + self::div( self::mod( $n, 33 ) + 3, 4 );
		if ( 4 === self::mod( $jump, 33 ) && $jump - $n === 4 ) {
			++$leap_j;
		}
		$leap_g = self::div( $gy, 4 ) - self::div( ( self::div( $gy, 100 ) + 1 ) * 3, 4 ) - 150;
		$march  = 20 + $leap_j - $leap_g;

		if ( $jump - $n < 6 ) {
			$n = $n - $jump + self::div( $jump + 4, 33 ) * 33;
		}
		$leap = self::mod( self::mod( $n + 1, 33 ) - 1, 4 );
		if ( -1 === $leap ) {
			$leap = 4;
		}
		return array(
			'leap'  => $leap,
			'gy'    => $gy,
			'march' => $march,
		);
	}

	/**
	 * Gregorian date to Julian day number.
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month.
	 * @param int $gd Gregorian day.
	 * @return int
	 */
	private static function g2d( $gy, $gm, $gd ) {
		$d = self::div( ( (int) $gy + self::div( (int) $gm - 8, 6 ) + 100100 ) * 1461, 4 )
			+ self::div( 153 * self::mod( (int) $gm + 9, 12 ) + 2, 5 )
			+ (int) $gd - 34840408;
		return $d - self::div( self::div( (int) $gy + 100100 + self::div( (int) $gm - 8, 6 ), 100 ) * 3, 4 ) + 752;
	}

	/**
	 * Julian day number to Gregorian date.
	 *
	 * @param int $jdn Julian day number.
	 * @return array{gy:int,gm:int,gd:int}
	 */
	private static function d2g( $jdn ) {
		$j = 4 * (int) $jdn + 139361631;
		$j = $j + self::div( self::div( 4 * (int) $jdn + 183187720, 146097 ) * 3, 4 ) * 4 - 3908;
		$i = self::div( self::mod( $j, 1461 ), 4 ) * 5 + 308;
		$gd = self::div( self::mod( $i, 153 ), 5 ) + 1;
		$gm = self::mod( self::div( $i, 153 ), 12 ) + 1;
		$gy = self::div( $j, 1461 ) - 100100 + self::div( 8 - $gm, 6 );
		return array(
			'gy' => $gy,
			'gm' => $gm,
			'gd' => $gd,
		);
	}

	/**
	 * Whether a Jalali year is in the supported range.
	 *
	 * @param int $jy Jalali year.
	 * @return bool
	 */
	public static function valid_year( $jy ) {
		$jy = (int) $jy;
		return $jy >= self::MIN_YEAR && $jy <= self::MAX_YEAR;
	}

	/**
	 * Whether a Jalali year is a leap year.
	 *
	 * @param int $jy Jalali year.
	 * @return bool
	 */
	public static function is_leap_year( $jy ) {
		$jy = (int) $jy;
		if ( ! self::valid_year( $jy ) ) {
			return false;
		}
		$cal = self::jal_cal( $jy );
		return 0 === $cal['leap'];
	}

	/**
	 * Number of days in a Jalali month.
	 *
	 * @param int $jy Jalali year.
	 * @param int $jm Jalali month (1-12).
	 * @return int 0 when invalid.
	 */
	public static function month_length( $jy, $jm ) {
		$jy = (int) $jy;
		$jm = (int) $jm;
		if ( ! self::valid_year( $jy ) || $jm < 1 || $jm > 12 ) {
			return 0;
		}
		if ( $jm <= 6 ) {
			return 31;
		}
		if ( $jm <= 11 ) {
			return 30;
		}
		return self::is_leap_year( $jy ) ? 30 : 29;
	}

	/**
	 * Validate a Jalali date.
	 *
	 * @param int $jy Jalali year.
	 * @param int $jm Jalali month.
	 * @param int $jd Jalali day.
	 * @return bool
	 */
	public static function is_valid_date( $jy, $jm, $jd ) {
		$jy = (int) $jy;
		$jm = (int) $jm;
		$jd = (int) $jd;
		if ( ! self::valid_year( $jy ) || $jm < 1 || $jm > 12 ) {
			return false;
		}
		return $jd >= 1 && $jd <= self::month_length( $jy, $jm );
	}

	/**
	 * Convert a validated Jalali date to Gregorian [year, month, day].
	 *
	 * @param int $jy Jalali year.
	 * @param int $jm Jalali month.
	 * @param int $jd Jalali day.
	 * @return array{0:int,1:int,2:int}|false
	 */
	public static function to_gregorian( $jy, $jm, $jd ) {
		if ( ! self::is_valid_date( $jy, $jm, $jd ) ) {
			return false;
		}
		$jy  = (int) $jy;
		$jm  = (int) $jm;
		$jd  = (int) $jd;
		$cal = self::jal_cal( $jy );
		$jdn = self::g2d( $cal['gy'], 3, $cal['march'] ) + ( $jm - 1 ) * 31 - self::div( $jm, 7 ) * ( $jm - 7 ) + $jd - 1;
		$g   = self::d2g( $jdn );
		return array( (int) $g['gy'], (int) $g['gm'], (int) $g['gd'] );
	}

	/**
	 * Convert a valid Gregorian date to Jalali [year, month, day].
	 *
	 * @param int $gy Gregorian year.
	 * @param int $gm Gregorian month.
	 * @param int $gd Gregorian day.
	 * @return array{0:int,1:int,2:int}|false
	 */
	public static function from_gregorian( $gy, $gm, $gd ) {
		$gy = (int) $gy;
		$gm = (int) $gm;
		$gd = (int) $gd;
		if ( $gy < 1 || $gy > 9999 || ! checkdate( $gm, $gd, $gy ) ) {
			return false;
		}
		$jdn = self::g2d( $gy, $gm, $gd );
		$jy  = $gy - 621;
		if ( ! self::valid_year( $jy ) ) {
			return false;
		}
		$cal   = self::jal_cal( $jy );
		$jdn1f = self::g2d( $cal['gy'], 3, $cal['march'] );
		$k     = $jdn - $jdn1f;
		if ( $k >= 0 ) {
			if ( $k <= 185 ) {
				return array( $jy, 1 + self::div( $k, 31 ), self::mod( $k, 31 ) + 1 );
			}
			$k -= 186;
		} else {
			--$jy;
			$k += 179;
			if ( 1 === $cal['leap'] ) {
				++$k;
			}
		}
		return array( $jy, 7 + self::div( $k, 30 ), self::mod( $k, 30 ) + 1 );
	}

	/**
	 * Convert Persian/Arabic-Indic digits to ASCII digits.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function normalize_digits( $value ) {
		$value = (string) $value;
		$map   = array(
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
			'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
			'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			'٫' => '.',
		);
		return strtr( $value, $map );
	}

	/**
	 * Convert ASCII digits to Persian digits for admin display.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function to_persian_digits( $value ) {
		return strtr(
			(string) $value,
			array(
				'0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
				'5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
			)
		);
	}

	/**
	 * Build a UTC Unix timestamp from a validated Jalali date/time in the site timezone.
	 *
	 * @param int $jy     Jalali year.
	 * @param int $jm     Jalali month.
	 * @param int $jd     Jalali day.
	 * @param int $hour   Hour 0-23.
	 * @param int $minute Minute 0-59.
	 * @param int $second Second 0-59.
	 * @return int UTC timestamp, or 0 when invalid.
	 */
	public static function to_timestamp( $jy, $jm, $jd, $hour, $minute, $second = 0 ) {
		$jy     = (int) $jy;
		$jm     = (int) $jm;
		$jd     = (int) $jd;
		$hour   = (int) $hour;
		$minute = (int) $minute;
		$second = (int) $second;
		if ( $hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59 ) {
			return 0;
		}
		$gregorian = self::to_gregorian( $jy, $jm, $jd );
		if ( ! $gregorian ) {
			return 0;
		}
		return self::gregorian_to_timestamp( $gregorian[0], $gregorian[1], $gregorian[2], $hour, $minute, $second );
	}

	/**
	 * Build a UTC Unix timestamp from a validated Gregorian date/time in the site timezone.
	 *
	 * @param int $gy     Gregorian year.
	 * @param int $gm     Gregorian month.
	 * @param int $gd     Gregorian day.
	 * @param int $hour   Hour 0-23.
	 * @param int $minute Minute 0-59.
	 * @param int $second Second 0-59.
	 * @return int UTC timestamp, or 0 when invalid.
	 */
	public static function gregorian_to_timestamp( $gy, $gm, $gd, $hour, $minute, $second = 0 ) {
		$gy     = (int) $gy;
		$gm     = (int) $gm;
		$gd     = (int) $gd;
		$hour   = (int) $hour;
		$minute = (int) $minute;
		$second = (int) $second;
		if ( $hour < 0 || $hour > 23 || $minute < 0 || $minute > 59 || $second < 0 || $second > 59 ) {
			return 0;
		}
		if ( $gy < 1 || $gy > 9999 || ! checkdate( $gm, $gd, $gy ) ) {
			return 0;
		}
		$greg = sprintf( '%04d-%02d-%02d %02d:%02d:%02d', $gy, $gm, $gd, $hour, $minute, $second );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $greg, wp_timezone() );
		$errs = DateTimeImmutable::getLastErrors();
		if ( ! $date || ( is_array( $errs ) && ( $errs['warning_count'] > 0 || $errs['error_count'] > 0 ) ) ) {
			return 0;
		}
		if ( $date->format( 'Y-m-d H:i:s' ) !== $greg ) {
			return 0;
		}
		return (int) $date->getTimestamp();
	}

	/**
	 * Split a UTC timestamp into Jalali parts in the WordPress site timezone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return array{jy:int,jm:int,jd:int,hour:int,minute:int,gy:int,gm:int,gd:int}|null
	 */
	public static function from_timestamp( $timestamp ) {
		$date = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() );
		$gy   = (int) $date->format( 'Y' );
		$gm   = (int) $date->format( 'n' );
		$gd   = (int) $date->format( 'j' );
		$j    = self::from_gregorian( $gy, $gm, $gd );
		if ( ! $j ) {
			return null;
		}
		return array(
			'jy'     => (int) $j[0],
			'jm'     => (int) $j[1],
			'jd'     => (int) $j[2],
			'hour'   => (int) $date->format( 'G' ),
			'minute' => (int) $date->format( 'i' ),
			'gy'     => $gy,
			'gm'     => $gm,
			'gd'     => $gd,
		);
	}

	/**
	 * Format a UTC timestamp as a Jalali date/time string in the site timezone.
	 *
	 * @param int  $timestamp      UTC timestamp.
	 * @param bool $persian_digits Use Persian numerals.
	 * @return string
	 */
	public static function format_local( $timestamp, $persian_digits = true ) {
		$parts = self::from_timestamp( (int) $timestamp );
		if ( ! $parts ) {
			return '';
		}
		$value = sprintf( '%04d/%02d/%02d %02d:%02d', $parts['jy'], $parts['jm'], $parts['jd'], $parts['hour'], $parts['minute'] );
		return $persian_digits ? self::to_persian_digits( $value ) : $value;
	}

	/**
	 * Parse a Gregorian or Jalali date-only control value (including localized Jalali output
	 * from third-party Persian date plugins) into a normalized Gregorian Y-m-d string.
	 *
	 * @param string $value Raw date value.
	 * @return string Gregorian Y-m-d, or '' when invalid.
	 */
	public static function parse_date_only( $value ) {
		$value = trim( self::normalize_digits( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m ) ) {
			$y = (int) $m[1];
			$mo = (int) $m[2];
			$d  = (int) $m[3];
			if ( $y <= 1600 ) {
				$g = self::to_gregorian( $y, $mo, $d );
				return $g ? sprintf( '%04d-%02d-%02d', $g[0], $g[1], $g[2] ) : '';
			}
			return checkdate( $mo, $d, $y ) ? sprintf( '%04d-%02d-%02d', $y, $mo, $d ) : '';
		}
		if ( preg_match( '/^(\d{4})[\/.](\d{1,2})[\/.](\d{1,2})$/', $value, $m ) ) {
			$g = self::to_gregorian( (int) $m[1], (int) $m[2], (int) $m[3] );
			return $g ? sprintf( '%04d-%02d-%02d', $g[0], $g[1], $g[2] ) : '';
		}
		return '';
	}
}
