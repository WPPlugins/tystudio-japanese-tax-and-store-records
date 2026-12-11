<?php
/** Check the product and the store operator's authority over its variable parent. */

declare(strict_types=1);

namespace TYStudio\TaxJP\Adapters\WooCommerce;

final class ProductAccess {
	public static function canEdit( int $actor, int $id ): bool {
		if ( $actor < 1 || $id < 1 ) {
			return false; }
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) || ! user_can( $actor, 'edit_post', $id ) ) {
			return false;
		}
		if ( 'product_variation' !== $post->post_type ) {
			return true; }
		$parent = (int) $post->post_parent;
		return $parent > 0 && 'product' === get_post_type( $parent ) && user_can( $actor, 'edit_post', $parent );
	}
}
