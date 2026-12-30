<?php
/**
 * Offer lifecycle: native sale schedule ownership, Action Scheduler jobs and category ownership.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Applies offers and runs scheduled start/expire work.
 */
class SITO_Lifecycle {

	const HOOK_START     = 'sito_offer_start';
	const HOOK_EXPIRE    = 'sito_offer_expire';
	const GROUP          = 'sibit-timed-offers';
	const META_ASSIGNED  = '_sito_offer_assigned';  // Category IDs added by this plugin.
	const META_APPLIED   = '_sito_offer_applied';   // Variation -> parent product ID that owns its schedule.
	const META_SCHEDULE  = '_sito_offer_schedule';  // Expected native sale schedule written by this plugin: from/to timestamps.
	const META_RELEASED  = '_sito_offer_released';  // Variation excluded from the current offer after a manual schedule change or own schedule conflict.
	const VERSION_OPTION = 'sito_offer_version';
	const MIN_WC         = '10.5.0'; // First WooCommerce release with per-product scheduled sale events that leave native sale dates intact.

	/**
	 * Re-entrancy guard: stops reconciliation hooks from firing on the plugin's own saves.
	 *
	 * @var int
	 */
	private static $busy = 0;

	/**
	 * Offers expired during this request, used to recognise unchanged legacy admin forms.
	 *
	 * @var array<int,array{start:int,end:int,category:int}>
	 */
	private static $just_expired = array();

	/**
	 * Raw pricing state captured before WooCommerce persists an admin save.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static $pre_save_pricing = array();

	/**
	 * Variation IDs captured for each parent product before an admin save.
	 *
	 * @var array<int,int[]>
	 */
	private static $pre_save_children = array();

