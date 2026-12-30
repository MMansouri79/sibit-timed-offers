<?php
/**
 * Product Data -> General panel fields and validation.
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the collapsed Timed Offer Settings section to the native General panel.
 */
class SITO_Admin {

	/**
	 * Hook admin integration.
	 */
	public static function init() {
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'render_fields' ) );
		// Priority 20: WooCommerce has already saved prices and variations.
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save' ), 20, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Load the small admin stylesheet on product edit screens only.
	 *
	 * @param string $hook Current admin page.
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'product' === $screen->post_type ) {
			wp_enqueue_style( 'sito-admin', SITO_URL . 'assets/css/admin.css', array(), SITO_VERSION );
			wp_enqueue_script( 'sito-jalali', SITO_URL . 'assets/js/sito-jalali.js', array(), SITO_VERSION, true );
			wp_enqueue_script( 'sito-admin-picker', SITO_URL . 'assets/js/sito-admin-picker.js', array( 'sito-jalali' ), SITO_VERSION, true );
		}
	}

	/**
	 * Render the collapsed section inside Product Data -> General.
	 */
	public static function render_fields() {
		global $post;
		$product_id = $post ? (int) $post->ID : 0;
		$start_ts   = (int) get_post_meta( $product_id, SITO_Offer::META_START, true );
		$end_ts     = (int) get_post_meta( $product_id, SITO_Offer::META_END, true );
		$category   = (int) get_post_meta( $product_id, SITO_Offer::META_CATEGORY, true );
		$start      = $start_ts > 0 ? SITO_Offer::format_jalali_local( $start_ts, true ) : '';
		$end        = $end_ts > 0 ? SITO_Offer::format_jalali_local( $end_ts, true ) : '';
		$today      = SITO_Jalali::from_timestamp( (int) time() );
		$today_attr = $today
			? sprintf( ' data-today-jy="%d" data-today-jm="%d" data-today-jd="%d"', (int) $today['jy'], (int) $today['jm'], (int) $today['jd'] )
			: '';
		$timezone   = wp_timezone_string();
		$offset     = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'P' );
		?>
		<div class="options_group sito-offer">
			<details class="sito-offer__details">
				<summary class="sito-offer__summary"><?php esc_html_e( 'Timed Offer Settings', 'sibit-timed-offers' ); ?></summary>
				<div class="sito-offer__body">
					<p class="form-field sito-offer__field sito-offer__field--datetime">
						<label for="sito_offer_start"><?php esc_html_e( 'Offer start date and time', 'sibit-timed-offers' ); ?></label>
						<span class="sito-picker" data-sito-picker data-sito-picker-for="sito_offer_start"<?php echo $today_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
							<span class="sito-picker__control">
								<input type="text" id="sito_offer_start" name="sito_offer_start" class="sito-picker__input" data-sito-picker-input value="<?php echo esc_attr( $start ); ?>" placeholder="۱۴۰۵/۱۰/۱۰ ۱۰:۳۰" dir="rtl" autocomplete="off" inputmode="numeric" spellcheck="false" aria-describedby="sito-offer-timezone" />
								<button type="button" class="button sito-picker__toggle" data-sito-picker-toggle aria-label="<?php esc_attr_e( 'Open calendar', 'sibit-timed-offers' ); ?>" title="<?php esc_attr_e( 'Open calendar', 'sibit-timed-offers' ); ?>"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span></button>
								<button type="button" class="button-link sito-picker__clear" data-sito-picker-clear><?php esc_html_e( 'Clear', 'sibit-timed-offers' ); ?></button>
							</span>
							<span class="sito-picker__popup" data-sito-picker-popup hidden dir="rtl"></span>
						</span>
					</p>
					<p class="form-field sito-offer__field sito-offer__field--datetime">
						<label for="sito_offer_end"><?php esc_html_e( 'Offer expiration date and time', 'sibit-timed-offers' ); ?></label>
						<span class="sito-picker" data-sito-picker data-sito-picker-for="sito_offer_end"<?php echo $today_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
							<span class="sito-picker__control">
								<input type="text" id="sito_offer_end" name="sito_offer_end" class="sito-picker__input" data-sito-picker-input value="<?php echo esc_attr( $end ); ?>" placeholder="۱۴۰۵/۱۰/۱۰ ۱۰:۳۰" dir="rtl" autocomplete="off" inputmode="numeric" spellcheck="false" aria-describedby="sito-offer-timezone" />
								<button type="button" class="button sito-picker__toggle" data-sito-picker-toggle aria-label="<?php esc_attr_e( 'Open calendar', 'sibit-timed-offers' ); ?>" title="<?php esc_attr_e( 'Open calendar', 'sibit-timed-offers' ); ?>"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span></button>
								<button type="button" class="button-link sito-picker__clear" data-sito-picker-clear><?php esc_html_e( 'Clear', 'sibit-timed-offers' ); ?></button>
							</span>
							<span class="sito-picker__popup" data-sito-picker-popup hidden dir="rtl"></span>
						</span>
					</p>
					<p class="description sito-offer__timezone" id="sito-offer-timezone">
						<?php
						printf(
							/* translators: 1: site timezone name, 2: UTC offset */
							esc_html__( 'Calendar: Jalali (Solar Hijri). Site timezone: %1$s (UTC%2$s). Dates are stored internally as Unix timestamps in the site timezone.', 'sibit-timed-offers' ),
							esc_html( $timezone ),
							esc_html( $offset )
						);
						?>
					</p>
					<p class="form-field sito-offer__field">
						<label for="sito_offer_category"><?php esc_html_e( 'Offer product category', 'sibit-timed-offers' ); ?></label>
						<?php
						wp_dropdown_categories(
							array(
								'taxonomy'          => 'product_cat',
								'name'              => 'sito_offer_category',
								'id'                => 'sito_offer_category',
								'class'             => 'sito-offer__select',
								'selected'          => $category,
								'hierarchical'      => true,
								'hide_empty'        => false,
								'orderby'           => 'name',
								'value_field'       => 'term_id',
								'show_option_none'  => __( '— Select category —', 'sibit-timed-offers' ),
								'option_none_value' => '',
							)
						);
						?>
					</p>
					<p class="form-field sito-offer__clear">
						<label for="sito_offer_clear">
							<input type="checkbox" id="sito_offer_clear" name="sito_offer_clear" value="1" />
							<?php esc_html_e( 'Clear timed offer (removes the schedule and any category added by the plugin)', 'sibit-timed-offers' ); ?>
						</label>
					</p>
					<p class="description sito-offer__help">
						<?php
						printf(
							/* translators: %s: site timezone */
							esc_html__( 'Dates use the site timezone (%s). The sale price is the existing WooCommerce Sale Price; no extra pricing fields are used. Leave all three fields empty or tick the clear box to remove the offer.', 'sibit-timed-offers' ),
							esc_html( $timezone )
						);
						?>
					</p>
					<?php wp_nonce_field( 'sito_save_offer', 'sito_offer_nonce' ); ?>
				</div>
			</details>
		</div>
		<?php
	}

	/**
	 * Validate and save the offer on product save.
	 *
	 * @param int $post_id Product ID.
	 */
	public static function save( $post_id ) {
		if ( ! isset( $_POST['sito_offer_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['sito_offer_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'sito_save_offer' ) || ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}
		if ( ! SITO_Lifecycle::wc_supported() ) {
			self::error(
				sprintf(
					/* translators: %s: minimum WooCommerce version */
					__( 'Timed offer not saved: WooCommerce %s or newer is required.', 'sibit-timed-offers' ),
					SITO_Lifecycle::MIN_WC
				)
			);
			return;
		}

		$raw_stored     = SITO_Offer::get_raw( $post_id );
		$stored_expired = $raw_stored && (int) $raw_stored['end'] <= time();
		$just_expired   = SITO_Lifecycle::recently_expired_offer( $post_id );
		// An expired stored offer is never treated as an active previous offer.
		$previous  = ( $raw_stored && ! $stored_expired ) ? SITO_Offer::get( $post_id ) : null;
		$raw_start = isset( $_POST['sito_offer_start'] ) ? sanitize_text_field( wp_unslash( $_POST['sito_offer_start'] ) ) : '';
		$raw_end   = isset( $_POST['sito_offer_end'] ) ? sanitize_text_field( wp_unslash( $_POST['sito_offer_end'] ) ) : '';
		$raw_cat   = isset( $_POST['sito_offer_category'] ) ? sanitize_text_field( wp_unslash( $_POST['sito_offer_category'] ) ) : '';
		$clear     = ! empty( $_POST['sito_offer_clear'] );

		$start    = SITO_Offer::parse_local( $raw_start );
		$end      = SITO_Offer::parse_local( $raw_end );
		$category = '' === $raw_cat ? 0 : (int) $raw_cat;

		// Datetime-local inputs have minute precision: compare against the same round-trip.
		$stored_form_start = $raw_stored ? SITO_Offer::parse_local( SITO_Offer::format_local( (int) $raw_stored['start'] ) ) : 0;
		$stored_form_end   = $raw_stored ? SITO_Offer::parse_local( SITO_Offer::format_local( (int) $raw_stored['end'] ) ) : 0;
		if ( $stored_expired && ! $clear && $start === $stored_form_start && $end === $stored_form_end && $category === (int) $raw_stored['category'] ) {
			// v1.0.0 left expired configuration meta behind and pre-filled the form with it.
			// Saving the product unchanged cleans the expired offer instead of reapplying it.
			SITO_Lifecycle::expire_offer( $post_id, 'expired_admin_cleanup' );
			return;
		}

		$just_form_start = $just_expired ? SITO_Offer::parse_local( SITO_Offer::format_local( (int) $just_expired['start'] ) ) : 0;
		$just_form_end   = $just_expired ? SITO_Offer::parse_local( SITO_Offer::format_local( (int) $just_expired['end'] ) ) : 0;
		if ( ! $raw_stored && $just_expired && ! $clear && $start === $just_form_start && $end === $just_form_end && $category === (int) $just_expired['category'] ) {
			// WooCommerce saved the product before this callback ran, so reconciliation
			// already expired and cleaned the offer earlier in this request. The unchanged
			// expired form must not raise an error or reapply anything.
			return;
		}

		if ( $clear || ( '' === $raw_start && '' === $raw_end && '' === $raw_cat ) ) {
			if ( $stored_expired ) {
				// Never clear a past native schedule here: doing so would turn the old sale price into an active discount.
				SITO_Lifecycle::expire_offer( $post_id, 'expired_admin_cleanup' );
				return;
			}
			if ( ! $raw_stored && ! SITO_Lifecycle::has_offer_state( $post_id, null, false ) ) {
				// Ordinary product with nothing to clear: no product load, meta writes, jobs or cache work.
				$posted_type = isset( $_POST['product-type'] ) ? sanitize_title( wp_unslash( $_POST['product-type'] ) ) : '';
				$maybe_var   = 'variable' === $posted_type || '' === $posted_type;
				if ( ! $maybe_var || ! SITO_Lifecycle::has_offer_state( $post_id, null, true ) ) {
					return;
				}
			}
			$result = SITO_Lifecycle::apply_offer( $post_id, null, $previous );
			if ( is_wp_error( $result ) ) {
				self::error( $result->get_error_message() );
			}
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}
		$errors = array();
		if ( ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			$errors[] = __( 'Timed offer not saved: only simple and variable products are supported.', 'sibit-timed-offers' );
		}
		if ( '' === $raw_start || '' === $raw_end || '' === $raw_cat ) {
			$errors[] = __( 'Timed offer not saved: start, expiration and category are all required (or clear all three to remove the offer).', 'sibit-timed-offers' );
		}
		if ( '' !== $raw_start && ! $start ) {
			$errors[] = __( 'Timed offer not saved: the start date and time is invalid.', 'sibit-timed-offers' );
		}
		if ( '' !== $raw_end && ! $end ) {
			$errors[] = __( 'Timed offer not saved: the expiration date and time is invalid.', 'sibit-timed-offers' );
		}
		if ( $start && $end && $end <= $start ) {
			$errors[] = __( 'Timed offer not saved: the expiration must be later than the start.', 'sibit-timed-offers' );
		}
		if ( $end && $end <= time() ) {
			$errors[] = __( 'Timed offer not saved: the expiration date and time must be in the future.', 'sibit-timed-offers' );
		}
		if ( '' !== $raw_cat && ( $category <= 0 || ! term_exists( $category, 'product_cat' ) ) ) {
			$errors[] = __( 'Timed offer not saved: the selected product category is invalid.', 'sibit-timed-offers' );
		}

		if ( 'simple' === $product->get_type() && ! SITO_Offer::has_valid_sale_price( $product ) ) {
			$errors[] = __( 'Timed offer not saved: set a Sale Price that is lower than the Regular Price first.', 'sibit-timed-offers' );
		}
		if ( 'variable' === $product->get_type() ) {
			$eligibility = SITO_Lifecycle::variation_eligibility( $post_id );
			if ( 0 === (int) $eligibility['eligible'] ) {
				$errors[] = __( 'Timed offer not saved: at least one variation needs a valid Sale Price and must not have its own conflicting WooCommerce sale schedule.', 'sibit-timed-offers' );
			}
		}

		if ( $errors ) {
			foreach ( array_unique( $errors ) as $message ) {
				self::error( $message );
			}
			return;
		}

		if ( $previous && $raw_stored && $start === $stored_form_start && $end === $stored_form_end && $category === (int) $raw_stored['category'] ) {
			// The offer form is unchanged. WooCommerce already saved the product and
			// reconciliation preserved/dropped ownership based on the native schedule, so
			// avoid cancelling and re-registering jobs or cycling the category on every edit.
			return;
		}

		$result = SITO_Lifecycle::apply_offer(
			$post_id,
			array(
				'start'    => $start,
				'end'      => $end,
				'category' => $category,
			),
			$previous
		);
		if ( is_wp_error( $result ) ) {
			self::error( $result->get_error_message() );
			return;
		}
		if ( ! empty( $result['schedule_error'] ) ) {
			self::error( $result['schedule_error'] );
		}
		if ( ! empty( $result['conflicts'] ) ) {
			self::error(
				sprintf(
					/* translators: %d: number of variations left unchanged */
					_n(
						'Timed offer saved. %d variation already has its own sale schedule and was left unchanged.',
						'Timed offer saved. %d variations already have their own sale schedules and were left unchanged.',
						(int) $result['conflicts'],
						'sibit-timed-offers'
					),
					(int) $result['conflicts']
				)
			);
		}
	}

	/**
	 * Queue an admin error notice that survives the post-save redirect.
	 *
	 * @param string $message Message.
	 */
	private static function error( $message ) {
		if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
			WC_Admin_Meta_Boxes::add_error( $message );
		}
	}
}
