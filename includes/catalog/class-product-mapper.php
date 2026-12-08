<?php
/**
 * Maps WooCommerce products onto UCP product, variant, and detail shapes.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Catalog;

use MuseConnect\Money;
use WC_Product;
use WC_Product_Attribute;

defined( 'ABSPATH' ) || exit;

/**
 * WC_Product to UCP catalog objects. Prices follow wc_get_price_to_display().
 */
final class Product_Mapper {

	/**
	 * Full product, including every variation. Featured variant is first.
	 *
	 * @param WC_Product $product Simple or variable product.
	 * @return array<string, mixed>
	 */
	public function to_product( WC_Product $product ): array {
		$currency    = get_woocommerce_currency();
		$variations  = $this->child_variations( $product );
		$is_variable = $product->is_type( 'variable' ) && $variations;

		$mapped = array(
			'id'          => (string) $product->get_id(),
			'title'       => $product->get_name(),
			'description' => $this->description( $product ),
		);

		$this->put_optional( $mapped, 'handle', $product->get_slug() );
		$this->put_optional( $mapped, 'url', (string) get_permalink( $product->get_id() ) );

		$categories = $this->categories( $product );
		if ( $categories ) {
			$mapped['categories'] = $categories;
		}

		$tags = $this->tags( $product );
		if ( $tags ) {
			$mapped['tags'] = $tags;
		}

		$media = $this->media( $product );
		if ( $media ) {
			$mapped['media'] = $media;
		}

		$options = $this->product_options( $product );
		if ( $options ) {
			$mapped['options'] = $options;
		}

		$rating = $this->rating( $product );
		if ( $rating ) {
			$mapped['rating'] = $rating;
		}

		if ( $is_variable ) {
			$selling  = array();
			$regulars = array();
			$any_sale = false;
			foreach ( $variations as $variation ) {
				$selling_amount = $this->minor_price( $variation, $currency );
				if ( null === $selling_amount ) {
					continue;
				}
				$selling[]      = $selling_amount;
				$regular_amount = $this->minor_price( $variation, $currency, (string) $variation->get_regular_price() );
				if ( null !== $regular_amount ) {
					$regulars[] = $regular_amount;
				}
				if ( $variation->is_on_sale() ) {
					$any_sale = true;
				}
			}
			if ( $selling ) {
				$mapped['price_range'] = $this->range( $selling, $currency );
				if ( $any_sale && $regulars ) {
					$mapped['list_price_range'] = $this->range( $regulars, $currency );
				}
			}

			$ordered            = $this->featured_first( $variations );
			$mapped['variants'] = array();
			foreach ( $ordered as $variation ) {
				$mapped['variants'][] = $this->to_variant( $variation, $product );
			}
		} else {
			$amount = $this->minor_price( $product, $currency );
			if ( null !== $amount ) {
				$mapped['price_range'] = array(
					'min' => $this->price_object( $amount, $currency ),
					'max' => $this->price_object( $amount, $currency ),
				);
				if ( $product->is_on_sale() ) {
					$regular = $this->minor_price( $product, $currency, (string) $product->get_regular_price() );
					if ( null !== $regular ) {
						$mapped['list_price_range'] = array(
							'min' => $this->price_object( $regular, $currency ),
							'max' => $this->price_object( $regular, $currency ),
						);
					}
				}
			}
			$mapped['variants'] = array( $this->to_variant( $product ) );
		}//end if

		return $mapped;
	}

