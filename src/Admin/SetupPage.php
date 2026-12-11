<?php
/** Resumable setup, local templates and law-pack notifications. */
declare(strict_types=1);

namespace TYStudio\TaxJP\Admin;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use RuntimeException;
use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Audit\AuditRuns;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\LawPack;
use TYStudio\TaxJP\Core\Transaction;
use TYStudio\TaxJP\Japan\Checkout;
use TYStudio\TaxJP\Japan\Settings;
use TYStudio\TaxJP\Japan\SetupStore;
use TYStudio\TaxJP\Japan\VirtualBilling;
use TYStudio\TaxJP\Reports\StoreOverview;
use TYStudio\TaxJP\Http\Request;

final class SetupPage {
	private const PAGE = 'tytj-setup';

	public static function menu(): void {
		$label = __( 'Shop dashboard and setup', 'tystudio-japanese-tax-and-store-records' );
		add_submenu_page( 'ty-tax-jp', $label, $label, current_user_can( 'manage_options' ) ? 'manage_options' : 'manage_woocommerce', self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * A link to the setup screen in this plugin's row on the Plugins screen, for users who can open it.
	 *
	 * @param array<int|string,string> $links Existing action links.
	 * @return array<int|string,string>
	 */
	public static function actionLinks( array $links ): array {
		if ( ! SetupStore::allowed() ) {
			return $links;
		}
		$setup = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Setup', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
		return array_merge( array( 'tytj-setup' => $setup ), $links );
	}

	/** Whether WordPress is showing the setup screen itself. */
	private static function on_setup_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof \WP_Screen && str_ends_with( (string) $screen->id, '_page_' . self::PAGE );
	}

	private static function url( int $step = 0 ): string {
		$url = add_query_arg( 'page', self::PAGE, admin_url( 'admin.php' ) );
		return $step ? add_query_arg( 'step', $step, $url ) : $url;
	}

	private static function nonce( string $operation, array $before, array $next = array() ): string {
		return 'tytj_setup|' . get_current_blog_id() . '|' . $operation . '|' . hash( 'sha256', serialize( array( $before, $next ) ) );
	}

	public static function observe(): void {
		if ( ! SetupStore::allowed() || wp_doing_ajax() ) {
			return; }
		$old = SetupStore::read();
		if ( ! $old['notice'] && ! $old['mail'] ) {
			return; }
		try {
			$version = LawPack::bundled()->version;
			if ( $old['seen'] === $version ) {
				return; }
			$next            = $old;
			$next['seen']    = $version;
			$next['pending'] = $old['notice'] && '' !== $old['seen'] ? $version : '';
			// Commit the observation before sending so concurrent requests do not send twice.
			SetupStore::save( $old, $next );
			if ( $old['mail'] && '' !== $old['seen'] ) {
				wp_mail(
					get_option( 'admin_email' ),
					__( 'TYStudio Japanese Tax and Store Records: tax rules updated', 'tystudio-japanese-tax-and-store-records' ),
					/* translators: %s: installed rule-pack version. */
					sprintf( __( 'Bundled rule version %s is now installed. Review its status and official sources in WordPress.', 'tystudio-japanese-tax-and-store-records' ), $version ) . "\n" . admin_url( 'admin.php?page=ty-tax-jp' )
				);
			}
		} catch ( Throwable $error ) {
			// A failed save leaves the earlier version intact for the next admin visit.
			return;
		}
	}

	public static function notice(): void {
		if ( ! SetupStore::allowed() || ! NoticeScope::applies() ) {
			return; }
		$state = SetupStore::read();
		// On the setup screen itself the introduction would point to the page already open.
		$intro = ! $state['complete'] && ! $state['intro_closed'] && ! self::on_setup_screen();
		if ( ! $intro && ! $state['pending'] ) {
			return; }
		$op = $intro ? 'dismiss_intro' : 'dismiss_pack';
		if ( ! $intro ) {
			/* translators: %s: installed rule-pack version. */
			$text = sprintf( __( 'Your bundled tax rules were updated to %s.', 'tystudio-japanese-tax-and-store-records' ), $state['pending'] );
		} elseif ( function_exists( 'WC' ) ) {
			$text = __( 'Start shop setup: choose your business type, Japanese checkout fields, delivery dates and update notices.', 'tystudio-japanese-tax-and-store-records' );
		} else {
			// Checkout and delivery fields exist only with WooCommerce.
			$text = __( 'In the first-time setup, choose your business type and update notices.', 'tystudio-japanese-tax-and-store-records' );
		}
		echo '<div class="notice notice-info"><p>' . esc_html( $text ) . ' ';
		echo '<a href="' . esc_url( $intro ? self::url() : admin_url( 'admin.php?page=ty-tax-jp' ) ) . '">' . esc_html( $intro ? __( 'Open shop setup', 'tystudio-japanese-tax-and-store-records' ) : __( 'Review tax rules', 'tystudio-japanese-tax-and-store-records' ) ) . '</a></p>';
		self::post_form( $op, self::nonce( $op, $state ) );
		// Its own id: the screens below the notice have their own submit buttons.
		submit_button( __( 'Dismiss notice', 'tystudio-japanese-tax-and-store-records' ), 'secondary small', 'submit', false, array( 'id' => 'tytj-dismiss-notice' ) );
		echo '</form></div>';
	}

	private static function post_form( string $op, string $nonce ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tytj_setup"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		wp_nonce_field( $nonce );
	}

	private static function check( string $action ): void {
		if ( ! SetupStore::allowed() || ! Request::posted() || ! Request::verify( $action ) ) {
			throw new DomainException( 'permission' ); }
	}

	private static function form_step( array $form ): int {
		if ( ! in_array( $form['step'] ?? null, array( '1', '2', '3' ), true ) ) {
			throw new DomainException( 'step' );
		}
		return (int) $form['step'];
	}

	/** Fields each setup step may submit. Other request fields are never read, previewed or saved. */
	private static function step_fields( int $step ): array {
		if ( 1 === $step ) {
			return array( 'industry' );
		}
		if ( 3 === $step ) {
			return array( 'notice', 'mail' );
		}
		$fields = array( 'checkout', 'delivery', 'closed', 'slots', 'delivery_calendar', 'lead_days', 'window_days', 'cutoff', 'virtual_controls', 'virtual_fields', 'checkout_choices' );
		for ( $n = 0; $n < 7; ++$n ) {
			$fields[] = 'closed_weekday_' . $n;
		}
		return array_merge( $fields, Settings::CHECKOUT_CHOICES );
	}

	/** Keep one step's fields and check their types. Settings::propose() then validates every value. */
	private static function step_form( int $step, array $source ): array {
		$form = array( 'step' => (string) $step );
		foreach ( self::step_fields( $step ) as $key ) {
			if ( ! array_key_exists( $key, $source ) ) {
				continue;
			}
			$value = $source[ $key ];
			if ( 'virtual_fields' === $key ) {
				if ( ! is_array( $value ) || ! array_is_list( $value ) || array_filter( $value, static fn( $field ): bool => ! is_string( $field ) ) ) {
					throw new DomainException( 'virtual_fields' );
				}
			} elseif ( in_array( $key, array( 'industry', 'closed', 'slots', 'lead_days', 'window_days', 'cutoff' ), true ) ) {
				if ( ! is_string( $value ) ) {
					// A refused closed-dates or delivery-times entry gets the message for that field.
					throw new DomainException( match ( $key ) {
						'closed' => 'closed',
						'slots' => 'slot',
						default => 'step',
					} );
				}
			} elseif ( '1' !== $value ) {
				throw new DomainException( 'checkbox' );
			}
			$form[ $key ] = $value;
		}
		return $form;
	}

	/**
	 * The fields a confirmation carries: only what Settings::propose() validated for this step, written
	 * back from the validated result. A dependent field without the marker of its group was not validated
	 * and is left out. The grouping mirrors Settings::propose().
	 */
	private static function reviewed( int $step, array $form, array $next ): array {
		$reviewed = array( 'step' => (string) $step );
		if ( 1 === $step ) {
			$reviewed['industry'] = $next['industry'];
			return $reviewed;
		}
		$flags = 3 === $step ? array( 'notice', 'mail' ) : array( 'checkout', 'delivery' );
		if ( 2 === $step ) {
			$reviewed['closed'] = implode( "\n", Settings::closureLines( $next['closed'] ) );
			$reviewed['slots']  = implode( "\n", $next['slots'] );
			if ( isset( $form['delivery_calendar'] ) || array_intersect_key( $form, array_flip( array( 'lead_days', 'window_days', 'cutoff' ) ) ) ) {
				$reviewed['delivery_calendar'] = '1';
				$reviewed['lead_days']         = (string) $next['lead_days'];
				$reviewed['window_days']       = $next['window_days'] ? (string) $next['window_days'] : '';
				$reviewed['cutoff']            = $next['cutoff'];
				foreach ( $next['closed_weekdays'] as $day ) {
					$flags[]                          = 'closed_weekday_' . $day;
					$next[ 'closed_weekday_' . $day ] = true;
				}
			}
			if ( isset( $form['checkout_choices'] ) ) {
				$reviewed['checkout_choices'] = '1';
				$flags                        = array_merge( $flags, Settings::CHECKOUT_CHOICES );
			}
			if ( isset( $form['virtual_controls'] ) ) {
				$reviewed['virtual_controls'] = '1';
				$reviewed['virtual_fields']   = $next['virtual_fields'];
			}
		}
		foreach ( $flags as $flag ) {
			if ( $next[ $flag ] ) {
				$reviewed[ $flag ] = '1';
			}
		}
		return $reviewed;
	}

	/**
	 * The kind of each field of a step. Closed days and delivery slots are lines the shop typed and
	 * customers see; the industry, numbers, times and checkboxes are tokens validated by Settings.
	 *
	 * @return array<string,string>
	 */
	private static function kinds( int $step ): array {
		$kinds = array( 'step' => Request::TOKEN );
		foreach ( self::step_fields( $step ) as $key ) {
			$kinds[ $key ] = match ( $key ) {
				'closed', 'slots' => Request::LINES,
				'virtual_fields' => Request::KEY,
				default => Request::TOKEN,
			};
		}
		return $kinds;
	}

	/**
	 * Read the fields of the selected step from the setup form, each through the reader of its kind. A
	 * field the reader refused is present with null, so the form can name it.
	 */
	private static function posted_source( int $step ): array {
		$source = array();
		foreach ( self::kinds( $step ) as $key => $kind ) {
			if ( 'step' !== $key && Request::has( $key ) ) {
				$source[ $key ] = 'virtual_fields' === $key ? Request::strings( $key, count( Settings::VIRTUAL_FIELDS ), $kind ) : Request::read( $key, $kind );
			}
		}
		return $source;
	}

	/**
	 * Decode the reviewed values. The JSON is read unchanged because a sanitizer would corrupt it; each
	 * decoded value then passes the sanitizer of its kind, only the fields of their own step are
	 * accepted, and they are validated again.
	 */
	private static function confirmed_form(): array {
		$json = Request::payload( 'form', 32768 );
		if ( null === $json ) {
			throw new DomainException( 'permission' );
		}
		$decoded = json_decode( $json, true, 8, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) ) {
			throw new DomainException( 'step' );
		}
		$step  = self::form_step( $decoded );
		$clean = Request::clean( $decoded, self::kinds( $step ) );
		if ( null === $clean || array_diff_key( $decoded, $clean ) ) {
			throw new DomainException( 'step' );
		}
		$form = self::step_form( $step, $clean );
		if ( array_diff_key( $clean, $form ) ) {
			throw new DomainException( 'step' );
		}
		return $form;
	}