	/**
	 * Whether the installed WooCommerce version supports this plugin's scheduling model.
	 *
	 * WooCommerce 10.5.0 introduced per-product Action Scheduler sale events. Older
	 * releases cleared native sale dates in the daily cron when a sale started/ended,
	 * which breaks ownership tracking of exact offer timestamps.
	 *
	 * @return bool
	 */
	public static function wc_supported() {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, self::MIN_WC, '>=' );
	}

	/**
	 * Register scheduled action handlers and WooCommerce reconciliation hooks.
	 */
	public static function init() {
		add_action( self::HOOK_START, array( __CLASS__, 'handle_start' ) );
		add_action( self::HOOK_EXPIRE, array( __CLASS__, 'handle_expire' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_saved' ), 30, 2 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation_saved' ), 30, 2 );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 30 );
		// Priority 1: capture the pre-save pricing state before WooCommerce persists it.
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'admin_capture_product_pricing' ), 1, 1 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'admin_capture_variation_pricing' ), 1, 2 );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'admin_preserve_product_schedule' ), 10, 1 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'admin_preserve_variation_schedule' ), 10, 2 );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'clear_pre_save_pricing' ), 99, 1 );
	}

	/**
	 * Reconcile every configured product after activation.
	 */
	public static function activate() {
		if ( ! self::wc_supported() ) {
			return;
		}
		if ( function_exists( 'update_option' ) ) {
			update_option( self::VERSION_OPTION, SITO_VERSION );
		}
		foreach ( SITO_Offer::product_ids_with_meta() as $product_id ) {
			self::reconcile_product( $product_id, 'activate' );
		}
	}

	/**
	 * Run one-time reconciliation after a plugin update (e.g. v1.0.0 -> v1.0.2).
	 */
	public static function maybe_upgrade() {
		if ( ! self::wc_supported() || get_option( self::VERSION_OPTION ) === SITO_VERSION ) {
			return;
		}
		foreach ( SITO_Offer::product_ids_with_meta() as $product_id ) {
			self::reconcile_product( $product_id, 'upgrade' );
		}
		update_option( self::VERSION_OPTION, SITO_VERSION );
	}

	/**
	 * Cancel pending jobs and remove categories owned by the plugin.
	 * Offer configuration and native WooCommerce schedules are preserved so
	 * WooCommerce still expires sales natively while the plugin is inactive.
	 */
	public static function deactivate() {
		foreach ( SITO_Offer::product_ids_with_meta() as $product_id ) {
			self::cancel( $product_id );
			self::remove_category( $product_id );
		}
	}

	/**
	 * Schedule the start/expire jobs for an offer.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $offer      Offer data.
	 * @param int   $now        Current UTC timestamp (optional).
	 * @return array{ok:bool,errors:string[]} Scheduling result.
	 */
	public static function schedule( $product_id, $offer, $now = null ) {
		$result = array(
			'ok'     => true,
			'errors' => array(),
		);
		$now    = null === $now ? time() : (int) $now;
		if ( $offer['end'] <= $now ) {
			return $result;
		}
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$result['ok']       = false;
			$result['errors'][] = __( 'Action Scheduler is not available; the offer category will change only through native WooCommerce sale dates.', 'sibit-timed-offers' );
			self::report_schedule_failure( $product_id, $result['errors'] );
			return $result;
		}

		$jobs = array();
		if ( $offer['start'] > $now ) {
			$jobs[] = array( self::HOOK_START, (int) $offer['start'] );
		}
		$jobs[] = array( self::HOOK_EXPIRE, (int) $offer['end'] );

		foreach ( $jobs as $job ) {
			list( $hook, $timestamp ) = $job;
			$checked                  = self::ensure_scheduled( $hook, array( (int) $product_id ), (int) $timestamp );
			if ( ! $checked['ok'] ) {
				$result['ok']       = false;
				$result['errors'][] = sprintf(
					/* translators: 1: action hook, 2: product ID, 3: error message */
					__( 'Could not schedule Action Scheduler job %1$s for product %2$d.%3$s', 'sibit-timed-offers' ),
					$hook,
					(int) $product_id,
					'' !== $checked['message'] ? ' ' . $checked['message'] : ''
				);
			}
		}
		if ( ! $result['ok'] ) {
			self::report_schedule_failure( $product_id, $result['errors'] );
		}
		return $result;
	}

	/**
	 * Ensure a pending job exists for hook/args/group at the expected timestamp.
	 *
	 * An existing job at the exact timestamp is reused (idempotent). A missing job is
	 * registered; a stale job scheduled for a different time is replaced. The handler
	 * reads the current offer at run time, so duplicate or late runs are harmless.
	 *
	 * @param string $hook      Action hook.
	 * @param array  $args      Action args.
	 * @param int    $timestamp Expected UTC timestamp.
	 * @return array{ok:bool,message:string}
	 */
	private static function ensure_scheduled( $hook, $args, $timestamp ) {
		$has_lookup = function_exists( 'as_next_scheduled_action' );
		if ( $has_lookup ) {
			$next = as_next_scheduled_action( $hook, $args, self::GROUP );
			if ( $next && (int) $next === $timestamp ) {
				return array( 'ok' => true, 'message' => '' );
			}
			if ( $next && function_exists( 'as_unschedule_all_actions' ) ) {
				// Stale job for a different timestamp: replace it with the expected one.
				as_unschedule_all_actions( $hook, $args, self::GROUP );
			}
		}
		$action_id = 0;
		$message   = '';
		try {
			$action_id = as_schedule_single_action( $timestamp, $hook, $args, self::GROUP, true );
		} catch ( Throwable $e ) {
			$message = $e->getMessage();
		}
		if ( $action_id ) {
			return array( 'ok' => true, 'message' => '' );
		}
		if ( $has_lookup ) {
			$next = as_next_scheduled_action( $hook, $args, self::GROUP );
			if ( $next && (int) $next === $timestamp ) {
				return array( 'ok' => true, 'message' => '' );
			}
		}
		return array( 'ok' => false, 'message' => $message );
	}

	/**
	 * Report a scheduling failure through a hook and the WooCommerce logger when available.
	 *
	 * @param int      $product_id Product ID.
	 * @param string[] $errors     Messages.
	 */
	private static function report_schedule_failure( $product_id, $errors ) {
		do_action( 'sito_offer_schedule_failed', (int) $product_id, $errors );
		if ( function_exists( 'wc_get_logger' ) ) {
			$logger = wc_get_logger();
			if ( $logger ) {
				$logger->error( implode( ' ', $errors ), array( 'source' => 'sibit-timed-offers' ) );
			}
		}
	}

	/**
	 * Unschedule pending jobs for a product.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function cancel( $product_id ) {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		as_unschedule_all_actions( self::HOOK_START, array( (int) $product_id ), self::GROUP );
		as_unschedule_all_actions( self::HOOK_EXPIRE, array( (int) $product_id ), self::GROUP );
	}

	/**
	 * Current native sale schedule timestamps for a product.
	 *
	 * @param WC_Product $product Product.
	 * @return array{0:int,1:int} [from, to] UTC timestamps (0 when unset).
	 */
	private static function current_schedule( $product ) {
		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );
		return array(
			$from ? (int) $from->getTimestamp() : 0,
			$to ? (int) $to->getTimestamp() : 0,
		);
	}

	/**
	 * A non-owned native schedule blocks applying an offer unless it has already ended.
	 *
	 * @param array $current Current schedule [from, to].
	 * @return bool
	 */
	private static function schedule_blocks_offer( $current ) {
		if ( ! $current[0] && ! $current[1] ) {
			return false;
		}
		// An already-ended schedule has no pricing effect and must not block configuring a new offer.
		if ( $current[1] > 0 && $current[1] <= time() ) {
			return false;
		}
		return true;
	}

	/**
	 * Recorded expected schedule for a product/variation, if any.
	 *
	 * @param int $meta_id Product or variation ID.
	 * @return array{0:int,1:int}|null
	 */
	private static function stored_schedule( $meta_id ) {
		$meta = get_post_meta( $meta_id, self::META_SCHEDULE, true );
		if ( is_array( $meta ) && isset( $meta['from'], $meta['to'] ) ) {
			return array( (int) $meta['from'], (int) $meta['to'] );
		}
		return null;
	}

	/**
	 * Whether the native schedule on a product/variation is still owned by this plugin.
	 *
	 * Stale ownership metadata is dropped when the native schedule no longer matches.
	 * Legacy v1.0.0 ownership (no expected-schedule meta, but dates equal to the stored
	 * offer window) is adopted once so upgrades do not lose ownership of plugin-written dates.
	 *
	 * @param WC_Product $product       Product or variation.
	 * @param int        $meta_id       Product or variation ID holding meta.
	 * @param int        $parent_id     Parent ID for variations (0 for simple products).
	 * @param bool       $adopt_legacy  Whether to adopt v1.0.0 ownership.
	 * @return bool
	 */
	private static function is_schedule_owned( $product, $meta_id, $parent_id = 0, $adopt_legacy = true ) {
		$current     = self::current_schedule( $product );
		$has_current = $current[0] || $current[1];
		$stored      = self::stored_schedule( $meta_id );

		if ( $parent_id > 0 && (int) get_post_meta( $meta_id, self::META_APPLIED, true ) !== (int) $parent_id ) {
			if ( null !== $stored ) {
				delete_post_meta( $meta_id, self::META_SCHEDULE );
			}
			return false;
		}

		if ( null !== $stored ) {
			if ( $has_current && $current[0] === $stored[0] && $current[1] === $stored[1] ) {
				return true;
			}
			// Manually changed or cleared: stale metadata must never overwrite newer settings.
			delete_post_meta( $meta_id, self::META_SCHEDULE );
			if ( $parent_id > 0 ) {
				delete_post_meta( $meta_id, self::META_APPLIED );
			}
			return false;
		}

		if ( ! $adopt_legacy || ! $has_current ) {
			if ( $parent_id > 0 && (int) get_post_meta( $meta_id, self::META_APPLIED, true ) === (int) $parent_id ) {
				delete_post_meta( $meta_id, self::META_APPLIED );
			}
			return false;
		}

		$owner_id = $parent_id > 0 ? (int) $parent_id : (int) $meta_id;
		$offer    = SITO_Offer::get_raw( $owner_id );
		if ( $offer && $current[0] === (int) $offer['start'] && $current[1] === (int) $offer['end'] ) {
			update_post_meta(
				$meta_id,
				self::META_SCHEDULE,
				array(
					'from' => (int) $offer['start'],
					'to'   => (int) $offer['end'],
				)
			);
			if ( $parent_id > 0 ) {
				update_post_meta( $meta_id, self::META_APPLIED, (int) $parent_id );
			}
			return true;
		}

		if ( $parent_id > 0 && (int) get_post_meta( $meta_id, self::META_APPLIED, true ) === (int) $parent_id ) {
			delete_post_meta( $meta_id, self::META_APPLIED );
		}
		return false;
	}

	/**
	 * Write the offer's native schedule and record ownership.
	 *
	 * @param WC_Product $product   Product or variation.
	 * @param int        $meta_id   Product/variation ID.
	 * @param int        $start     Start UTC timestamp.
	 * @param int        $end       End UTC timestamp.
	 * @param int        $parent_id Parent ID for variations (0 for simple).
	 */
	private static function write_owned_schedule( $product, $meta_id, $start, $end, $parent_id = 0 ) {
		$product->set_date_on_sale_from( SITO_Offer::wc_date( $start ) );
		$product->set_date_on_sale_to( SITO_Offer::wc_date( $end ) );
		$product->save();
		update_post_meta(
			$meta_id,
			self::META_SCHEDULE,
			array(
				'from' => (int) $start,
				'to'   => (int) $end,
			)
		);
		if ( $parent_id > 0 ) {
			update_post_meta( $meta_id, self::META_APPLIED, (int) $parent_id );
		} else {
			delete_post_meta( $meta_id, self::META_APPLIED );
		}
		delete_post_meta( $meta_id, self::META_RELEASED );
	}

	/**
	 * Clear a native schedule only when it is still owned by the plugin.
	 *
	 * @param WC_Product $product   Product or variation.
	 * @param int        $meta_id   Product/variation ID.
	 * @param int        $parent_id Parent ID for variations (0 for simple).
	 * @return bool Whether a schedule was cleared.
	 */
	private static function clear_owned_schedule( $product, $meta_id, $parent_id = 0 ) {
		if ( ! self::is_schedule_owned( $product, $meta_id, $parent_id ) ) {
			return false;
		}
		$product->set_date_on_sale_from( null );
		$product->set_date_on_sale_to( null );
		$product->save();
		delete_post_meta( $meta_id, self::META_SCHEDULE );
		if ( $parent_id > 0 ) {
			delete_post_meta( $meta_id, self::META_APPLIED );
		}
		return true;
	}

	/**
	 * Remove all offer configuration and ownership metadata (native sale dates are left alone).
	 *
	 * @param int $product_id Product ID.
	 */
	private static function delete_offer_meta( $product_id ) {
		$product_id = (int) $product_id;
		delete_post_meta( $product_id, SITO_Offer::META_START );
		delete_post_meta( $product_id, SITO_Offer::META_END );
		delete_post_meta( $product_id, SITO_Offer::META_CATEGORY );
		delete_post_meta( $product_id, self::META_ASSIGNED );
		delete_post_meta( $product_id, self::META_SCHEDULE );
		delete_post_meta( $product_id, self::META_APPLIED );
		delete_post_meta( $product_id, self::META_RELEASED );
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( $product && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				delete_post_meta( $child_id, self::META_APPLIED );
				delete_post_meta( $child_id, self::META_SCHEDULE );
				delete_post_meta( $child_id, self::META_RELEASED );
			}
		}
	}

	/**
	 * Plan variable-product participation for an offer.
	 *
	 * @param WC_Product_Variable $parent Parent variable product.
	 * @return array{eligible:int[],release:int[],conflict_ids:int[],conflicts:int}
	 */
	private static function variable_plan( $parent ) {
		$parent_id = $parent->get_id();
		$plan      = array(
			'eligible'     => array(),
			'release'      => array(),
			'conflict_ids' => array(),
			'conflicts'    => 0,
		);
		foreach ( $parent->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
				continue;
			}
			$owned = self::is_schedule_owned( $variation, $child_id, $parent_id );
			$valid = SITO_Offer::has_valid_sale_price( $variation );
			if ( ! $valid ) {
				if ( $owned ) {
					$plan['release'][] = (int) $child_id;
				}
				continue;
			}
			$current = self::current_schedule( $variation );
			if ( $owned || ! self::schedule_blocks_offer( $current ) ) {
				$plan['eligible'][] = (int) $child_id;
			} else {
				$plan['conflict_ids'][] = (int) $child_id;
				++$plan['conflicts'];
			}
		}
		return $plan;
	}

	/**
	 * Count currently eligible/conflicting variations for admin validation.
	 *
	 * @param int $parent_id Parent variable product ID.
	 * @return array{eligible:int,conflicts:int}
	 */
	public static function variation_eligibility( $parent_id ) {
		$parent = wc_get_product( (int) $parent_id );
		if ( ! $parent || ! $parent->is_type( 'variable' ) ) {
			return array(
				'eligible'  => 0,
				'conflicts' => 0,
			);
		}
		$plan = self::variable_plan( $parent );
		return array(
			'eligible'  => count( $plan['eligible'] ),
			'conflicts' => (int) $plan['conflicts'],
		);
	}

	/**
	 * Whether a product currently has a valid, plugin-owned timed-offer sale.
	 *
	 * @param int        $product_id   Product ID.
	 * @param array|null $offer        Offer data (defaults to the stored raw offer).
	 * @param bool       $active_only  Require the current time to be inside [start, end).
	 * @return bool
	 */
	public static function is_participating( $product_id, $offer = null, $active_only = false ) {
		$product_id = (int) $product_id;
		$offer      = null === $offer ? SITO_Offer::get_raw( $product_id ) : $offer;
		if ( ! $offer ) {
			return false;
		}
		$now = time();
		if ( $active_only && ( $now < (int) $offer['start'] || $now >= (int) $offer['end'] ) ) {
			return false;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return false;
		}
		if ( 'simple' === $product->get_type() ) {
			if ( ! SITO_Offer::has_valid_sale_price( $product ) || ! self::is_schedule_owned( $product, $product_id ) ) {
				return false;
			}
			$current = self::current_schedule( $product );
			return $current[0] === (int) $offer['start'] && $current[1] === (int) $offer['end'];
		}
		if ( 'variable' === $product->get_type() ) {
			foreach ( $product->get_children() as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
					continue;
				}
				if ( ! SITO_Offer::has_valid_sale_price( $variation ) ) {
					continue;
				}
				if ( ! self::is_schedule_owned( $variation, $child_id, $product_id ) ) {
					continue;
				}
				$current = self::current_schedule( $variation );
				if ( $current[0] === (int) $offer['start'] && $current[1] === (int) $offer['end'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Offer configuration expired earlier in the current request, if any.
	 *
	 * When WooCommerce saves a product before the plugin's admin save callback runs,
	 * reconciliation may already have cleaned an expired offer. The admin callback
	 * uses this snapshot to recognise the unchanged expired form silently.
	 *
	 * @param int $product_id Product ID.
	 * @return array{start:int,end:int,category:int}|null
	 */
	public static function recently_expired_offer( $product_id ) {
		$product_id = (int) $product_id;
		return isset( self::$just_expired[ $product_id ] ) ? self::$just_expired[ $product_id ] : null;
	}

	/**
	 * Apply a new offer, or clear it when $new is null.
	 *
	 * @param int        $product_id Product ID.
	 * @param array|null $new        New offer: start, end, category.
	 * @param array|null $previous   Previously stored offer (kept for backwards compatibility).
	 * @return array|WP_Error Result with conflicts count, or error.
	 */
	public static function apply_offer( $product_id, $new, $previous = null ) {
		$product_id = (int) $product_id;
		if ( ! self::wc_supported() ) {
			return new WP_Error( 'sito_wc_version', sprintf( /* translators: %s: minimum WooCommerce version */ __( 'Timed offer not saved: WooCommerce %s or newer is required.', 'sibit-timed-offers' ), self::MIN_WC ) );
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'sito_product', __( 'Product not found.', 'sibit-timed-offers' ) );
		}
		if ( ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			return new WP_Error( 'sito_type', __( 'Timed offers support simple and variable products only.', 'sibit-timed-offers' ) );
		}

		$now  = time();
		$plan = null;
		if ( null !== $new ) {
			if ( empty( $new['start'] ) || empty( $new['end'] ) || (int) $new['end'] <= (int) $new['start'] ) {
				return new WP_Error( 'sito_schedule', __( 'Timed offer not saved: the expiration must be later than the start.', 'sibit-timed-offers' ) );
			}
			if ( (int) $new['end'] <= $now ) {
				return new WP_Error( 'sito_expired', __( 'Timed offer not saved: the expiration date and time must be in the future.', 'sibit-timed-offers' ) );
			}
			$new['category'] = (int) $new['category'];
			if ( $new['category'] <= 0 || ! term_exists( $new['category'], 'product_cat' ) ) {
				return new WP_Error( 'sito_category', __( 'Timed offer not saved: the selected product category is invalid.', 'sibit-timed-offers' ) );
			}
			if ( 'simple' === $product->get_type() ) {
				if ( ! SITO_Offer::has_valid_sale_price( $product ) ) {
					return new WP_Error( 'sito_sale', __( 'Timed offer not saved: set a Sale Price that is lower than the Regular Price first.', 'sibit-timed-offers' ) );
				}
				$owned = self::is_schedule_owned( $product, $product_id );
				if ( ! $owned && self::schedule_blocks_offer( self::current_schedule( $product ) ) ) {
					return new WP_Error( 'sito_conflict', __( 'Timed offer not saved: this product already has its own WooCommerce sale schedule. Clear that schedule first so it is not overwritten.', 'sibit-timed-offers' ) );
				}
			} else {
				$plan = self::variable_plan( $product );
				if ( empty( $plan['eligible'] ) ) {
					return new WP_Error( 'sito_no_variations', __( 'Timed offer not saved: no variation is eligible. At least one variation needs a valid Sale Price and must not have its own conflicting WooCommerce sale schedule.', 'sibit-timed-offers' ) );
				}
			}
		}

		unset( self::$just_expired[ $product_id ] );
		++self::$busy;
		try {
			// Snapshot the complete previous state so a scheduling failure can be rolled back.
			$snapshot = self::snapshot_state( $product_id );
			self::cancel( $product_id );
			// Remove categories previously added by the plugin (covers cancel, category change and re-save).
			self::remove_category( $product_id );

			if ( null === $new ) {
				if ( 'simple' === $product->get_type() ) {
					self::clear_owned_schedule( $product, $product_id );
				} elseif ( 'variable' === $product->get_type() ) {
					$changed = false;
					foreach ( $product->get_children() as $child_id ) {
						$variation = wc_get_product( $child_id );
						if ( $variation && self::clear_owned_schedule( $variation, $child_id, $product_id ) ) {
							$changed = true;
						}
					}
					if ( $changed ) {
						self::sync_variable( $product_id );
					}
				}
				self::delete_offer_meta( $product_id );
				self::invalidate( $product_id, 'cancelled' );
				return array(
					'cleared'           => true,
					'conflicts'         => 0,
					'schedule_error'    => '',
					'rolled_back'       => false,
					'previous_restored' => false,
				);
			}

			update_post_meta( $product_id, SITO_Offer::META_START, (int) $new['start'] );
			update_post_meta( $product_id, SITO_Offer::META_END, (int) $new['end'] );
			update_post_meta( $product_id, SITO_Offer::META_CATEGORY, (int) $new['category'] );

			$conflicts = 0;
			if ( 'simple' === $product->get_type() ) {
				self::write_owned_schedule( $product, $product_id, $new['start'], $new['end'] );
			} else {
				$conflicts = (int) $plan['conflicts'];
				$changed   = false;
				foreach ( $plan['release'] as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( $variation && self::clear_owned_schedule( $variation, $child_id, $product_id ) ) {
						$changed = true;
					}
					delete_post_meta( $child_id, self::META_RELEASED );
				}
				foreach ( $plan['conflict_ids'] as $child_id ) {
					// Keep an independent conflicting variation excluded until the offer is saved again.
					update_post_meta( $child_id, self::META_RELEASED, (int) $product_id );
				}
				foreach ( $plan['eligible'] as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
						continue;
					}
					self::write_owned_schedule( $variation, $child_id, $new['start'], $new['end'], $product_id );
					$changed = true;
				}
				if ( $changed ) {
					self::sync_variable( $product_id );
				}
			}

			// Required scheduled actions are part of activation: without a reliable expiry
			// job the category must never be assigned. Roll back to the previous state on failure.
			$scheduled = self::schedule( $product_id, $new, $now );
			if ( ! $scheduled['ok'] ) {
				$restored = self::rollback_apply( $product_id, $snapshot, $now );
				return array(
					'cleared'           => false,
					'conflicts'         => 0,
					'schedule_error'    => implode( ' ', $scheduled['errors'] ),
					'rolled_back'       => true,
					'previous_restored' => $restored,
				);
			}
			if ( $now >= (int) $new['start'] && $now < (int) $new['end'] && self::is_participating( $product_id, $new, true ) ) {
				self::assign_category( $product_id, $new['category'] );
			}
			self::invalidate( $product_id, 'saved' );

			return array(
				'cleared'           => false,
				'conflicts'         => $conflicts,
				'schedule_error'    => '',
				'rolled_back'       => false,
				'previous_restored' => false,
			);
		} finally {
			--self::$busy;
			self::clear_pre_save_pricing( $product_id );
		}
	}

	/**
	 * Snapshot offer configuration, plugin ownership metadata, native sale schedules,
	 * raw pricing state and categories for a product (and its variations) before a modification.
	 *
	 * When called through the WooCommerce admin save sequence, the pricing/native-schedule
	 * baseline captured before WooCommerce persisted the product is used instead of the
	 * already-overwritten post-save state.
	 *
	 * @param int $product_id Product ID.
	 * @return array{offer:array|null,ids:int[],dates:array<int,array{0:int,1:int}>,prices:array<int,array<string,mixed>>,meta:array<int,array<string,mixed>>,cats:int[]}
	 */
	private static function snapshot_state( $product_id ) {
		$product_id   = (int) $product_id;
		$product      = wc_get_product( $product_id );
		$ids          = array( $product_id );
		if ( $product && $product->is_type( 'variable' ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $product->get_children() ) );
		}
		$use_pre_save = isset( self::$pre_save_pricing[ $product_id ] );
		$parent_keys  = array( SITO_Offer::META_START, SITO_Offer::META_END, SITO_Offer::META_CATEGORY, self::META_ASSIGNED, self::META_SCHEDULE, self::META_APPLIED, self::META_RELEASED );
		$child_keys   = array( self::META_SCHEDULE, self::META_APPLIED, self::META_RELEASED );
		$snapshot     = array(
			'offer'  => SITO_Offer::get_raw( $product_id ),
			'ids'    => $ids,
			'dates'  => array(),
			'prices' => array(),
			'meta'   => array(),
			'cats'   => $product ? array_map( 'intval', $product->get_category_ids() ) : array(),
		);
		foreach ( $ids as $id ) {
			$item = $id === $product_id ? $product : wc_get_product( $id );
			if ( $use_pre_save && isset( self::$pre_save_pricing[ $id ] ) ) {
				$state                  = self::$pre_save_pricing[ $id ];
				$snapshot['prices'][ $id ] = $state;
				$snapshot['dates'][ $id ]  = array(
					self::pricing_date_timestamp( $state, '_sale_price_dates_from' ),
					self::pricing_date_timestamp( $state, '_sale_price_dates_to' ),
				);
			} else {
				$snapshot['prices'][ $id ] = self::read_pricing_state( $id );
				$snapshot['dates'][ $id ]  = $item ? self::current_schedule( $item ) : array( 0, 0 );
			}
			$keys = $id === $product_id ? $parent_keys : $child_keys;
			foreach ( $keys as $key ) {
				if ( metadata_exists( 'post', $id, $key ) ) {
					$snapshot['meta'][ $id ][ $key ] = get_post_meta( $id, $key, true );
				}
			}
		}
		return $snapshot;
	}

	/**
	 * Read raw pricing meta for a product or variation before/after a save.
	 *
	 * @param int $id Product or variation ID.
	 * @return array<string,mixed>
	 */
	private static function read_pricing_state( $id ) {
		$id    = (int) $id;
		$keys  = array( '_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to' );
		$state = array();
		foreach ( $keys as $key ) {
			$exists               = metadata_exists( 'post', $id, $key );
			$state[ $key ]        = $exists ? get_post_meta( $id, $key, true ) : '';
			$state[ $key . '__e' ] = $exists;
		}
		return $state;
	}

	/**
	 * Extract a UTC timestamp from a captured raw date meta value.
	 *
	 * @param array  $state Pricing state.
	 * @param string $key   Meta key.
	 * @return int
	 */
	private static function pricing_date_timestamp( $state, $key ) {
		if ( empty( $state[ $key . '__e' ] ) || ! isset( $state[ $key ] ) || '' === $state[ $key ] || null === $state[ $key ] ) {
			return 0;
		}
		$value = $state[ $key ];
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Extract a captured raw price meta value as the string WooCommerce setters expect.
	 *
	 * @param array  $state Pricing state.
	 * @param string $key   Meta key.
	 * @return string
	 */
	private static function pricing_string_value( $state, $key ) {
		if ( empty( $state[ $key . '__e' ] ) || ! isset( $state[ $key ] ) || null === $state[ $key ] ) {
			return '';
		}
		return (string) $state[ $key ];
	}

	/**
	 * Roll back a failed offer modification to its snapshot state.
	 *
	 * The previous offer's required jobs are re-registered when possible. If they
	 * cannot be registered either, plugin-assigned categories are removed so no
	 * product is left in a promotional category without a reliable expiry job.
	 * Must be called inside the busy guard.
	 *
	 * @param int   $product_id Product ID.
	 * @param array $snapshot   Snapshot from snapshot_state().
	 * @param int   $now        Current timestamp.
	 * @return bool Whether the previous offer state is fully restored/managed.
	 */
	private static function rollback_apply( $product_id, $snapshot, $now ) {
		$product_id = (int) $product_id;
		self::cancel( $product_id );

		$restored_any = false;
		foreach ( $snapshot['ids'] as $id ) {
			$item = wc_get_product( $id );
			if ( ! $item ) {
				continue;
			}
			$changed = false;
			$current = self::current_schedule( $item );
			$target  = $snapshot['dates'][ $id ];
			if ( $current[0] !== $target[0] || $current[1] !== $target[1] ) {
				$item->set_date_on_sale_from( $target[0] ? SITO_Offer::wc_date( $target[0] ) : null );
				$item->set_date_on_sale_to( $target[1] ? SITO_Offer::wc_date( $target[1] ) : null );
				$changed = true;
			}
			if ( isset( $snapshot['prices'][ $id ] ) && is_array( $snapshot['prices'][ $id ] ) ) {
				$pricing       = $snapshot['prices'][ $id ];
				$target_regular = self::pricing_string_value( $pricing, '_regular_price' );
				$target_sale    = self::pricing_string_value( $pricing, '_sale_price' );
				if ( (string) $item->get_regular_price( 'edit' ) !== $target_regular ) {
					$item->set_regular_price( $target_regular );
					$changed = true;
				}
				if ( (string) $item->get_sale_price( 'edit' ) !== $target_sale ) {
					$item->set_sale_price( $target_sale );
					$changed = true;
				}
			}
			if ( $changed ) {
				$item->save();
				$restored_any = true;
			}
		}
		if ( $restored_any ) {
			$product = wc_get_product( $product_id );
			if ( $product && $product->is_type( 'variable' ) ) {
				self::sync_variable( $product_id );
			} else {
				wc_delete_product_transients( $product_id );
			}
			foreach ( $snapshot['ids'] as $id ) {
				if ( (int) $id !== $product_id ) {
					wc_delete_product_transients( $id );
				}
			}
		}

		$parent_keys = array( SITO_Offer::META_START, SITO_Offer::META_END, SITO_Offer::META_CATEGORY, self::META_ASSIGNED, self::META_SCHEDULE, self::META_APPLIED, self::META_RELEASED );
		$child_keys  = array( self::META_SCHEDULE, self::META_APPLIED, self::META_RELEASED );
		foreach ( $snapshot['ids'] as $id ) {
			$keys = $id === $product_id ? $parent_keys : $child_keys;
			foreach ( $keys as $key ) {
				if ( isset( $snapshot['meta'][ $id ] ) && array_key_exists( $key, $snapshot['meta'][ $id ] ) ) {
					update_post_meta( $id, $key, $snapshot['meta'][ $id ][ $key ] );
				} else {
					delete_post_meta( $id, $key );
				}
			}
		}

		$product = wc_get_product( $product_id );
		if ( $product ) {
			$current_cats = array_map( 'intval', $product->get_category_ids() );
			$target_cats  = array_map( 'intval', $snapshot['cats'] );
			sort( $current_cats );
			sort( $target_cats );
			if ( $current_cats !== $target_cats ) {
				$product->set_category_ids( $snapshot['cats'] );
				$product->save();
			}
		}

		$prev = $snapshot['offer'];
		if ( ! $prev ) {
			// No previous offer to restore: never leave a plugin-assigned category behind.
			self::remove_category( $product_id );
			self::invalidate( $product_id, 'rolled_back' );
			return true;
		}
		if ( (int) $prev['end'] <= $now ) {
			self::expire_offer( $product_id, 'expired_reconcile' );
			return true;
		}
		if ( ! self::is_participating( $product_id, $prev, false ) ) {
			// The stored configuration was not a valid, owned offer before this attempt.
			self::remove_category( $product_id );
			self::invalidate( $product_id, 'rolled_back' );
			return true;
		}
		$rescheduled = self::schedule( $product_id, $prev, $now );
		if ( ! $rescheduled['ok'] ) {
			// Never leave a plugin-assigned category without a reliable expiry job.
			self::remove_category( $product_id );
		}
		self::invalidate( $product_id, 'rolled_back' );
		return (bool) $rescheduled['ok'];
	}

	/**
	 * Sync variable parent price data and clear transients.
	 *
	 * @param int $product_id Parent ID.
	 */
	private static function sync_variable( $product_id ) {
		if ( class_exists( 'WC_Product_Variable' ) ) {
			WC_Product_Variable::sync( $product_id );
		}
		wc_delete_product_transients( $product_id );
	}

	/**
	 * Action Scheduler callback for offer start.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function handle_start( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! self::wc_supported() ) {
			return;
		}
		$offer = SITO_Offer::get_raw( $product_id );
		if ( ! $offer ) {
			self::cancel( $product_id );
			return;
		}
		$now = time();
		if ( $now < (int) $offer['start'] ) {
			$scheduled = self::schedule( $product_id, $offer, $now );
			if ( ! $scheduled['ok'] ) {
				self::remove_category( $product_id );
			}
			return;
		}
		if ( $now >= (int) $offer['end'] ) {
			// Ran late, after expiry: never assign the category, just clean up.
			self::expire_offer( $product_id, 'late_start' );
			return;
		}

		++self::$busy;
		try {
			$product = wc_get_product( $product_id );
			$valid   = $product && in_array( $product->get_type(), array( 'simple', 'variable' ), true );
			if ( ! $valid || ! term_exists( (int) $offer['category'], 'product_cat' ) || ! self::is_participating( $product_id, $offer, true ) ) {
				// Revalidation failed: never put products without a valid discount into the promotional category.
				self::remove_category( $product_id );
				self::invalidate( $product_id, 'start_invalid' );
				return;
			}
			// The expiry job is essential: recover it if missing and never assign the category without it.
			$scheduled = self::schedule( $product_id, $offer, $now );
			if ( ! $scheduled['ok'] ) {
				self::remove_category( $product_id );
				self::invalidate( $product_id, 'start_invalid' );
				return;
			}
			self::assign_category( $product_id, $offer['category'] );
			// Invalidate even when the category was already present and no taxonomy change happened.
			self::invalidate( $product_id, 'activated' );
		} finally {
			--self::$busy;
		}
		do_action( 'sito_offer_started', $product_id );
	}

	/**
	 * Action Scheduler callback for offer expiry.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function handle_expire( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! self::wc_supported() ) {
			return;
		}
		$offer = SITO_Offer::get_raw( $product_id );
		if ( ! $offer ) {
			self::cancel( $product_id );
			return;
		}
		$now = time();
		if ( $now < (int) $offer['end'] ) {
			$scheduled = self::schedule( $product_id, $offer, $now );
			if ( ! $scheduled['ok'] ) {
				// An early expiry callback must not leave the promo category without a reliable expiry job.
				self::remove_category( $product_id );
				self::invalidate( $product_id, 'expire_reschedule_failed' );
			}
			return;
		}
		self::expire_offer( $product_id, 'expired' );
		do_action( 'sito_offer_expired', $product_id );
	}

	/**
	 * Explicitly finish an expired offer: remove owned categories, refresh expired
	 * variable prices, then delete configuration and ownership metadata. Native sale
	 * dates are left untouched (past dates keep WooCommerce's sale price inactive and
	 * any independent schedule created by the administrator is preserved).
	 *
	 * @param int    $product_id Product ID.
	 * @param string $reason     Cache invalidation reason.
	 */
	public static function expire_offer( $product_id, $reason = 'expired' ) {
		$product_id = (int) $product_id;
		++self::$busy;
		try {
			$raw = SITO_Offer::get_raw( $product_id );
			if ( $raw ) {
				self::$just_expired[ $product_id ] = $raw;
			}
			self::cancel( $product_id );
			self::remove_category( $product_id );
			self::refresh_expired_variable_prices( $product_id );
			self::delete_offer_meta( $product_id );
			self::invalidate( $product_id, $reason, $raw ? (int) $raw['category'] : 0 );
		} finally {
			--self::$busy;
		}
	}

	/**
	 * Refresh expired variable offer prices the way WooCommerce's own scheduled-sale
	 * helper does. WooCommerce 11.x can leave a variation's stored _price meta and
	 * the parent's price range at the sale value after a variation sale ends, because
	 * its end handler compares the date-aware edit price with the regular price.
	 *
	 * @param int $product_id Parent product ID.
	 */
	private static function refresh_expired_variable_prices( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product || ! $product->is_type( 'variable' ) ) {
			return;
		}
		$now  = time();
		$done = false;
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
				continue;
			}
			if ( ! self::is_schedule_owned( $variation, $child_id, $product_id ) ) {
				continue;
			}
			$date_to = $variation->get_date_on_sale_to( 'edit' );
			if ( $date_to && $date_to->getTimestamp() <= $now && function_exists( 'wc_apply_sale_state_for_product' ) ) {
				wc_apply_sale_state_for_product( $variation, 'end' );
				$done = true;
			}
		}
		if ( ! $done && class_exists( 'WC_Product_Variable' ) ) {
			WC_Product_Variable::sync( $product_id );
		}
		wc_delete_product_transients( $product_id );
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			WC_Cache_Helper::get_transient_version( 'product', true );
		}
	}

	/**
	 * Whether a product needs offer reconciliation: it has offer configuration,
	 * plugin ownership metadata, or (for variable parents) owned variation metadata.
	 *
	 * Ordinary products return false after the cached meta read (and at most one
	 * lightweight lookup for variation ownership), so no product objects are loaded,
	 * no metadata is written and no caches or scheduled actions are touched.
	 *
	 * @param int             $product_id     Product ID.
	 * @param WC_Product|null $product        Product object when already available.
	 * @param bool|null       $check_children Whether to look for variation ownership meta.
	 * @return bool
	 */
	public static function has_offer_state( $product_id, $product = null, $check_children = null ) {
		$meta = get_post_meta( $product_id );
		if ( is_array( $meta ) ) {
			$keys = array( SITO_Offer::META_START, SITO_Offer::META_END, SITO_Offer::META_CATEGORY, self::META_ASSIGNED, self::META_SCHEDULE, self::META_APPLIED, self::META_RELEASED );
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $meta ) ) {
					return true;
				}
			}
		}
		if ( null === $check_children ) {
			if ( $product instanceof WC_Product ) {
				$check_children = $product->is_type( 'variable' );
			} else {
				$check_children = 'product' === get_post_type( $product_id );
			}
		}
		if ( ! $check_children ) {
			return false;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$child_meta = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.meta_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE p.post_parent = %d AND p.post_type = 'product_variation'
				AND pm.meta_key IN (%s, %s, %s) LIMIT 1",
				$product_id,
				self::META_SCHEDULE,
				self::META_APPLIED,
				self::META_RELEASED
			)
		);
		return ! empty( $child_meta );
	}

	/**
	 * Reconcile a product's offer state with its current prices, native schedules and category.
	 * Called after external saves (admin, Bulk Edit, REST API), on activation and on upgrade.
	 *
	 * @param int             $product_id     Product ID.
	 * @param string          $reason         Cache invalidation reason.
	 * @param WC_Product|null $product        Product object when already available.
	 * @param bool|null       $check_children Whether to look for variation ownership meta.
	 */
	public static function reconcile_product( $product_id, $reason = 'reconciled', $product = null, $check_children = null ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 || ! self::wc_supported() ) {
			return;
		}
		if ( ! self::has_offer_state( $product_id, $product, $check_children ) ) {
			return;
		}
		$raw = SITO_Offer::get_raw( $product_id );
		if ( ! $raw ) {
			self::cleanup_orphan_ownership( $product_id, $reason );
			return;
		}
		$now = time();
		if ( (int) $raw['end'] <= $now ) {
			self::expire_offer( $product_id, 'expired_reconcile' );
			return;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			self::expire_offer( $product_id, 'invalid_product' );
			return;
		}

		$offer = SITO_Offer::get( $product_id );
		++self::$busy;
		try {
			if ( ! $offer ) {
				// Selected category was deleted: never assign it; cleanup happens at expiry.
				self::remove_category( $product_id );
				if ( 'variable' === $product->get_type() ) {
					$changed = self::reconcile_variable( $product, $raw, $now );
					if ( $changed ) {
						self::sync_variable( $product_id );
					}
				}
				self::schedule( $product_id, $raw, $now );
				self::invalidate( $product_id, 'category_missing' );
				return;
			}

			$active = $now >= (int) $raw['start'] && $now < (int) $raw['end'];
			if ( 'simple' === $product->get_type() ) {
				// Evaluate ownership on every save so a manual future-date change drops stale
				// ownership metadata instead of waiting until the offer start time.
				$owned = self::is_schedule_owned( $product, $product_id );
				// Recover missing jobs first; the category is only kept/assigned when the expiry job exists.
				$scheduled = self::schedule( $product_id, $raw, $now );
				if ( $active && $scheduled['ok'] && $owned && self::is_participating( $product_id, $raw, true ) ) {
					self::assign_category( $product_id, $raw['category'] );
				} else {
					self::remove_category( $product_id );
				}
				if ( $active ) {
					self::invalidate( $product_id, $reason );
				}
				return;
			}

			$changed   = self::reconcile_variable( $product, $raw, $now );
			if ( $changed ) {
				self::sync_variable( $product_id );
			}
			$scheduled = self::schedule( $product_id, $raw, $now );
			if ( $active && $scheduled['ok'] ) {
				$participating = false;
				foreach ( $product->get_children() as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( ! $variation || ! SITO_Offer::has_valid_sale_price( $variation ) || ! self::is_schedule_owned( $variation, $child_id, $product_id ) ) {
						continue;
					}
					$current = self::current_schedule( $variation );
					if ( $current[0] === (int) $raw['start'] && $current[1] === (int) $raw['end'] ) {
						$participating = true;
						break;
					}
				}
				if ( $participating ) {
					self::assign_category( $product_id, $raw['category'] );
				} else {
					self::remove_category( $product_id );
				}
			} else {
				self::remove_category( $product_id );
			}
			if ( $active || $changed ) {
				self::invalidate( $product_id, $reason );
			}
		} finally {
			--self::$busy;
		}
	}

	/**
	 * Reconcile variation schedules/prices for a variable parent. Must be called inside busy guard.
	 *
	 * @param WC_Product_Variable $parent Parent product.
	 * @param array               $offer  Raw offer data.
	 * @param int                 $now    Current timestamp.
	 * @return bool Whether any variation schedule or ownership changed.
	 */
	private static function reconcile_variable( $parent, $offer, $now ) {
		$parent_id = $parent->get_id();
		$changed   = false;
		foreach ( $parent->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
				continue;
			}
			$had_ownership = metadata_exists( 'post', $child_id, self::META_SCHEDULE )
				|| metadata_exists( 'post', $child_id, self::META_APPLIED );
			$owned         = self::is_schedule_owned( $variation, $child_id, $parent_id );
			$released      = (int) get_post_meta( $child_id, self::META_RELEASED, true ) === (int) $parent_id;
			if ( $had_ownership && ! $owned ) {
				// The admin manually changed or cleared a plugin-owned schedule: keep that
				// variation independent so reconciliation never writes the offer back over it.
				update_post_meta( $child_id, self::META_RELEASED, (int) $parent_id );
				$released = true;
			}
			$valid = SITO_Offer::has_valid_sale_price( $variation );
			if ( ! $valid ) {
				if ( $owned ) {
					// Sale price removed: release the plugin-owned schedule.
					$variation->set_date_on_sale_from( null );
					$variation->set_date_on_sale_to( null );
					$variation->save();
					delete_post_meta( $child_id, self::META_SCHEDULE );
					delete_post_meta( $child_id, self::META_APPLIED );
					$changed = true;
				}
				continue;
			}
			if ( $released ) {
				// Independently scheduled or manually overridden variation: leave untouched.
				continue;
			}
			$current = self::current_schedule( $variation );
			$matches = $current[0] === (int) $offer['start'] && $current[1] === (int) $offer['end'];
			if ( $owned ) {
				if ( ! $matches ) {
					// Owned schedule no longer matches the stored offer window: rewrite it.
					self::write_owned_schedule( $variation, $child_id, $offer['start'], $offer['end'], $parent_id );
					$changed = true;
				}
				continue;
			}
			if ( ! self::schedule_blocks_offer( $current ) ) {
				// New variation with a valid sale price and no schedule of its own: add it to the offer.
				self::write_owned_schedule( $variation, $child_id, $offer['start'], $offer['end'], $parent_id );
				$changed = true;
			} else {
				// Independent blocking schedule: preserve it and exclude the variation until re-save.
				update_post_meta( $child_id, self::META_RELEASED, (int) $parent_id );
			}
		}
		return $changed;
	}

	/**
	 * Clean ownership metadata when no offer configuration exists for a product.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $reason     Reason.
	 */
	private static function cleanup_orphan_ownership( $product_id, $reason ) {
		$has_owned = metadata_exists( 'post', $product_id, self::META_ASSIGNED )
			|| metadata_exists( 'post', $product_id, self::META_SCHEDULE )
			|| metadata_exists( 'post', $product_id, self::META_APPLIED )
			|| metadata_exists( 'post', $product_id, self::META_RELEASED );
		$product   = wc_get_product( $product_id );
		$children  = array();
		if ( $product && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$children[] = $child_id;
				if ( metadata_exists( 'post', $child_id, self::META_SCHEDULE ) || metadata_exists( 'post', $child_id, self::META_APPLIED ) || metadata_exists( 'post', $child_id, self::META_RELEASED ) ) {
					$has_owned = true;
				}
			}
		}
		if ( ! $has_owned ) {
			return;
		}
		++self::$busy;
		try {
			self::cancel( $product_id );
			self::remove_category( $product_id );
			delete_post_meta( $product_id, self::META_SCHEDULE );
			delete_post_meta( $product_id, self::META_APPLIED );
			delete_post_meta( $product_id, self::META_RELEASED );
			foreach ( $children as $child_id ) {
				delete_post_meta( $child_id, self::META_SCHEDULE );
				delete_post_meta( $child_id, self::META_APPLIED );
				delete_post_meta( $child_id, self::META_RELEASED );
			}
			self::invalidate( $product_id, $reason );
		} finally {
			--self::$busy;
		}
	}

	/**
	 * WooCommerce product save hook (admin, REST, Bulk Edit, CRUD).
	 *
	 * @param int             $product_id Product ID.
	 * @param WC_Product|null $product    Product.
	 */
	public static function on_product_saved( $product_id, $product = null ) {
		if ( self::$busy > 0 ) {
			return;
		}
		if ( $product instanceof WC_Product ) {
			if ( $product->is_type( 'variation' ) ) {
				self::on_variation_saved( $product_id, $product );
				return;
			}
			if ( ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
				return;
			}
			self::reconcile_product( $product_id, 'product_saved', $product, $product->is_type( 'variable' ) );
			return;
		}
		self::reconcile_product( $product_id, 'product_saved' );
	}

	/**
	 * WooCommerce variation save hook.
	 *
	 * @param int             $variation_id Variation ID.
	 * @param WC_Product|null $variation    Variation.
	 */
	public static function on_variation_saved( $variation_id, $variation = null ) {
		if ( self::$busy > 0 ) {
			return;
		}
		$parent_id = 0;
		if ( $variation instanceof WC_Product ) {
			$parent_id = (int) $variation->get_parent_id();
		}
		if ( ! $parent_id ) {
			$parent_id = (int) wp_get_post_parent_id( (int) $variation_id );
		}
		if ( $parent_id > 0 ) {
			self::reconcile_product( $parent_id, 'variation_saved', null, true );
		}
	}

	/**
	 * Whether a posted plugin save request is authentic for a product.
	 *
	 * @param int $product_id Product ID.
	 * @return bool
	 */
	private static function admin_request_valid( $product_id ) {
		if ( ! isset( $_POST['sito_offer_nonce'] ) ) {
			return false;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['sito_offer_nonce'] ) );
		return wp_verify_nonce( $nonce, 'sito_save_offer' ) && current_user_can( 'edit_product', (int) $product_id );
	}

	/**
	 * Capture the raw pricing state of a product (and its variations) before
	 * WooCommerce persists an admin product save.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function admin_capture_product_pricing( $product ) {
		if ( ! self::wc_supported() || ! $product instanceof WC_Product || $product->is_type( 'variation' ) ) {
			return;
		}
		$product_id = (int) $product->get_id();
		if ( $product_id <= 0 || ! self::admin_request_valid( $product_id ) ) {
			return;
		}
		if ( ! isset( self::$pre_save_pricing[ $product_id ] ) ) {
			self::$pre_save_pricing[ $product_id ] = self::read_pricing_state( $product_id );
		}
		if ( $product->is_type( 'variable' ) ) {
			$children = array_map( 'intval', $product->get_children() );
			self::$pre_save_children[ $product_id ] = $children;
			foreach ( $children as $child_id ) {
				if ( $child_id > 0 && ! isset( self::$pre_save_pricing[ $child_id ] ) ) {
					self::$pre_save_pricing[ $child_id ] = self::read_pricing_state( $child_id );
				}
			}
		}
	}

	/**
	 * Capture the raw pricing state of a variation before WooCommerce persists it.
	 *
	 * @param WC_Product $variation Variation being saved.
	 * @param int|string $i         Posted variation loop index.
	 */
	public static function admin_capture_variation_pricing( $variation, $i ) {
		if ( ! self::wc_supported() || ! $variation instanceof WC_Product || ! $variation->is_type( 'variation' ) ) {
			return;
		}
		$variation_id = (int) $variation->get_id();
		$index        = is_numeric( $i ) ? (int) $i : -1;
		if ( $variation_id <= 0 || $index < 0 || ! isset( $_POST['variable_post_id'][ $index ] ) || (int) $_POST['variable_post_id'][ $index ] !== $variation_id ) {
			return;
		}
		if ( ! isset( self::$pre_save_pricing[ $variation_id ] ) ) {
			self::$pre_save_pricing[ $variation_id ] = self::read_pricing_state( $variation_id );
		}
	}

	/**
	 * Clear captured pre-save pricing state after a product admin save completes.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function clear_pre_save_pricing( $product_id ) {
		$product_id = (int) $product_id;
		$children   = isset( self::$pre_save_children[ $product_id ] ) ? self::$pre_save_children[ $product_id ] : array();
		unset( self::$pre_save_pricing[ $product_id ], self::$pre_save_children[ $product_id ] );
		foreach ( $children as $child_id ) {
			unset( self::$pre_save_pricing[ (int) $child_id ] );
		}
	}

	/**
	 * Restore the exact plugin-owned schedule before WooCommerce saves a product from
	 * the admin form when its date-only sale inputs still represent the stored offer dates.
	 *
	 * WooCommerce normalises posted sale dates to 00:00:00 / 23:59:59 in the PHP default
	 * timezone before saving. That automatic rewrite is not a manual schedule change; the
	 * exact offer timestamps must survive unrelated edits while genuinely modified or
	 * cleared WooCommerce date inputs are left untouched.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public static function admin_preserve_product_schedule( $product ) {
		if ( ! self::wc_supported() || ! $product instanceof WC_Product || $product->is_type( 'variation' ) ) {
			return;
		}
		$product_id = (int) $product->get_id();
		if ( $product_id <= 0 || ! self::admin_request_valid( $product_id ) ) {
			return;
		}
		$raw = SITO_Offer::get_raw( $product_id );
		if ( ! $raw || (int) $raw['end'] <= time() ) {
			return;
		}
		$stored = array(
			'from' => (int) $raw['start'],
			'to'   => (int) $raw['end'],
		);
		$posted = array(
			'from' => isset( $_POST['_sale_price_dates_from'] ) ? wc_clean( wp_unslash( $_POST['_sale_price_dates_from'] ) ) : null,
			'to'   => isset( $_POST['_sale_price_dates_to'] ) ? wc_clean( wp_unslash( $_POST['_sale_price_dates_to'] ) ) : null,
		);
		self::restore_schedule_from_posted_dates( $product, $stored, $posted );
	}

	/**
	 * Restore the exact plugin-owned variation schedule before WooCommerce saves a
	 * variation from the variations AJAX endpoint when its date-only inputs still
	 * represent the stored variation schedule dates.
	 *
	 * @param WC_Product $variation Variation being saved.
	 * @param int|string $i         Posted variation loop index.
	 */
	public static function admin_preserve_variation_schedule( $variation, $i ) {
		if ( ! self::wc_supported() || ! $variation instanceof WC_Product || ! $variation->is_type( 'variation' ) ) {
			return;
		}
		$variation_id = (int) $variation->get_id();
		$index        = is_numeric( $i ) ? (int) $i : -1;
		if ( $variation_id <= 0 || $index < 0 || ! isset( $_POST['variable_post_id'][ $index ] ) || (int) $_POST['variable_post_id'][ $index ] !== $variation_id ) {
			return;
		}
		$stored = self::stored_schedule( $variation_id );
		if ( ! $stored || $stored[1] <= time() ) {
			return;
		}
		$posted = array(
			'from' => isset( $_POST['variable_sale_price_dates_from'][ $index ] ) ? wc_clean( wp_unslash( $_POST['variable_sale_price_dates_from'][ $index ] ) ) : null,
			'to'   => isset( $_POST['variable_sale_price_dates_to'][ $index ] ) ? wc_clean( wp_unslash( $_POST['variable_sale_price_dates_to'][ $index ] ) ) : null,
		);
		self::restore_schedule_from_posted_dates(
			$variation,
			array(
				'from' => $stored[0],
				'to'   => $stored[1],
			),
			$posted
		);
	}

	/**
	 * Apply exact stored timestamps to a product object for each posted date-only
	 * WooCommerce input that still matches the stored date in the site timezone.
	 *
	 * @param WC_Product $product Product or variation object.
	 * @param array      $stored  Stored timestamps: from/to.
	 * @param array      $posted  Raw posted date-only inputs: from/to (null when absent).
	 */
	private static function restore_schedule_from_posted_dates( $product, $stored, $posted ) {
		if ( is_string( $posted['from'] ) && '' !== $posted['from'] && $posted['from'] === SITO_Offer::format_gregorian_date( (int) $stored['from'] ) ) {
			$product->set_date_on_sale_from( SITO_Offer::wc_date( (int) $stored['from'] ) );
		}
		if ( is_string( $posted['to'] ) && '' !== $posted['to'] && $posted['to'] === SITO_Offer::format_gregorian_date( (int) $stored['to'] ) ) {
			$product->set_date_on_sale_to( SITO_Offer::wc_date( (int) $stored['to'] ) );
		}
	}

	/**
	 * Assign the offer category to a product, tracking only categories the plugin added.
	 *
	 * @param int $product_id Product ID.
	 * @param int $category   Category term ID.
	 * @return bool Whether the category was newly added.
	 */
	public static function assign_category( $product_id, $category ) {
		$product_id = (int) $product_id;
		$category   = (int) $category;
		if ( $category <= 0 || ! term_exists( $category, 'product_cat' ) ) {
			return false;
		}
		++self::$busy;
		try {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				return false;
			}
			$current = array_map( 'intval', $product->get_category_ids() );
			if ( in_array( $category, $current, true ) ) {
				// Already assigned before or during the offer: nothing to add, no ownership to claim.
				return false;
			}
			$current[] = $category;
			$product->set_category_ids( $current );
			$product->save();

			$assigned = get_post_meta( $product_id, self::META_ASSIGNED, true );
			$assigned = is_array( $assigned ) ? array_map( 'intval', $assigned ) : array();
			$assigned[] = $category;
			update_post_meta( $product_id, self::META_ASSIGNED, array_values( array_unique( $assigned ) ) );

			self::invalidate( $product_id, 'category_assigned', $category );
			return true;
		} finally {
			--self::$busy;
		}
	}

	/**
	 * Remove only the categories the plugin assigned, preserving all others.
	 *
	 * @param int $product_id Product ID.
	 * @return bool Whether categories were removed.
	 */
	public static function remove_category( $product_id ) {
		$product_id = (int) $product_id;
		$assigned   = get_post_meta( $product_id, self::META_ASSIGNED, true );
		if ( ! is_array( $assigned ) || empty( $assigned ) ) {
			if ( metadata_exists( 'post', $product_id, self::META_ASSIGNED ) ) {
				delete_post_meta( $product_id, self::META_ASSIGNED );
			}
			return false;
		}
		$assigned = array_map( 'intval', $assigned );
		$removed  = false;
		++self::$busy;
		try {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$current   = array_map( 'intval', $product->get_category_ids() );
				$remaining = array_values( array_diff( $current, $assigned ) );
				if ( count( $remaining ) !== count( $current ) ) {
					$product->set_category_ids( $remaining );
					$product->save();
					$removed = true;
				}
			}
			delete_post_meta( $product_id, self::META_ASSIGNED );
			if ( $removed ) {
				self::invalidate( $product_id, 'category_removed' );
			}
		} finally {
			--self::$busy;
		}
		return $removed;
	}

	/**
	 * Invalidate product, archive and known page-cache entries after a state change.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $reason     Transition reason (passed to the integration hook).
	 * @param int    $category   Related product category term ID (optional).
	 */
	public static function invalidate( $product_id, $reason = 'updated', $category = 0 ) {
		$product_id = (int) $product_id;
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $product_id );
		}
		if ( class_exists( 'WC_Cache_Helper' ) ) {
			// Bump the product query/price cache version (shop and category archives).
			WC_Cache_Helper::get_transient_version( 'product', true );
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $product_id );
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		if ( $product && $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				if ( function_exists( 'wc_delete_product_transients' ) ) {
					wc_delete_product_transients( $child_id );
				}
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $child_id );
				}
			}
		}
		if ( class_exists( 'SITO_Frontend' ) ) {
			SITO_Frontend::flush_cache();
		}

		// WP Rocket (optional, guarded): targeted product, shop and related term caches only.
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $product_id );
			$shop_id = function_exists( 'wc_get_page_id' ) ? wc_get_page_id( 'shop' ) : 0;
			if ( $shop_id > 0 ) {
				rocket_clean_post( $shop_id );
			}
		}
		if ( function_exists( 'rocket_clean_term' ) ) {
			$term_ids = array();
			if ( $category > 0 ) {
				$term_ids[] = (int) $category;
			}
			if ( $product ) {
				$term_ids = array_merge( $term_ids, array_map( 'intval', $product->get_category_ids() ) );
			}
			foreach ( array_unique( $term_ids ) as $term_id ) {
				if ( $term_id > 0 ) {
					rocket_clean_term( $term_id, 'product_cat' );
				}
			}
		}

		/**
		 * Documented cache integration hook. External page caches/CDNs can purge
		 * product, shop and archive pages containing product grids from here.
		 *
		 * @param int    $product_id Product ID.
		 * @param string $reason     Transition reason.
		 */
		do_action( 'sito_offer_invalidated', $product_id, $reason );
	}
}