	/**
	 * One UCP variant. A simple product's variant id is the product id.
	 *
	 * @param WC_Product      $product         Simple product or variation.
	 * @param WC_Product|null $parent_product Parent of a variation. Loaded when omitted.
	 * @return array
	 */
	public function to_variant( WC_Product $product, ?WC_Product $parent_product = null ): array {
		$currency = get_woocommerce_currency();
		$variant  = array(
			'id'           => (string) $product->get_id(),
			'title'        => $product->get_name(),
			'description'  => $this->description( $product ),
			'availability' => $this->availability( $product ),
		);

		$amount = $this->minor_price( $product, $currency );
		if ( null !== $amount ) {
			$variant['price'] = $this->price_object( $amount, $currency );
		}

		if ( $product->is_on_sale() ) {
			$list_amount = $this->minor_price( $product, $currency, (string) $product->get_regular_price() );
			if ( null !== $list_amount ) {
				$variant['list_price'] = $this->price_object( $list_amount, $currency );
			}
		}

		$this->put_optional( $variant, 'sku', $product->get_sku() );

		if ( $product->is_type( 'variation' ) ) {
			if ( ! $parent_product instanceof WC_Product ) {
				$loaded         = wc_get_product( $product->get_parent_id() );
				$parent_product = $loaded instanceof WC_Product ? $loaded : null;
			}
			if ( $parent_product instanceof WC_Product ) {
				$options = $this->variation_option_pairs( $product, $parent_product );
				if ( $options ) {
					$variant['options'] = $options;
				}
			}
		}

		$media = $this->media( $product );
		if ( $media ) {
			$variant['media'] = $media;
		}

		return $variant;
	}

	/**
	 * Get-product detail: effective selection, matching variants, option flags.
	 *
	 * A forced variation (the request id was a variant id) becomes variants[0]
	 * and its options replace any requested selection.
	 *
	 * @param WC_Product      $product Parent or simple product.
	 * @param array           $body    Request fields selected and preferences.
	 * @param WC_Product|null $forced     Variation addressed directly by id.
	 * @param array|null      $variations Variations already loaded, or null to load them.
	 * @return array<string, mixed>
	 */
	public function to_detail( WC_Product $product, array $body = array(), ?WC_Product $forced = null, ?array $variations = null ): array {
		$mapped = $this->to_product( $product );
		if ( ! $product->is_type( 'variable' ) ) {
			return $mapped;
		}

		if ( null === $variations ) {
			$variations = $this->child_variations( $product );
		}
		if ( ! $variations ) {
			return $mapped;
		}

		if ( $forced instanceof WC_Product ) {
			$effective = $this->variation_option_pairs( $forced, $product );
		} else {
			$requested = $this->canonicalize_selected(
				$product,
				is_array( $body['selected'] ?? null ) ? $body['selected'] : array()
			);
			if ( ! $requested ) {
				$featured  = $this->featured_from( $variations );
				$effective = $featured instanceof WC_Product ? $this->variation_option_pairs( $featured, $product ) : array();
			} else {
				$preferences = is_array( $body['preferences'] ?? null ) ? $body['preferences'] : array();
				$effective   = $this->relax( $variations, $product, $requested, $preferences );
			}
		}

		$matches = $this->matching_variations( $variations, $product, $effective );
		$ordered = $this->order_matches( $matches, $forced );

		$mapped['variants'] = array();
		foreach ( $ordered as $variation ) {
			$mapped['variants'][] = $this->to_variant( $variation, $product );
		}
		$mapped['options'] = $this->detail_options( $product, $variations, $effective );
		if ( $mapped['options'] ) {
			$mapped['selected'] = array_values( $effective );
		}

		return $mapped;
	}

	/**
	 * Published child variations in menu order.
	 *
	 * @param WC_Product $product Variable product.
	 * @return WC_Product[]
	 */
	public function child_variations( WC_Product $product ): array {
		if ( ! $product->is_type( 'variable' ) ) {
			return array();
		}

		$children = array_map( 'intval', $product->get_children() );

		/**
		 * Filters how many variations one catalog response may hydrate for a product.
		 *
		 * Extra children are skipped (silent truncation). Raise this for stores with
		 * very large matrices.
		 *
		 * @since 0.1.0
		 *
		 * @param int        $max     Maximum variations. Default 100. Values below 1 become 1.
		 * @param WC_Product $product Variable product being mapped.
		 */
		$max      = max( 1, (int) apply_filters( 'museconnect_catalog_max_variations', 100, $product ) );
		$children = array_slice( $children, 0, $max );
		_prime_post_caches( $children, true, true );

		$variations = array();
		foreach ( $children as $child_id ) {
			$variation = wc_get_product( $child_id );
			if (
				$variation instanceof WC_Product
				&& $variation->is_type( 'variation' )
				&& 'publish' === $variation->get_status()
				&& $variation->is_purchasable()
			) {
				$variations[] = $variation;
			}
		}

		usort(
			$variations,
			static function ( WC_Product $a, WC_Product $b ): int {
				$by_menu = $a->get_menu_order() <=> $b->get_menu_order();
				return 0 !== $by_menu ? $by_menu : ( $a->get_id() <=> $b->get_id() );
			}
		);

		return $variations;
	}