	private static function proposal( array $old, int $step, array $form ): array {
		$next = Settings::propose( $old, $step, $form );
		if ( 3 === $step && ( $next['notice'] || $next['mail'] ) && ! $old['seen'] ) {
			$next['seen'] = LawPack::bundled()->version;
		}
		return $next;
	}

	public static function handle(): void {
		try {
			if ( ! SetupStore::allowed() || ! Request::posted() ) {
				throw new DomainException( 'permission' );
			}
			$old     = SetupStore::read();
			$op      = Request::key( 'op' );
			$receipt = 'saved';
			if ( 'save' === $op ) {
				$form = self::confirmed_form();
				// Saving the last step completes the setup; the receipt says so and names the next tasks.
				$receipt   = 3 === self::form_step( $form ) ? 'completed' : 'saved';
				$next      = self::proposal( $old, self::form_step( $form ), $form );
				$validated = self::reviewed( self::form_step( $form ), $form, $next );
				ksort( $validated );
				ksort( $form );
				if ( $validated !== $form ) {
					throw new DomainException( 'step' );
				}
				self::check( self::nonce( 'save', $old, $next ) );
			} elseif ( 'dismiss_intro' === $op || 'dismiss_pack' === $op ) {
				self::check( self::nonce( $op, $old ) );
				$next = $old;
				if ( 'dismiss_intro' === $op ) {
					$next['intro_closed'] = true;
				} else {
					$next['pending'] = ''; }
			} else {
				throw new DomainException( 'permission' ); }
			SetupStore::save( $old, $next );
		} catch ( Throwable $error ) {
			wp_die(
				esc_html__( 'The settings were not saved. Reopen setup and review the current values.', 'tystudio-japanese-tax-and-store-records' ),
				'',
				array(
					'response'  => 'permission' === $error->getMessage() ? 403 : 409,
					'back_link' => true,
				)
			);
			return;
		}
		$url = self::url();
		if ( 'save' === $op ) {
			$url = add_query_arg( 'saved', wp_create_nonce( self::nonce( $receipt, $next ) ), $url );
		} else {
			// A dismissed notice returns to the screen that showed it.
			$back = wp_get_referer();
			if ( is_string( $back ) && '' !== $back ) {
				$url = wp_validate_redirect( $back, $url );
			}
		}
		wp_safe_redirect( $url, 303 );
		exit;
	}

