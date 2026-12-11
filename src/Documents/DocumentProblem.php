<?php
/**
 * Find which saved fact of an order stopped a document, so the shop is told what to look at.
 *
 * DocumentData::build() refuses an order with one code for several causes. This class reads the same
 * saved order again, changes nothing, and names the first cause it recognises together with the order
 * lines concerned. It never decides a tax question: it only compares what WooCommerce and this plugin
 * saved with the order.
 *
 * @package TYStudio\TaxJP
 */

declare(strict_types=1);

namespace TYStudio\TaxJP\Documents;

use Throwable;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckedRead;
use TYStudio\TaxJP\Adapters\WooCommerce\CheckoutLineFacts;
use TYStudio\TaxJP\Adapters\WooCommerce\RecordedAmounts;
use TYStudio\TaxJP\Core\Clock;
use TYStudio\TaxJP\Core\Transaction;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Order_Item_Tax;

final class DocumentProblem {
	/** A product line has no tax category saved at checkout. */
	public const NO_CATEGORY = 'no_category';
	/** A tax line of the order has no single saved percentage. */
	public const TAX_LINE = 'tax_line';
	/** A line carries more than one tax rate, or one that is not among the order's tax lines. */
	public const SEVERAL_RATES = 'several_rates';
	/** A line saved as exempt, nontaxable or outside the scope of tax carries tax. */
	public const TAXED = 'taxed';
	/** A product saved with a taxable category carries no tax. */
	public const UNTAXED = 'untaxed';
	/** A paid shipping charge carries no tax. Shipping has no saved category of its own. */
	public const UNTAXED_SHIPPING = 'untaxed_shipping';
	/** A fee carries no tax and has no saved category of its own. */
	public const UNTAXED_CHARGE = 'untaxed_charge';
	/** A qualified invoice or credit note was requested for an order without a taxed line. */
	public const NOTHING_TAXED = 'nothing_taxed';
	/** None of the above: the saved rates disagree with the purchase evidence or the confirmed periods. */
	public const EVIDENCE = 'evidence';

	/**
	 * The first recognised cause of a 'classification' refusal, with the names of the lines concerned
	 * and, for products without a category, their product IDs.
	 *
	 * @return array{cause:string,names:list<string>,products:list<int>}
	 */
	public static function classification( WC_Order $order, string $type ): array {
		try {
			return CheckedRead::run( static fn(): array => self::find( $order, $type ) );
		} catch ( Throwable $error ) {
			return self::result( self::EVIDENCE );
		}
	}

	/**
	 * The rounding method under which DocumentData::build() accepts the order when it refused the
	 * selected one with 'amount', or null when no other method helps. Nothing is saved.
	 */
	public static function rounding( WC_Order $order, string $type, array $form ): ?string {
		foreach ( DocumentData::MODES as $mode ) {
			if ( ( $form['rounding'] ?? '' ) === $mode ) {
				continue; }
			try {
				DocumentData::build( $order, $type, array( 'rounding' => $mode ) + $form, new Clock() );
				return $mode;
			} catch ( Throwable $error ) {
				continue;
			}
		}
		return null;
	}

	private static function result( string $cause, array $names = array(), array $products = array() ): array {
		return array(
			'cause'    => $cause,
			'names'    => array_values( array_unique( $names ) ),
			'products' => array_values( array_unique( $products ) ),
		);
	}

	private static function find( WC_Order $order, string $type ): array {
		$rates  = array();
		$broken = array();
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			if ( ! $tax instanceof WC_Order_Item_Tax ) {
				return self::result( self::EVIDENCE ); }
			$id = $tax->get_rate_id( 'edit' );
			if ( null === RecordedAmounts::ratePercent( $tax ) || isset( $rates[ $id ] ) ) {
				$label    = $tax->get_label( 'edit' );
				$broken[] = '' !== $label ? $label : $tax->get_rate_code( 'edit' );
			}
			$rates[ $id ] = true;
		}
		if ( $broken ) {
			return self::result( self::TAX_LINE, $broken );
		}
		$found = array_fill_keys( array( self::NO_CATEGORY, self::SEVERAL_RATES, self::TAXED, self::UNTAXED, self::UNTAXED_SHIPPING, self::UNTAXED_CHARGE ), array() );
		$ids   = array();
		$taxed = false;
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product && ! $item instanceof WC_Order_Item_Fee && ! $item instanceof WC_Order_Item_Shipping ) {
				continue; }
			$name = $item->get_name( 'edit' );
			$keys = array_keys( $item->get_taxes( 'edit' )['total'] ?? array() );
			if ( count( $keys ) > 1 || ( $keys && ! isset( $rates[ $keys[0] ] ) ) ) {
				$found[ self::SEVERAL_RATES ][] = $name;
				continue;
			}
			$taxed = $taxed || (bool) $keys;
			if ( $item instanceof WC_Order_Item_Product ) {
				$category = CheckoutLineFacts::read( $item )['category'];
				if ( null === $category ) {
					$found[ self::NO_CATEGORY ][] = $name;
					$product                      = $item->get_variation_id( 'edit' ) ? $item->get_variation_id( 'edit' ) : $item->get_product_id( 'edit' );
					if ( $product > 0 ) {
						$ids[] = (int) $product; }
					continue;
				}
			} elseif ( $item instanceof WC_Order_Item_Fee ) {
				$category = RecordedAmounts::feeCategory( $item );
				if ( null === $category ) {
					continue; }
			} else {
				$category = 'shipping';
			}
			$without_tax = in_array( $category, Transaction::NON_TAX_CATEGORIES, true );
			if ( $without_tax && $keys ) {
				$found[ self::TAXED ][] = $name;
			} elseif ( ! $without_tax && ! $keys ) {
				if ( $item instanceof WC_Order_Item_Product ) {
					$found[ self::UNTAXED ][] = $name;
				} elseif ( $item instanceof WC_Order_Item_Fee ) {
					$found[ self::UNTAXED_CHARGE ][] = $name;
				} elseif ( 0.0 !== (float) $item->get_total( 'edit' ) ) {
					// Free shipping without tax is accepted; a paid one needs a saved rate.
					$found[ self::UNTAXED_SHIPPING ][] = $name;
				}
			}
		}
		foreach ( $found as $cause => $names ) {
			if ( $names ) {
				return self::result( $cause, $names, self::NO_CATEGORY === $cause ? $ids : array() );
			}
		}
		if ( ! $taxed && in_array( $type, array( 'invoice', 'credit' ), true ) ) {
			return self::result( self::NOTHING_TAXED );
		}
		return self::result( self::EVIDENCE );
	}
}