	/**
	 * First in-stock variation, otherwise the first variation.
	 *
	 * @param WC_Product $product Variable product.
	 */
	public function featured_variation( WC_Product $product ): ?WC_Product {
		return $this->featured_from( $this->child_variations( $product ) );
	}

	/**
	 * First available variation, otherwise the first one.
	 *
	 * @param array $variations Variations in menu order.
	 */
	private function featured_from( array $variations ): ?WC_Product {
		foreach ( $variations as $variation ) {
			if ( $this->is_available( $variation ) ) {
				return $variation;
			}
		}
		return $variations[0] ?? null;
	}

	/**
	 * Featured variation, then the rest in menu order.
	 *
	 * @param array $variations Variations in menu order.
	 * @return array
	 */
	private function featured_first( array $variations ): array {
		$featured = $this->featured_from( $variations );
		if ( ! $featured instanceof WC_Product ) {
			return $variations;
		}
		$rest = array();
		foreach ( $variations as $variation ) {
			if ( $variation->get_id() !== $featured->get_id() ) {
				$rest[] = $variation;
			}
		}
		return array_merge( array( $featured ), $rest );
	}

	/**
	 * Put the forced variation or the featured match first.
	 *
	 * @param array           $matches Matching variations in menu order.
	 * @param WC_Product|null $forced  Variation that must lead.
	 * @return array
	 */
	private function order_matches( array $matches, ?WC_Product $forced ): array {
		if ( $forced instanceof WC_Product ) {
			$rest = array();
			foreach ( $matches as $variation ) {
				if ( $variation->get_id() !== $forced->get_id() ) {
					$rest[] = $variation;
				}
			}
			return array_merge( array( $forced ), $rest );
		}
		return $this->featured_first( $matches );
	}

	/**
	 * Min and max price objects for a list of minor-unit amounts.
	 *
	 * @param array  $amounts  Minor units.
	 * @param string $currency Store currency.
	 * @return array
	 */
	private function range( array $amounts, string $currency ): array {
		return array(
			'min' => $this->price_object( (int) min( $amounts ), $currency ),
			'max' => $this->price_object( (int) max( $amounts ), $currency ),
		);
	}

	/**
	 * UCP price object from an amount already in minor units.
	 *
	 * @param int    $amount   Minor units.
	 * @param string $currency Store currency.
	 * @return array
	 */
	private function price_object( int $amount, string $currency ): array {
		return array(
			'amount'   => $amount,
			'currency' => strtoupper( $currency ),
		);
	}

	/**
	 * Whether the product or variation has a price an agent can be quoted.
	 *
	 * @param WC_Product $product Simple product or variation.
	 */
	public function has_price( WC_Product $product ): bool {
		return '' !== (string) $product->get_price() && $product->is_purchasable();
	}

	/**
	 * Display price in minor units. Pass $regular to price the pre-sale amount.
	 *
	 * @param WC_Product  $product  Product or variation.
	 * @param string      $currency Store currency.
	 * @param string|null $regular  Regular price override when computing list price.
	 */
	private function minor_price( WC_Product $product, string $currency, ?string $regular = null ): ?int {
		$args = array();
		if ( null !== $regular ) {
			if ( '' === $regular ) {
				return null;
			}
			$args['price'] = $regular;
		} elseif ( '' === (string) $product->get_price() ) {
			return null;
		}
		return Money::to_minor( wc_get_price_to_display( $product, $args ), $currency );
	}