	private static function industries(): array {
		return array(
			'retail'       => __( 'Retail', 'tystudio-japanese-tax-and-store-records' ),
			'dining'       => __( 'Food service', 'tystudio-japanese-tax-and-store-records' ),
			'mail_order'   => __( 'Mail order', 'tystudio-japanese-tax-and-store-records' ),
			'subscription' => __( 'Subscription', 'tystudio-japanese-tax-and-store-records' ),
			'no_ec'        => __( 'No online shop', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function guidance( string $industry ): string {
		return match ( $industry ) {
			'dining' => __( 'Review dine-in and takeaway items separately before preparing your menu notice.', 'tystudio-japanese-tax-and-store-records' ),
			'mail_order' => __( 'Review catalog classifications, delivery information and the final checkout total.', 'tystudio-japanese-tax-and-store-records' ),
			'subscription' => __( 'Review billing intervals, deliveries and renewal notices for existing subscribers.', 'tystudio-japanese-tax-and-store-records' ),
			'no_ec' => __( 'Review prices in pages and posts, then prepare a notice for your visitors.', 'tystudio-japanese-tax-and-store-records' ),
			default => __( 'Review product classifications and shelf or catalog prices before publishing a notice.', 'tystudio-japanese-tax-and-store-records' ),
		};
	}

	public static function render(): void {
		if ( ! SetupStore::allowed() ) {
			wp_die( esc_html__( 'You cannot manage shop setup.', 'tystudio-japanese-tax-and-store-records' ), '', array( 'response' => 403 ) );
			return; }
		$state     = SetupStore::read();
		$requested = Request::token( 'step', Request::QUERY );
		$step      = in_array( $requested, array( '1', '2', '3' ), true ) ? (int) $requested : $state['step'];
		echo '<div class="wrap"><h1>' . esc_html__( 'Shop dashboard and setup', 'tystudio-japanese-tax-and-store-records' ) . '</h1>';
		if ( Request::verify( self::nonce( 'saved', $state ), 'saved', Request::QUERY ) ) {
			echo '<p role="status">' . esc_html__( 'Shop settings saved.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		} elseif ( Request::verify( self::nonce( 'completed', $state ), 'saved', Request::QUERY ) ) {
			self::completed();
		}
		$values  = self::values( $state );
		$errors  = array();
		$refused = null;
		if ( Request::posted() && Request::has( 'review_setup' ) ) {
			$refused = self::preview( $state );
			if ( null === $refused ) {
				echo '</div>';
				return;
			}
			// Nothing was saved. The same step is shown again with what was typed and what to correct.
			$step   = $refused['step'] ?? $step;
			$values = $refused['values'] ?? $values;
			$errors = $refused['errors'];
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $refused['message'] ) . '</p>';
			if ( $errors ) {
				echo '<ul>';
				foreach ( $errors as $field => $message ) {
					echo '<li><a href="' . esc_url( '#tytj-setup-' . $field ) . '">' . esc_html( $message ) . '</a></li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		} else {
			self::dashboard( $state );
		}
		echo '<h2>' . esc_html__( 'Shop setup', 'tystudio-japanese-tax-and-store-records' ) . '</h2><nav aria-label="' . esc_attr__( 'Setup steps', 'tystudio-japanese-tax-and-store-records' ) . '">';
		$steps = array(
			1 => __( '1. Business type', 'tystudio-japanese-tax-and-store-records' ),
			2 => __( '2. Checkout and delivery', 'tystudio-japanese-tax-and-store-records' ),
			3 => __( '3. Update notices and customer notice drafts', 'tystudio-japanese-tax-and-store-records' ),
		);
		foreach ( $steps as $index => $label ) {
			echo '<a href="' . esc_url( self::url( $index ) ) . '"' . ( $step === $index ? ' aria-current="step"' : '' ) . '>' . esc_html( $label ) . '</a> ';
		}
		echo '</nav><h3>' . esc_html( $steps[ $step ] ) . '</h3>';
		if ( 2 === $step && ! function_exists( 'WC' ) && null === $refused ) {
			// Checkout, delivery and billing fields are registered only for WooCommerce in the main plugin file,
			// so without it this step has nothing to set. A step 2 form that was submitted anyway, for example
			// before WooCommerce was deactivated, is still shown with what to correct.
			echo '<p>' . esc_html__( 'The settings of this step are used only with WooCommerce checkout. WooCommerce is not active on this site, so there is nothing to set in this step.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			if ( self::welcart() ) {
				echo '<p>' . esc_html__( 'Your Welcart checkout settings are not changed.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			}
			echo '<p><a class="button button-primary" href="' . esc_url( self::url( 3 ) ) . '">' . esc_html__( 'Go to the next step', 'tystudio-japanese-tax-and-store-records' ) . '</a></p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( self::url( $step ) ) . '"><input type="hidden" name="step" value="' . esc_attr( (string) $step ) . '">';
		wp_nonce_field( self::nonce( 'preview', $state ) );
		if ( 1 === $step ) {
			echo '<label>' . esc_html__( 'Business type', 'tystudio-japanese-tax-and-store-records' ) . ' <select name="industry">';
			foreach ( self::industries() as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '"' . selected( $key, $values['industry'], false ) . '>' . esc_html( $label ) . '</option>'; }
			echo '</select></label>';
		} elseif ( 2 === $step ) {
			self::toggle( 'checkout', __( 'Enable Japanese name and address fields', 'tystudio-japanese-tax-and-store-records' ), $values );
			self::toggle( 'delivery', __( 'Ask for a requested delivery date and time', 'tystudio-japanese-tax-and-store-records' ), $values );
			self::textarea( 'closed', __( 'Closed dates or periods, one per line (e.g. 2027-12-29 ～ 2028-01-03)', 'tystudio-japanese-tax-and-store-records' ), $values['closed'], $errors['closed'] ?? '' );
			self::textarea( 'slots', __( 'Available delivery times (one label per line)', 'tystudio-japanese-tax-and-store-records' ), $values['slots'], $errors['slots'] ?? '' );
			self::delivery_calendar( $values, $errors );
			echo '<details><summary>' . esc_html__( 'Name readings and delivery fields', 'tystudio-japanese-tax-and-store-records' ) . '</summary><input type="hidden" name="checkout_choices" value="1">';
			foreach ( self::checkout_choices() as $key => $label ) {
				self::toggle( $key, $label, $values ); }
			self::company_field_link();
			echo '</details>';
			if ( function_exists( 'WC' ) ) {
				echo '<details><summary>' . esc_html__( 'Billing fields for virtual products (Classic checkout)', 'tystudio-japanese-tax-and-store-records' ) . '</summary>';
				echo '<input type="hidden" name="virtual_controls" value="1"><p>' . esc_html__( 'Select fields your payment methods can omit. Fields needed to calculate tax by customer location stay visible.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
				foreach ( VirtualBilling::fields() as $key => $label ) {
					echo '<label><input type="checkbox" name="virtual_fields[]" value="' . esc_attr( $key ) . '"' . checked( in_array( $key, $values['virtual_fields'], true ), true, false ) . '> ' . esc_html( $label ) . '</label> ';
				}
				echo '</details>';
			}
		} else {
			self::toggle( 'notice', __( 'Show a dismissible notice when bundled tax rules change', 'tystudio-japanese-tax-and-store-records' ), $values );
			self::toggle( 'mail', __( 'Email the site administrator when bundled tax rules change', 'tystudio-japanese-tax-and-store-records' ), $values );
		}
		submit_button( __( 'Preview settings', 'tystudio-japanese-tax-and-store-records' ), 'primary', 'review_setup' );
		echo '</form>';
		if ( 2 === $step && defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) && current_user_can( 'manage_woocommerce' ) ) {
			$url = add_query_arg(
				array(
					'page'    => 'wc-settings',
					'tab'     => 'shipping',
					'section' => 'options',
				),
				admin_url( 'admin.php' )
			);
			echo '<p><a href="' . esc_url( $url . '#woocommerce_shipping_hide_rates_when_free' ) . '">' . esc_html__( 'Choose which rates to show when shipping is free', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
		}
		if ( 3 === $step ) {
			self::templates( $state ); }
		echo '</div>';
	}

	/** After the last step was saved: setup is complete, and the two tasks that follow it. */
	private static function completed(): void {
		if ( ! function_exists( 'WC' ) ) {
			echo '<p role="status">' . esc_html__( 'First-time setup is complete.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		$link = static function ( string $page, string $label, bool $allowed ): string {
			return $allowed ? '<a href="' . esc_url( add_query_arg( 'page', $page, admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
		};
		$jobs      = $link( ProductJobsPage::SLUG, __( 'Product changes and history', 'tystudio-japanese-tax-and-store-records' ), current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) );
		$documents = $link( 'tytj-documents', __( 'Order documents', 'tystudio-japanese-tax-and-store-records' ), current_user_can( 'edit_shop_orders' ) );
		/* translators: 1: link to the Product changes and history screen, 2: link to the Order documents screen. */
		$text = sprintf( esc_html__( 'First-time setup is complete. Next, set the tax category of your products on %1$s and enter your registration number on %2$s.', 'tystudio-japanese-tax-and-store-records' ), $jobs, $documents );
		echo '<p role="status">' . wp_kses( $text, array( 'a' => array( 'href' => true ) ) ) . '</p>';
	}

	/**
	 * Validate a submitted step and show its review. Returns null when the review is shown. Otherwise
	 * nothing is saved, and the result names the step, the values to show again (the sanitized strings
	 * that were sent, or none when the nonce failed) and the fields to correct.
	 *
	 * @return array{step?: int, values?: array, errors: array<string,string>, message: string}|null
	 */
	private static function preview( array $state ): ?array {
		try {
			self::check( self::nonce( 'preview', $state ) );
		} catch ( DomainException $error ) {
			return array(
				'errors'  => array(),
				'message' => __( 'This page has expired. Enter the settings again and choose Preview settings.', 'tystudio-japanese-tax-and-store-records' ),
			);
		}
		$general = __( 'Check the settings below and choose Preview settings again. Nothing has been saved yet.', 'tystudio-japanese-tax-and-store-records' );
		try {
			$step = self::form_step( array( 'step' => Request::token( 'step' ) ) );
		} catch ( DomainException $error ) {
			return array(
				'errors'  => array(),
				'message' => $general,
			);
		}
		$source = self::posted_source( $step );
		try {
			$form = self::step_form( $step, $source );
			$next = self::proposal( $state, $step, $form );
			$form = self::reviewed( $step, $form, $next );
			self::review( $state, $next, $form, $step );
			return null;
		} catch ( Throwable $error ) {
			// The nonce was verified above. A typed field the reader refused is shown again, sanitized, so
			// that only the line in question needs correcting. It is never saved from here.
			$typed = array();
			foreach ( array( 'closed', 'slots' ) as $key ) {
				if ( array_key_exists( $key, $source ) && null === $source[ $key ] ) {
					$typed[ $key ] = Request::redisplay( $key );
				}
			}
			$marks  = isset( $typed['slots'] ) ? Request::refusedMarks( 'slots' ) : array();
			$errors = 2 === $step ? self::field_errors( $state, $source, $marks ) : array();
			return array(
				'step'    => $step,
				'values'  => self::submitted( self::values( $state ), $step, $source, $typed ),
				'errors'  => $errors,
				'message' => $errors ? __( 'Some settings could not be accepted. Correct the fields below. Nothing has been saved yet.', 'tystudio-japanese-tax-and-store-records' ) : $general,
			);
		}
	}

	/**
	 * What to correct in each refused field of step 2, checked one field at a time by Settings::propose().
	 * The message for delivery times names "<" and ">" only when the text has one of them, and the percent
	 * sign only when the refused text has a percent sign followed by two hexadecimal digits.
	 *
	 * @param list<string> $marks What the reader found in refused delivery times: 'markup' and/or 'octet'.
	 */
	private static function field_errors( array $state, array $source, array $marks ): array {
		if ( is_string( $source['slots'] ?? null ) && 1 === preg_match( '/[<>]/', $source['slots'] ) ) {
			$marks = array( 'markup' );
		}
		if ( in_array( 'markup', $marks, true ) && in_array( 'octet', $marks, true ) ) {
			$slots = __( 'Enter delivery times one per line, up to 24 lines of up to 48 characters each. The characters < and > cannot be used. A percent sign (%) cannot be followed directly by two characters from 0-9 and A-F, such as EC.', 'tystudio-japanese-tax-and-store-records' );
		} elseif ( in_array( 'markup', $marks, true ) ) {
			$slots = __( 'Enter delivery times one per line, up to 24 lines of up to 48 characters each. The characters < and > cannot be used.', 'tystudio-japanese-tax-and-store-records' );
		} elseif ( in_array( 'octet', $marks, true ) ) {
			$slots = __( 'Enter delivery times one per line, up to 24 lines of up to 48 characters each. A percent sign (%) cannot be followed directly by two characters from 0-9 and A-F, such as EC.', 'tystudio-japanese-tax-and-store-records' );
		} else {
			$slots = __( 'Enter delivery times one per line, up to 24 lines of up to 48 characters each.', 'tystudio-japanese-tax-and-store-records' );
		}
		$messages = array(
			'closed'      => __( 'Enter dates as YYYY-MM-DD, for example 2027-12-29, and join the start and end of a period with ～. You can enter up to 366 closed dates in total.', 'tystudio-japanese-tax-and-store-records' ),
			'slots'       => $slots,
			'lead_days'   => __( 'Enter the days before the first delivery date as a whole number from 0 to 366.', 'tystudio-japanese-tax-and-store-records' ),
			'window_days' => __( 'Enter the days offered as a whole number from 1 to 366, or leave the field blank for no limit.', 'tystudio-japanese-tax-and-store-records' ),
			'cutoff'      => __( 'Enter the order cutoff as a time, for example 17:00.', 'tystudio-japanese-tax-and-store-records' ),
			'weekdays'    => __( 'Leave at least one weekday open for delivery.', 'tystudio-japanese-tax-and-store-records' ),
		);
		// A refused value stays null here (not ''), so that it is reported below.
		$value    = static fn( string $key ): mixed => array_key_exists( $key, $source ) ? $source[ $key ] : '';
		$calendar = array( 'delivery_calendar' => '1' );
		$checks   = array(
			'closed' => array( 'closed' => $value( 'closed' ) ),
			'slots'  => array( 'slots' => $value( 'slots' ) ),
		);
		if ( isset( $source['delivery_calendar'] ) || array_intersect_key( $source, array_flip( array( 'lead_days', 'window_days', 'cutoff' ) ) ) ) {
			foreach ( array( 'lead_days', 'window_days', 'cutoff' ) as $key ) {
				$checks[ $key ] = $calendar + array( $key => $value( $key ) );
			}
			$weekdays = $calendar;
			for ( $n = 0; $n < 7; ++$n ) {
				if ( '1' === ( $source[ 'closed_weekday_' . $n ] ?? null ) ) {
					$weekdays[ 'closed_weekday_' . $n ] = '1';
				}
			}
			$checks['weekdays'] = $weekdays;
		}
		$errors = array();
		foreach ( $checks as $field => $form ) {
			if ( in_array( null, $form, true ) ) {
				// The reader refused the value, for example for a tag or a percent-encoded character.
				$errors[ $field ] = $messages[ $field ];
				continue;
			}
			try {
				Settings::propose( $state, 2, $form );
			} catch ( DomainException $error ) {
				$errors[ $field ] = $messages[ $field ];
			}
		}
		return $errors;
	}

	/** The saved settings as the step forms show them. */
	private static function values( array $state ): array {
		$values                = $state;
		$values['closed']      = implode( "\n", Settings::closureLines( $state['closed'] ) );
		$values['slots']       = implode( "\n", $state['slots'] );
		$values['cutoff']      = (string) $state['cutoff'];
		$values['lead_days']   = (string) $state['lead_days'];
		$values['window_days'] = $state['window_days'] ? (string) $state['window_days'] : '';
		return $values;
	}

	/**
	 * The values of a refused step as they were sent, over the saved ones: each field the reader
	 * accepted, as its sanitized string, and each typed field it refused as the sanitized text in
	 * $typed. Checkboxes of a group count only when the group's marker was sent, as
	 * Settings::propose() reads them.
	 *
	 * @param array<string,string> $typed Refused text, sanitized for showing it again.
	 */
	private static function submitted( array $values, int $step, array $source, array $typed ): array {
		$text = static fn( string $key ): bool => isset( $source[ $key ] ) && is_string( $source[ $key ] );
		if ( 1 === $step ) {
			if ( $text( 'industry' ) && isset( self::industries()[ $source['industry'] ] ) ) {
				$values['industry'] = $source['industry'];
			}
			return $values;
		}
		$flags = 3 === $step ? array( 'notice', 'mail' ) : array( 'checkout', 'delivery' );
		if ( 2 === $step ) {
			foreach ( array( 'closed', 'slots', 'lead_days', 'window_days', 'cutoff' ) as $key ) {
				if ( $text( $key ) ) {
					$values[ $key ] = $source[ $key ];
				} elseif ( isset( $typed[ $key ] ) ) {
					$values[ $key ] = $typed[ $key ];
				}
			}
			if ( isset( $source['delivery_calendar'] ) ) {
				$values['closed_weekdays'] = array();
				for ( $n = 0; $n < 7; ++$n ) {
					if ( isset( $source[ 'closed_weekday_' . $n ] ) ) {
						$values['closed_weekdays'][] = $n;
					}
				}
			}
			if ( isset( $source['checkout_choices'] ) ) {
				$flags = array_merge( $flags, Settings::CHECKOUT_CHOICES );
			}
			if ( isset( $source['virtual_controls'] ) ) {
				$selected                 = is_array( $source['virtual_fields'] ?? null ) ? $source['virtual_fields'] : array();
				$values['virtual_fields'] = array_values( array_intersect( Settings::VIRTUAL_FIELDS, $selected ) );
			}
		}
		foreach ( $flags as $flag ) {
			$values[ $flag ] = isset( $source[ $flag ] );
		}
		return $values;
	}

	private static function toggle( string $name, string $label, array $state ): void {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $state[ $name ], true, false ) . '> ' . esc_html( $label ) . '</label></p>';
	}

	private static function checkout_choices(): array {
		return array(
			'require_delivery_date' => __( 'Require a delivery date when available', 'tystudio-japanese-tax-and-store-records' ),
			'require_delivery_time' => __( 'Require a delivery time when available', 'tystudio-japanese-tax-and-store-records' ),
			'japanese_date_labels'  => __( 'Show the selectable dates in Japanese year, month and day format', 'tystudio-japanese-tax-and-store-records' ),
			'split_furigana'        => __( 'Use separate family and given name readings', 'tystudio-japanese-tax-and-store-records' ),
		);
	}

	private static function company_field_link(): void {
		if ( ! function_exists( 'wc_get_page_id' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return; }
		$page = get_post( wc_get_page_id( 'checkout' ) );
		if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
			return; }
		if ( has_block( 'woocommerce/checkout', $page ) && use_block_editor_for_post( $page ) ) {
			$url   = get_edit_post_link( $page, 'raw' );
			$label = __( 'Company field in the checkout block’s Address Fields settings', 'tystudio-japanese-tax-and-store-records' );
		} elseif ( has_shortcode( $page->post_content, 'woocommerce_checkout' ) && current_user_can( 'customize' ) ) {
			$url   = add_query_arg(
				array(
					'autofocus[control]' => 'woocommerce_checkout_company_field',
					'url'                => rawurlencode( get_permalink( $page ) ),
				),
				admin_url( 'customize.php' )
			);
			$label = __( 'Company field in the WooCommerce checkout customizer', 'tystudio-japanese-tax-and-store-records' );
		} else {
			return; }
		if ( $url ) {
			$link = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			/* translators: %s: link to the WooCommerce setting of the company field, for example "Company field in the WooCommerce checkout customizer". */
			$text = sprintf( esc_html__( 'Whether checkout asks for a company name is set in WooCommerce, not here. To change it, open the %s.', 'tystudio-japanese-tax-and-store-records' ), $link );
			echo '<p>' . wp_kses( $text, array( 'a' => array( 'href' => true ) ) ) . '</p>';
		}
	}

	/** Whether Welcart is active on this site. */
	private static function welcart(): bool {
		return defined( 'USCES_VERSION' ) || class_exists( 'usc_e_shop', false );
	}

	/**
	 * A textarea with its label. A refused value gets its message next to the field, linked by
	 * aria-describedby; the alert at the top of the screen links to the field's id.
	 */
	private static function textarea( string $name, string $label, string $value, string $error = '' ): void {
		$id = 'tytj-setup-' . $name;
		echo '<div class="tytj-setup-field"><p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></p>';
		if ( '' === $error ) {
			echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">' . esc_textarea( $value ) . '</textarea></div>';
			return;
		}
		echo '<p class="tytj-field-error" id="' . esc_attr( $id . '-error' ) . '"><strong>' . esc_html( $error ) . '</strong></p>';
		echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" aria-invalid="true" aria-describedby="' . esc_attr( $id . '-error' ) . '">' . esc_textarea( $value ) . '</textarea></div>';
	}

	private static function delivery_calendar( array $values, array $errors ): void {
		global $wp_locale;
		$open = array_intersect_key( $errors, array_flip( array( 'lead_days', 'window_days', 'cutoff', 'weekdays' ) ) );
		echo '<details' . ( $open ? ' open' : '' ) . '><summary>' . esc_html__( 'Delivery calendar', 'tystudio-japanese-tax-and-store-records' ) . '</summary><input type="hidden" name="delivery_calendar" value="1">';
		foreach ( array(
			'lead_days'   => array( __( 'Days before the first delivery date', 'tystudio-japanese-tax-and-store-records' ), 'number', '0' ),
			'window_days' => array( __( 'Days offered from the first date (blank for no limit)', 'tystudio-japanese-tax-and-store-records' ), 'number', '1' ),
			'cutoff'      => array( __( 'Order cutoff in Japan time (at or after this time, count from tomorrow)', 'tystudio-japanese-tax-and-store-records' ), 'time', '' ),
		) as $key => list( $label, $type, $min ) ) {
			$id = 'tytj-setup-' . $key;
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> ';
			if ( isset( $errors[ $key ] ) ) {
				echo '<input type="' . esc_attr( $type ) . '"' . ( 'number' === $type ? ' min="' . esc_attr( $min ) . '" max="366"' : '' ) . ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $values[ $key ] ) . '" aria-invalid="true" aria-describedby="' . esc_attr( $id . '-error' ) . '">';
				echo '<br><strong class="tytj-field-error" id="' . esc_attr( $id . '-error' ) . '">' . esc_html( $errors[ $key ] ) . '</strong></p>';
			} else {
				echo '<input type="' . esc_attr( $type ) . '"' . ( 'number' === $type ? ' min="' . esc_attr( $min ) . '" max="366"' : '' ) . ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $values[ $key ] ) . '"></p>';
			}
		}
		if ( isset( $errors['weekdays'] ) ) {
			echo '<fieldset id="tytj-setup-weekdays" aria-describedby="tytj-setup-weekdays-error"><legend>' . esc_html__( 'Weekdays unavailable for delivery', 'tystudio-japanese-tax-and-store-records' ) . '</legend>';
			echo '<p class="tytj-field-error" id="tytj-setup-weekdays-error"><strong>' . esc_html( $errors['weekdays'] ) . '</strong></p>';
		} else {
			echo '<fieldset id="tytj-setup-weekdays"><legend>' . esc_html__( 'Weekdays unavailable for delivery', 'tystudio-japanese-tax-and-store-records' ) . '</legend>';
		}
		for ( $n = 0; $n < 7; ++$n ) {
			echo '<label><input type="checkbox" name="closed_weekday_' . (int) $n . '" value="1"' . checked( in_array( $n, $values['closed_weekdays'], true ), true, false ) . '> ' . esc_html( $wp_locale->get_weekday( $n ) ) . '</label> ';
		}
		echo '</fieldset></details>';
	}

	private static function review( array $old, array $next, array $form, int $step ): void {
		global $wp_locale;
		echo '<h2>' . esc_html__( 'Review your changes', 'tystudio-japanese-tax-and-store-records' ) . '</h2>';
		$labels = array(
			'industry'        => __( 'Business type', 'tystudio-japanese-tax-and-store-records' ),
			'checkout'        => __( 'Japanese address fields', 'tystudio-japanese-tax-and-store-records' ),
			'delivery'        => __( 'Delivery preferences', 'tystudio-japanese-tax-and-store-records' ),
			'closed'          => __( 'Closed dates', 'tystudio-japanese-tax-and-store-records' ),
			'slots'           => __( 'Delivery times', 'tystudio-japanese-tax-and-store-records' ),
			'cutoff'          => __( 'Order cutoff (Japan time)', 'tystudio-japanese-tax-and-store-records' ),
			'lead_days'       => __( 'Days before the first delivery date', 'tystudio-japanese-tax-and-store-records' ),
			'window_days'     => __( 'Delivery window (days)', 'tystudio-japanese-tax-and-store-records' ),
			'closed_weekdays' => __( 'Weekdays unavailable for delivery', 'tystudio-japanese-tax-and-store-records' ),
			'notice'          => __( 'Dashboard update notices', 'tystudio-japanese-tax-and-store-records' ),
			'mail'            => __( 'Email update notices', 'tystudio-japanese-tax-and-store-records' ),
		);
		$keys   = array(
			1 => array( 'industry' ),
			2 => array( 'checkout', 'delivery', 'closed', 'slots', 'cutoff', 'lead_days', 'window_days', 'closed_weekdays' ),
			3 => array( 'notice', 'mail' ),
		);
		if ( isset( $form['checkout_choices'] ) ) {
			$labels += self::checkout_choices();
			$keys[2] = array_merge( $keys[2], Settings::CHECKOUT_CHOICES );
		}
		if ( isset( $form['virtual_controls'] ) ) {
			$labels['virtual_fields'] = __( 'Billing fields omitted for virtual products', 'tystudio-japanese-tax-and-store-records' );
			$keys[2][]                = 'virtual_fields';
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Setting', 'tystudio-japanese-tax-and-store-records' ) . '</th><th>' . esc_html__( 'Current', 'tystudio-japanese-tax-and-store-records' ) . '</th><th>' . esc_html__( 'After saving', 'tystudio-japanese-tax-and-store-records' ) . '</th></tr></thead><tbody>';
		foreach ( $keys[ $step ] as $key ) {
			echo '<tr><th scope="row">' . esc_html( $labels[ $key ] ) . '</th>';
			foreach ( array( $old, $next ) as $state ) {
				$value = $state[ $key ];
				if ( 'closed' === $key ) {
					$value = Settings::closureLines( $value ); }
				if ( 'closed_weekdays' === $key ) {
					$value = array_map( array( $wp_locale, 'get_weekday' ), $value ); }
				if ( 'virtual_fields' === $key ) {
					$value = array_intersect_key( VirtualBilling::fields(), array_flip( $value ) ); }
				if ( 'window_days' === $key && ! $value ) {
					$value = __( 'No limit', 'tystudio-japanese-tax-and-store-records' ); }
				if ( is_array( $value ) ) {
					$value = implode( ', ', $value );
				} elseif ( is_bool( $value ) ) {
					$value = $value ? __( 'Enabled', 'tystudio-japanese-tax-and-store-records' ) : __( 'Disabled', 'tystudio-japanese-tax-and-store-records' );
				} elseif ( 'industry' === $key ) {
					$value = self::industries()[ $value ];
				}
				// An empty value, such as no order cutoff, is named rather than left as a blank cell.
				echo '<td>' . esc_html( '' === (string) $value ? __( '(Not set)', 'tystudio-japanese-tax-and-store-records' ) : (string) $value ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( 1 === $step ) {
			// What to review for the chosen business type. The dashboard checklist repeats it later.
			echo '<p>' . esc_html( self::guidance( $next['industry'] ) ) . '</p>';
		}
		self::post_form( 'save', self::nonce( 'save', $old, $next ) );
		echo '<input type="hidden" name="form" value="' . esc_attr( wp_json_encode( $form, JSON_UNESCAPED_UNICODE ) ) . '">';
		submit_button( __( 'Confirm and save', 'tystudio-japanese-tax-and-store-records' ), 'primary', 'submit', false );
		echo ' <a href="' . esc_url( self::url( $step ) ) . '">' . esc_html__( 'Return to setup', 'tystudio-japanese-tax-and-store-records' ) . '</a></form>';
	}

	private static function dashboard( array $state ): void {
		$woo   = function_exists( 'WC' );
		$shops = array();
		if ( $woo ) {
			$shops[] = 'WooCommerce'; }
		if ( self::welcart() ) {
			$shops[] = 'Welcart'; }
		echo '<h2>' . esc_html__( 'Shop overview', 'tystudio-japanese-tax-and-store-records' ) . '</h2><p>' . esc_html( $shops ? implode( ', ', $shops ) : __( 'No supported online shop detected', 'tystudio-japanese-tax-and-store-records' ) ) . '</p>';
		if ( $woo ) {
			echo '<p>' . esc_html__( 'Shop country and currency', 'tystudio-japanese-tax-and-store-records' ) . ' ' . esc_html( WC()->countries->get_base_country() . ' / ' . get_woocommerce_currency() ) . '</p>';
		}
		if ( Checkout::overlaps() ) {
			echo '<p>' . esc_html__( 'Japanized for WooCommerce is active. It handles overlapping address and delivery fields.', 'tystudio-japanese-tax-and-store-records' ) . '</p>'; }
		try {
			$pack   = LawPack::bundled();
			$zone   = new DateTimeZone( 'Asia/Tokyo' );
			$today  = ( new Clock() )->now()->setTimezone( $zone )->setTime( 0, 0 );
			$states = array(
				'bill'     => __( 'Bill under consideration', 'tystudio-japanese-tax-and-store-records' ),
				'enacted'  => __( 'Enacted', 'tystudio-japanese-tax-and-store-records' ),
				'in_force' => __( 'In force', 'tystudio-japanese-tax-and-store-records' ),
			);
			echo '<p>' . esc_html( $states[ $pack->status ] . ' · ' . $pack->version ) . '</p>';
			foreach ( $pack->periods as $period ) {
				$start = ( new DateTimeImmutable( $period['from'], $zone ) )->setTimezone( $zone )->setTime( 0, 0 );
				if ( $start >= $today ) {
					/* translators: 1: proposed or enacted start date, 2: days remaining. */
					echo '<p>' . esc_html( sprintf( __( 'Next start date in this rule pack: %1$s (%2$d days, Japan time).', 'tystudio-japanese-tax-and-store-records' ), JapanTime::day( $start->format( 'Y-m-d' ) ), $today->diff( $start )->days ) ) . '</p>';
					break;
				}
			}
		} catch ( \InvalidArgumentException $error ) {
			/* LawPackNotice displays the recoverable error. */ }
		self::counts( $woo );
		echo '<h3>' . esc_html__( 'Shop checklist', 'tystudio-japanese-tax-and-store-records' ) . '</h3><ul>';
		echo '<li>' . esc_html( self::guidance( $state['industry'] ) ) . '</li>';
		echo '<li><a href="' . esc_url( admin_url( 'admin.php?page=tytj-tax-preview' ) ) . '">' . esc_html__( 'Preview prices and review rounding', 'tystudio-japanese-tax-and-store-records' ) . '</a></li>';
		if ( $woo ) {
			$page  = get_post( wc_get_page_id( 'checkout' ) );
			$found = $page instanceof \WP_Post && 'publish' === $page->post_status && ( has_block( 'woocommerce/checkout', $page ) || has_shortcode( $page->post_content, 'woocommerce_checkout' ) );
			echo '<li>' . esc_html( $found ? __( 'Published checkout page detected. Open it to inspect the final confirmation.', 'tystudio-japanese-tax-and-store-records' ) : __( 'Check that your checkout page is published and contains a WooCommerce checkout.', 'tystudio-japanese-tax-and-store-records' ) ) . '</li>';
			echo '<li>' . esc_html__( 'Check quantity, total and fees, payment, delivery, cancellation, and any order deadline on the final screen.', 'tystudio-japanese-tax-and-store-records' ) . '</li>';
			if ( $found ) {
				echo '<li><details><summary>' . esc_html__( 'Inspect the saved checkout layout', 'tystudio-japanese-tax-and-store-records' ) . '</summary>';
				if ( has_block( 'woocommerce/checkout', $page ) ) {
					echo '<ul>';
					foreach ( array(
						'checkout-order-summary-cart-items-block' => __( 'Order items and quantities', 'tystudio-japanese-tax-and-store-records' ),
						'checkout-order-summary-totals-block' => __( 'Order totals', 'tystudio-japanese-tax-and-store-records' ),
						'checkout-payment-block'          => __( 'Payment method', 'tystudio-japanese-tax-and-store-records' ),
						'checkout-shipping-methods-block' => __( 'Delivery method', 'tystudio-japanese-tax-and-store-records' ),
						'checkout-terms-block'            => __( 'Terms', 'tystudio-japanese-tax-and-store-records' ),
						'checkout-actions-block'          => __( 'Order confirmation button', 'tystudio-japanese-tax-and-store-records' ),
					) as $block => $label ) {
						$result = has_block( 'woocommerce/' . $block, $page ) ? __( 'Block present', 'tystudio-japanese-tax-and-store-records' ) : __( 'Check in the storefront', 'tystudio-japanese-tax-and-store-records' );
						echo '<li>' . esc_html( $label . ' — ' . $result ) . '</li>';
					}
					echo '</ul>';
				} else {
					echo '<p>' . esc_html__( 'Classic checkout builds its fields when a customer opens the page. Check the final screen with an item in the cart.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
				}
				echo '<a href="' . esc_url( get_permalink( $page ) ) . '">' . esc_html__( 'Open the checkout page', 'tystudio-japanese-tax-and-store-records' ) . '</a></details></li>';
			}
		}
		echo '</ul>';
	}

	private static function counts( bool $woo ): void {
		global $wpdb;
		try {
			list( $count, $jobs, $audit ) = CheckedRead::run(
				static function () use ( $wpdb, $woo ): array {
					$count = null;
					if ( $woo ) {
						// CheckoutLineFacts accepts exactly one metadata entry with a case-sensitive known value.
						$count = $wpdb->get_var(
							$wpdb->prepare(
								"SELECT COUNT(*) FROM %i p WHERE p.post_type='product' AND p.post_status='publish'
						AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id=p.ID AND HEX(m.meta_key)=HEX(%s)
						GROUP BY m.post_id HAVING COUNT(*)=1 AND MAX(HEX(m.meta_value)) IN (HEX(%s),HEX(%s),HEX(%s),HEX(%s),HEX(%s),HEX(%s)))",
								$wpdb->posts,
								$wpdb->postmeta,
								'_tytj_category',
								Transaction::CATEGORY_STANDARD,
								Transaction::CATEGORY_REDUCED_FOOD,
								Transaction::CATEGORY_NEWSPAPER,
								Transaction::CATEGORY_EXEMPT,
								Transaction::CATEGORY_NONTAXABLE,
								Transaction::CATEGORY_OUTSIDE
							)
						);
					}
					$jobs  = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status='scheduled'", $wpdb->prefix . 'tytj_jobs' ) );
					$audit = StoreOverview::latestCompletedAudit();
					return array( $count, $jobs, $audit );
				}
			);
		} catch ( RuntimeException $error ) {
			echo '<p role="alert">' . esc_html__( 'The shop overview could not be read. Reload the page to try again.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
			return;
		}
		if ( null !== $count ) {
			/* translators: %s: number of published products without a classification. */
			echo '<p>' . esc_html( sprintf( __( 'Published products without a tax classification: %s', 'tystudio-japanese-tax-and-store-records' ), number_format_i18n( (int) $count ) ) );
			if ( (int) $count > 0 && ( current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' ) ) ) {
				// Opens the product changes screen with its "Tax category: Not set" filter and the category change selected.
				$url = add_query_arg(
					array(
						'page'           => ProductJobsPage::SLUG,
						'tytj_tax_group' => 'unassigned',
					),
					admin_url( 'admin.php' )
				);
				echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Set it on Product changes and history', 'tystudio-japanese-tax-and-store-records' ) . '</a>';
			}
			echo '</p>';
		}
		/* translators: %d: number of scheduled jobs. */
		echo '<p>' . esc_html( sprintf( __( 'Scheduled jobs: %d', 'tystudio-japanese-tax-and-store-records' ), (int) $jobs ) ) . '</p>';
		/* translators: %s: date and time of the latest audit in Japan time. */
		echo '<p>' . esc_html( $audit ? sprintf( __( 'Last completed audit (Japan time): %s', 'tystudio-japanese-tax-and-store-records' ), JapanTime::format( $audit['finished_at'] ) ) : __( 'No completed audit recorded.', 'tystudio-japanese-tax-and-store-records' ) ) . '</p>';
		if ( $audit ) {
			try {
				$counts = AuditRuns::severityCounts( $audit['severity_counts'] ?? null );
			} catch ( \UnexpectedValueException $error ) {
				echo '<p role="alert">' . esc_html__( 'The saved audit counts could not be read.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
				return;
			}
			/* translators: 1: number of orders audited, 2: number of issues reported. */
			echo '<p>' . esc_html( sprintf( __( 'Orders reviewed: %1$d. Findings: %2$d.', 'tystudio-japanese-tax-and-store-records' ), (int) $audit['order_count'], array_sum( $counts ) ) ) . '</p>';
		}
	}

	private static function templates( array $state ): void {
		echo '<h3>' . esc_html__( 'Customer notices and FAQ drafts', 'tystudio-japanese-tax-and-store-records' ) . '</h3><p>' . esc_html__( 'Edit these drafts and copy them into your own pages when ready.', 'tystudio-japanese-tax-and-store-records' ) . '</p>';
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		// Whole sentences for each business type, so each language can phrase them naturally.
		// The drafts name no tax rate, date or reason: the shop fills in the bracketed parts.
		switch ( $state['industry'] ) {
			case 'dining':
				/* translators: %s: shop name. */
				$opening  = sprintf( __( '%s is reviewing its menu prices.', 'tystudio-japanese-tax-and-store-records' ), $name );
				$affected = __( 'Affected menu items and displayed prices: [details]', 'tystudio-japanese-tax-and-store-records' );
				$question = __( 'Q. Which menu items will change in price?', 'tystudio-japanese-tax-and-store-records' );
				break;
			case 'mail_order':
				/* translators: %s: shop name. */
				$opening  = sprintf( __( '%s is reviewing the prices of its mail-order products.', 'tystudio-japanese-tax-and-store-records' ), $name );
				$affected = __( 'Affected products and displayed prices: [details]', 'tystudio-japanese-tax-and-store-records' );
				$question = __( 'Q. Which products will change in price?', 'tystudio-japanese-tax-and-store-records' );
				break;
			case 'subscription':
				/* translators: %s: shop name. */
				$opening  = sprintf( __( '%s is reviewing its subscription prices.', 'tystudio-japanese-tax-and-store-records' ), $name );
				$affected = __( 'Affected products and displayed prices: [details]', 'tystudio-japanese-tax-and-store-records' );
				$question = __( 'Q. Which subscriptions will change in price?', 'tystudio-japanese-tax-and-store-records' );
				break;
			case 'no_ec':
				/* translators: %s: shop name. */
				$opening  = sprintf( __( '%s is reviewing its service fees.', 'tystudio-japanese-tax-and-store-records' ), $name );
				$affected = __( 'Affected services and fees: [details]', 'tystudio-japanese-tax-and-store-records' );
				$question = __( 'Q. Which service fees will change?', 'tystudio-japanese-tax-and-store-records' );
				break;
			default:
				/* translators: %s: shop name. */
				$opening  = sprintf( __( '%s is reviewing the prices of its products.', 'tystudio-japanese-tax-and-store-records' ), $name );
				$affected = __( 'Affected products and displayed prices: [details]', 'tystudio-japanese-tax-and-store-records' );
				$question = __( 'Q. Which products will change in price?', 'tystudio-japanese-tax-and-store-records' );
		}
		$notice = implode(
			"\n",
			array(
				$opening,
				__( 'Effective date: [date]', 'tystudio-japanese-tax-and-store-records' ),
				$affected,
				__( 'If you have any questions, please contact [contact].', 'tystudio-japanese-tax-and-store-records' ),
			)
		);
		$faq    = implode(
			"\n",
			array(
				$question,
				__( 'A. [Describe what is affected and when the change applies.]', 'tystudio-japanese-tax-and-store-records' ),
				'',
				__( 'Q. Where can I check the total amount to pay?', 'tystudio-japanese-tax-and-store-records' ),
				__( 'A. [Describe where customers can check it before buying.]', 'tystudio-japanese-tax-and-store-records' ),
			)
		);
		self::textarea( 'notice_draft', __( 'Customer notice draft', 'tystudio-japanese-tax-and-store-records' ), $notice );
		self::textarea( 'faq_draft', __( 'Customer FAQ draft', 'tystudio-japanese-tax-and-store-records' ), $faq );
		self::textarea( 'disclosures_draft', __( 'Mail-order disclosures page draft', 'tystudio-japanese-tax-and-store-records' ), __( 'Seller: [business name, responsible person, address and phone]. Prices and extra charges: [details]. Payment method and timing: [details]. Delivery timing: [details]. Returns and cancellation: [conditions and costs]. Application period and recurring orders, if applicable: [details].', 'tystudio-japanese-tax-and-store-records' ) );
		echo '<p><a href="' . esc_url( 'https://www.no-trouble.caa.go.jp/what/mailorder/' ) . '">' . esc_html__( 'Consumer Affairs Agency guidance on mail order', 'tystudio-japanese-tax-and-store-records' ) . '</a></p>';
	}
}
