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
	 * @param string $value Raw datetime string.
	 * @return int UTC timestamp, or 0 when invalid.
	 */
	public static function parse_local( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return 0;
		}
		$timezone = wp_timezone();
		$formats  = array( 'Y-m-d\TH:i', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s' );
		foreach ( $formats as $format ) {
			$date   = DateTimeImmutable::createFromFormat( '!' . $format, $value, $timezone );
			$errors = DateTimeImmutable::getLastErrors();
			$clean  = ( false === $errors ) || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] );
			if ( $date && $clean ) {
				return $date->getTimestamp();
			}
		}
		return 0;
	}

	/**
	 * Format a UTC timestamp for a datetime-local input in the site timezone.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function format_local( $timestamp ) {
		return wp_date( 'Y-m-d\TH:i', (int) $timestamp, wp_timezone() );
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