	/**
	 * UCP availability object.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array
	 */
	private function availability( WC_Product $product ): array {
		$statuses = array(
			'instock'     => 'in_stock',
			'onbackorder' => 'backorder',
			'outofstock'  => 'out_of_stock',
		);
		$stock    = $product->get_stock_status();
		return array(
			'available' => $this->is_available( $product ),
			'status'    => $statuses[ $stock ] ?? 'out_of_stock',
		);
	}

	/**
	 * Purchasable and not out of stock. Backorder counts as available.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	private function is_available( WC_Product $product ): bool {
		return $product->is_purchasable() && 'outofstock' !== $product->get_stock_status();
	}

	/**
	 * HTML and plain text. Empty content falls back to the short description, then the title.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array
	 */
	private function description( WC_Product $product ): array {
		foreach ( array( $product->get_description( 'edit' ), $product->get_short_description( 'edit' ) ) as $html ) {
			if ( $this->has_text( (string) $html ) ) {
				return $this->description_object( (string) $html );
			}
		}
		return $this->description_object( $product->get_name() );
	}

	/**
	 * Description object from one HTML or plain source.
	 *
	 * @param string $html Source HTML or plain text.
	 * @return array
	 */
	private function description_object( string $html ): array {
		$stripped = wp_strip_all_tags( strip_shortcodes( $html ) );
		$plain    = preg_replace( '/\s+/u', ' ', $stripped );
		if ( ! is_string( $plain ) ) {
			$plain = $stripped;
		}
		return array(
			'html'  => $html,
			'plain' => trim( $plain ),
		);
	}

	/**
	 * True when stripping tags leaves non-whitespace text.
	 *
	 * @param string $html Source HTML.
	 */
	private function has_text( string $html ): bool {
		return '' !== trim( wp_strip_all_tags( $html ) );
	}

