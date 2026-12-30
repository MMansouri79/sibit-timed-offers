<?php
/**
 * Offer configuration stored on products.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, writes and validates per-product timed offer configuration.
 */
class SITO_Offer {

	const META_START    = '_sito_offer_start';
	const META_END      = '_sito_offer_end';
	const META_CATEGORY = '_sito_offer_category';

	/**
	 * Return raw stored offer timing/category, without checking category existence.
	 *
	 * @param int $product_id Product ID.
	 * @return array{start:int,end:int,category:int}|null
	 */
	public static function get_raw( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return null;
		}
		$start    = (int) get_post_meta( $product_id, self::META_START, true );
		$end      = (int) get_post_meta( $product_id, self::META_END, true );
		$category = (int) get_post_meta( $product_id, self::META_CATEGORY, true );
		if ( $start <= 0 || $end <= $start || $category <= 0 ) {
			return null;
		}
		return array(
			'start'    => $start,
			'end'      => $end,
			'category' => $category,
		);
	}

	/**
	 * Return the saved offer, or null when missing/invalid (including a deleted category).
	 *
	 * @param int $product_id Product ID.
	 * @return array{start:int,end:int,category:int}|null
	 */
	public static function get( $product_id ) {
		$offer = self::get_raw( $product_id );
		if ( ! $offer || ! term_exists( $offer['category'], 'product_cat' ) ) {
			return null;
		}
		return $offer;
	}

	/**
	 * Whether an offer array has expired.
	 *
	 * @param array $offer Offer data.
	 * @param int   $now   Current timestamp (optional).
	 * @return bool
	 */
	public static function is_expired( $offer, $now = null ) {
		$now = null === $now ? time() : (int) $now;
		return ! $offer || (int) $offer['end'] <= $now;
	}

	/**
	 * Parse an administrator datetime string in the site timezone into a UTC timestamp.
	 *
	 * Accepts both Jalali (`1405/10/10 10:30`, `1405-10-10T10:30`) and Gregorian
	 * (`2026-12-30 10:30`) administrator input, with Persian or English numerals.
	 * Jalali input is converted to Gregorian using wp_timezone() before timestamping.
	 * A dashed year of 1405 (or lower) is always treated as Jalali, never Gregorian.
	 *
	 * @param string $value Raw datetime string.
	 * @return int UTC timestamp, or 0 when invalid.
	 */
	public static function parse_local( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		$normalized = trim( SITO_Jalali::normalize_digits( $value ) );
		if ( ! preg_match( '/^(\d{1,4})([\/-])(\d{1,2})\2(\d{1,2})[T\s]+(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $normalized, $m ) ) {
			return 0;
		}
		$year   = (int) $m[1];
		$sep    = $m[2];
		$month  = (int) $m[3];
		$day    = (int) $m[4];
		$hour   = (int) $m[5];
		$minute = (int) $m[6];
		$second = isset( $m[7] ) && '' !== $m[7] ? (int) $m[7] : 0;

		if ( '/' === $sep || $year <= 1600 ) {
			$timestamp = SITO_Jalali::to_timestamp( $year, $month, $day, $hour, $minute, $second );
			return $timestamp ? $timestamp : 0;
		}
		if ( $year >= 1700 ) {
			$timestamp = SITO_Jalali::gregorian_to_timestamp( $year, $month, $day, $hour, $minute, $second );
			return $timestamp ? $timestamp : 0;
		}
		// Years 1601-1699 are ambiguous between the two calendars: reject rather than guess.
		return 0;
	}

	/**
	 * Format a UTC timestamp for a Gregorian datetime-local value in the site timezone.
	 *
	 * Uses DateTimeImmutable directly so third-party date localization filters cannot
	 * alter machine-readable Gregorian values.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function format_local( $timestamp ) {
		$date = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() );
		return $date->format( 'Y-m-d\TH:i' );
	}

	/**
	 * Format a UTC timestamp as a machine-readable Gregorian Y-m-d date in the site timezone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function format_gregorian_date( $timestamp ) {
		$date = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( wp_timezone() );
		return $date->format( 'Y-m-d' );
	}

	/**
	 * Format a UTC timestamp as a Jalali administrator string in the site timezone.
	 *
	 * @param int  $timestamp      UTC timestamp.
	 * @param bool $persian_digits Use Persian numerals.
	 * @return string
	 */
	public static function format_jalali_local( $timestamp, $persian_digits = true ) {
		return SITO_Jalali::format_local( (int) $timestamp, $persian_digits );
	}

	/**
	 * Build a WC_DateTime for a UTC timestamp.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return WC_DateTime
	 */
	public static function wc_date( $timestamp ) {
		return new WC_DateTime( '@' . (int) $timestamp );
	}

	/**
	 * Whether a simple product or variation has a usable sale price.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return bool
	 */
	public static function has_valid_sale_price( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$regular = trim( (string) $product->get_regular_price( 'edit' ) );
		$sale    = trim( (string) $product->get_sale_price( 'edit' ) );
		if ( '' === $regular || '' === $sale || ! is_numeric( $regular ) || ! is_numeric( $sale ) ) {
			return false;
		}
		$regular = (float) $regular;
		$sale    = (float) $sale;
		return $sale >= 0 && $regular > 0 && $sale < $regular;
	}

	/**
	 * IDs of products that carry timed offer metadata.
	 *
	 * @return int[]
	 */
	public static function product_ids_with_meta() {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'        => 'product',
					'post_status'      => 'any',
					'fields'           => 'ids',
					'posts_per_page'   => -1,
					'no_found_rows'    => true,
					'suppress_filters' => true,
					'meta_key'         => self::META_START, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'orderby'          => 'ID',
					'order'            => 'ASC',
				)
			)
		);
	}
}