	/**
	 * Merchant categories from product_cat term names.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function categories( WC_Product $product ): array {
		$terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$categories = array();
		foreach ( $terms as $term ) {
			if ( '' === $term->name ) {
				continue;
			}
			$categories[] = array(
				'value'    => html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'taxonomy' => 'merchant',
			);
		}
		return $categories;
	}

	/**
	 * Product tag names.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function tags( WC_Product $product ): array {
		$terms = get_the_terms( $product->get_id(), 'product_tag' );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$tags = array();
		foreach ( $terms as $term ) {
			if ( '' !== $term->name ) {
				$tags[] = $term->name;
			}
		}
		return $tags;
	}

	/**
	 * Featured image, then gallery.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function media( WC_Product $product ): array {
		$ids      = array();
		$featured = $product->get_image_id();
		if ( $featured ) {
			$ids[] = (int) $featured;
		}
		foreach ( $product->get_gallery_image_ids() as $gallery_id ) {
			$gallery_id = (int) $gallery_id;
			if ( $gallery_id && ! in_array( $gallery_id, $ids, true ) ) {
				$ids[] = $gallery_id;
			}
		}

		$media = array();
		foreach ( $ids as $attachment_id ) {
			$item = $this->media_item( $attachment_id );
			if ( $item ) {
				$media[] = $item;
			}
		}
		return $media;
	}

	/**
	 * One image media object, or null when the attachment has no URL.
	 *
	 * @param int $attachment_id Attachment id.
	 * @return array|null
	 */
	private function media_item( int $attachment_id ): ?array {
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		$item = array(
			'type' => 'image',
			'url'  => $url,
		);
		$alt  = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' !== $alt ) {
			$item['alt_text'] = $alt;
		}
		$src = wp_get_attachment_image_src( $attachment_id, 'full' );
		if ( is_array( $src ) ) {
			if ( ! empty( $src[1] ) ) {
				$item['width'] = (int) $src[1];
			}
			if ( ! empty( $src[2] ) ) {
				$item['height'] = (int) $src[2];
			}
		}
		return $item;
	}

	/**
	 * Rating when the product has at least one review.
	 *
	 * @param WC_Product $product Product.
	 * @return array|null
	 */
	private function rating( WC_Product $product ): ?array {
		$count = (int) $product->get_review_count();
		if ( $count < 1 ) {
			return null;
		}
		return array(
			'value'     => (float) $product->get_average_rating(),
			'scale_max' => 5,
			'count'     => $count,
		);
	}

	/**
	 * Configurable options without per-request availability flags.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	private function product_options( WC_Product $product ): array {
		$options = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute->get_variation() ) {
				continue;
			}
			$values = array();
			foreach ( $this->attribute_labels( $attribute ) as $label ) {
				$values[] = array( 'label' => $label );
			}
			if ( $values ) {
				$options[] = array(
					'name'   => $this->attribute_name( $attribute ),
					'values' => $values,
				);
			}
		}
		return $options;
	}

	/**
	 * Option values gain available and exists relative to the other effective selections.
	 *
	 * @param WC_Product $product    Variable product.
	 * @param array      $variations All variations.
	 * @param array      $effective  Effective selection.
	 * @return array
	 */
	private function detail_options( WC_Product $product, array $variations, array $effective ): array {
		$options = $this->product_options( $product );
		foreach ( $options as $index => $option ) {
			foreach ( $option['values'] as $value_index => $value ) {
				$probe = array();
				foreach ( $effective as $choice ) {
					if ( ! $this->labels_equal( (string) $choice['name'], (string) $option['name'] ) ) {
						$probe[] = $choice;
					}
				}
				$probe[]   = array(
					'name'  => $option['name'],
					'label' => $value['label'],
				);
				$matches   = $this->matching_variations( $variations, $product, $probe );
				$available = false;
				foreach ( $matches as $variation ) {
					if ( $this->is_available( $variation ) ) {
						$available = true;
						break;
					}
				}
				$options[ $index ]['values'][ $value_index ]['available'] = $available;
				$options[ $index ]['values'][ $value_index ]['exists']    = (bool) $matches;
			}//end foreach
		}//end foreach
		return $options;
	}

	/**
	 * Labels for one attribute's values.
	 *
	 * @param WC_Product_Attribute $attribute Attribute.
	 * @return array
	 */
	private function attribute_labels( WC_Product_Attribute $attribute ): array {
		$labels = array();
		foreach ( $attribute->get_options() as $option ) {
			if ( $attribute->is_taxonomy() ) {
				$term = get_term( (int) $option, $attribute->get_name() );
				if ( $term && ! is_wp_error( $term ) && '' !== $term->name ) {
					$labels[] = $term->name;
				}
				continue;
			}
			$label = (string) $option;
			if ( '' !== $label ) {
				$labels[] = $label;
			}
		}
		return $labels;
	}

	/**
	 * Display name for an attribute.
	 *
	 * @param WC_Product_Attribute $attribute Attribute.
	 */
	private function attribute_name( WC_Product_Attribute $attribute ): string {
		$label = wc_attribute_label( $attribute->get_name() );
		return '' !== $label ? $label : $attribute->get_name();
	}

	/**
	 * Selected option name and label pairs for a variation.
	 *
	 * @param WC_Product $variation       Variation.
	 * @param WC_Product $parent_product  Parent variable product.
	 * @return array
	 */
	private function variation_option_pairs( WC_Product $variation, WC_Product $parent_product ): array {
		$raw   = $variation->get_attributes();
		$pairs = array();
		foreach ( $parent_product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			$key   = sanitize_title( $attribute->get_name() );
			$value = $raw[ $key ] ?? ( $raw[ $attribute->get_name() ] ?? '' );
			if ( '' === (string) $value ) {
				continue;
			}
			$label = (string) $value;
			if ( $attribute->is_taxonomy() ) {
				$term = get_term_by( 'slug', $label, $attribute->get_name() );
				if ( $term && ! is_wp_error( $term ) ) {
					$label = $term->name;
				}
			}
			$pairs[] = array(
				'name'  => $this->attribute_name( $attribute ),
				'label' => $label,
			);
		}//end foreach
		return $pairs;
	}

	/**
	 * Request selections rewritten onto the product's option names and labels.
	 *
	 * @param WC_Product $product   Product.
	 * @param array      $requested Requested selected options.
	 * @return array
	 */
	private function canonicalize_selected( WC_Product $product, array $requested ): array {
		$definitions = $this->product_options( $product );
		$selected    = array();
		$seen        = array();
		foreach ( $requested as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			if ( ! is_scalar( $item['name'] ?? null ) || ! is_scalar( $item['label'] ?? null ) ) {
				continue;
			}
			$req_name  = trim( (string) $item['name'] );
			$req_label = trim( (string) $item['label'] );
			foreach ( $definitions as $option ) {
				if ( ! $this->labels_equal( $option['name'], $req_name ) ) {
					continue;
				}
				$key = mb_strtolower( $option['name'], 'UTF-8' );
				if ( isset( $seen[ $key ] ) ) {
					break;
				}
				$label = $this->canonical_option_label( $product, $option['name'], $req_label );
				if ( null === $label ) {
					$label = $req_label;
					foreach ( $option['values'] as $value ) {
						$candidate = is_array( $value ) ? (string) ( $value['label'] ?? '' ) : (string) $value;
						if ( $this->labels_equal( $candidate, $req_label ) ) {
							$label = $candidate;
							break;
						}
					}
				}
				$selected[]   = array(
					'name'  => $option['name'],
					'label' => $label,
				);
				$seen[ $key ] = true;
				break;
			}//end foreach
		}//end foreach
		return $selected;
	}

	/**
	 * Term name for a requested option label, matched case-insensitively or by slug.
	 *
	 * @param WC_Product $product     Product that defines the option.
	 * @param string     $option_name Display name of the option.
	 * @param string     $req_label   Label or slug from the request.
	 * @return string|null Canonical label, or null when the option has no such value.
	 */
	private function canonical_option_label( WC_Product $product, string $option_name, string $req_label ): ?string {
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			if ( ! $this->labels_equal( $this->attribute_name( $attribute ), $option_name ) ) {
				continue;
			}
			$resolved = null;
			foreach ( $this->attribute_labels( $attribute ) as $label ) {
				if ( $this->labels_equal( $label, $req_label ) ) {
					$resolved = $label;
					break;
				}
			}
			if ( $attribute->is_taxonomy() ) {
				$term = get_term_by( 'slug', sanitize_title( $req_label ), $attribute->get_name() );
				if ( ( ! $term || is_wp_error( $term ) ) && '' !== $req_label ) {
					$term = get_term_by( 'name', $req_label, $attribute->get_name() );
				}
				if ( $term && ! is_wp_error( $term ) && '' !== $term->name ) {
					return $term->name;
				}
			}
			if ( null !== $resolved ) {
				return $resolved;
			}
		}//end foreach
		if ( function_exists( 'wc_attribute_taxonomy_name' ) ) {
			$taxonomy = wc_attribute_taxonomy_name( sanitize_title( $option_name ) );
			if ( taxonomy_exists( $taxonomy ) ) {
				$term = get_term_by( 'slug', sanitize_title( $req_label ), $taxonomy );
				if ( $term && ! is_wp_error( $term ) && '' !== $term->name ) {
					return $term->name;
				}
			}
		}
		return null;
	}

	/**
	 * Drop selections from the end of preferences, or of selected, until one variation matches.
	 *
	 * @param array      $variations  All variations.
	 * @param WC_Product $product     Variable product.
	 * @param array      $selected    Canonical selection, request order.
	 * @param array      $preferences Relaxation priority. The end is dropped first.
	 * @return array
	 */
	private function relax( array $variations, WC_Product $product, array $selected, array $preferences ): array {
		if ( $this->matching_variations( $variations, $product, $selected ) ) {
			return $selected;
		}

		$by_preference = array();
		foreach ( $preferences as $preference ) {
			if ( ! is_scalar( $preference ) ) {
				continue;
			}
			$preference = trim( (string) $preference );
			foreach ( $selected as $choice ) {
				if ( $this->labels_equal( $choice['name'], $preference ) ) {
					$by_preference[] = $choice['name'];
					break;
				}
			}
		}

		$drop_order = array();
		foreach ( $selected as $choice ) {
			$listed = false;
			foreach ( $by_preference as $name ) {
				if ( $this->labels_equal( $choice['name'], $name ) ) {
					$listed = true;
					break;
				}
			}
			if ( ! $listed ) {
				$drop_order[] = $choice['name'];
			}
		}
		foreach ( array_reverse( $by_preference ) as $name ) {
			array_unshift( $drop_order, $name );
		}
		if ( ! $drop_order ) {
			foreach ( $selected as $choice ) {
				$drop_order[] = $choice['name'];
			}
		}

		$current = $selected;
		while ( $drop_order && ! $this->matching_variations( $variations, $product, $current ) ) {
			$drop = (string) array_pop( $drop_order );
			$next = array();
			foreach ( $current as $choice ) {
				if ( ! $this->labels_equal( $choice['name'], $drop ) ) {
					$next[] = $choice;
				}
			}
			$current = $next;
		}
		return $current;
	}

	/**
	 * Variations that match every selection.
	 *
	 * @param array      $variations     Variations to test.
	 * @param WC_Product $parent_product Parent variable product.
	 * @param array      $selected       Selection that must all match.
	 * @return array
	 */
	private function matching_variations( array $variations, WC_Product $parent_product, array $selected ): array {
		$matches = array();
		foreach ( $variations as $variation ) {
			if ( $this->variation_matches( $variation, $parent_product, $selected ) ) {
				$matches[] = $variation;
			}
		}
		return $matches;
	}

	/**
	 * True when the variation matches every selected option.
	 *
	 * @param WC_Product $variation      Variation.
	 * @param WC_Product $parent_product Parent variable product.
	 * @param array      $selected       Selection.
	 */
	private function variation_matches( WC_Product $variation, WC_Product $parent_product, array $selected ): bool {
		if ( ! $selected ) {
			return true;
		}
		foreach ( $selected as $choice ) {
			$label = $this->variation_choice_label( $variation, $parent_product, (string) $choice['name'] );
			if ( null === $label ) {
				continue;
			}
			if ( ! $this->labels_equal( $label, (string) $choice['label'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Display label for one variation attribute, or null when the variation accepts any value.
	 *
	 * @param WC_Product $variation      Variation.
	 * @param WC_Product $parent_product Parent variable product.
	 * @param string     $choice_name    Attribute display name from the request.
	 * @return string|null
	 */
	private function variation_choice_label( WC_Product $variation, WC_Product $parent_product, string $choice_name ): ?string {
		$raw = $variation->get_attributes();
		foreach ( $parent_product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ! $attribute->get_variation() ) {
				continue;
			}
			if ( ! $this->labels_equal( $this->attribute_name( $attribute ), $choice_name ) ) {
				continue;
			}
			$key   = sanitize_title( $attribute->get_name() );
			$value = $raw[ $key ] ?? ( $raw[ $attribute->get_name() ] ?? '' );
			if ( '' === (string) $value ) {
				return null;
			}
			$label = (string) $value;
			if ( $attribute->is_taxonomy() ) {
				$term = get_term_by( 'slug', $label, $attribute->get_name() );
				if ( $term && ! is_wp_error( $term ) ) {
					$label = $term->name;
				}
			}
			return $label;
		}//end foreach
		return null;
	}

	/**
	 * Case-insensitive UTF-8 label comparison.
	 *
	 * @param string $a First label.
	 * @param string $b Second label.
	 */
	private function labels_equal( string $a, string $b ): bool {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $a, 'UTF-8' ) === mb_strtolower( $b, 'UTF-8' );
		}
		return 0 === strcasecmp( $a, $b );
	}

	/**
	 * Set a string field only when it is non-empty.
	 *
	 * @param array  $target Array to mutate.
	 * @param string $key    Key to set.
	 * @param string $value  Omitted when empty.
	 */
	private function put_optional( array &$target, string $key, string $value ): void {
		if ( '' !== $value ) {
			$target[ $key ] = $value;
		}
	}
}
