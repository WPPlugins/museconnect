<?php
/**
 * Catalog visibility, search, lookup, and get-product resolution.
 *
 * @package MuseConnect
 */

namespace MuseConnect\Catalog;

use MuseConnect\Admin\Product_Visibility;
use MuseConnect\Settings;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the live WooCommerce catalog. Nothing here is persisted.
 */
final class Catalog_Query {

	public const MAX_LIMIT = 50;

	public const MAX_IDS = 50;

	public const DEFAULT_LIMIT = 10;

	/**
	 * Hard cap on product IDs considered per search (avoids unbounded full-catalog scans).
	 */
	private const MAX_CANDIDATES = 200;

	/**
	 * Custom query var carrying the query words into filter_candidate_where().
	 */
	private const TEXT_QUERY_VAR = 'museconnect_text_words';

	/**
	 * Custom query var carrying the keyset cursor (product id) into filter_candidate_where().
	 */
	private const AFTER_QUERY_VAR = 'museconnect_after_id';

	/**
	 * Query words pushed into SQL (the PHP match still checks every word).
	 */
	private const MAX_SQL_WORDS = 10;

	/**
	 * Products whose posts, terms, and meta are loaded per query while scanning.
	 */
	private const PRIME_CHUNK = 200;

	/**
	 * Product mapper.
	 *
	 * @var Product_Mapper
	 */
	private Product_Mapper $mapper;

	/**
	 * Wire the product mapper.
	 *
	 * @param Product_Mapper|null $mapper Mapper instance. A default is created when omitted.
	 */
	public function __construct( ?Product_Mapper $mapper = null ) {
		$this->mapper = $mapper ?? new Product_Mapper();
	}

	/**
	 * Search. Returns either an error or a payload of products, pagination, and messages.
	 *
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>
	 */
	public function search( array $body ): array {
		if ( array_key_exists( 'query', $body ) && ! is_scalar( $body['query'] ) ) {
			return $this->error( 'invalid_request', __( 'Search requires a query or a recognized filter.', 'museconnect' ) );
		}

		if ( ! $this->has_search_input( $body ) ) {
			return $this->error( 'invalid_request', __( 'Search requires a query or a recognized filter.', 'museconnect' ) );
		}

		$limit = $this->page_limit( $body );
		if ( isset( $limit['error'] ) ) {
			return $limit;
		}

		$cursor = $this->page_cursor( $body );
		if ( isset( $cursor['error'] ) ) {
			return $cursor;
		}

		$filters  = $this->parse_filters( $body );
		$query    = trim( (string) ( $body['query'] ?? '' ) );
		$term_ids = $filters['categories'] ? $this->category_filter_term_ids( $filters['categories'] ) : array();
		$after    = $cursor['after'];
		$per_page = $limit['limit'];
		$budget   = $this->candidate_budget();

		// Keyset pagination by product id (ascending). Complete mode: every candidate fits the budget, so
		// the whole set is scanned and total_count is exact on every page. Budget mode: only candidates
		// after the cursor are scanned, at most $budget per request, and total_count is omitted.
		$first_ids = $this->candidate_ids( $query, $term_ids, 0, $budget + 1 );
		$complete  = count( $first_ids ) <= $budget;
		$more      = false;
		if ( $complete ) {
			$ids = $first_ids;
		} else {
			$ids  = 0 === $after ? $first_ids : $this->candidate_ids( $query, $term_ids, $after, $budget + 1 );
			$more = count( $ids ) > $budget;
			$ids  = array_slice( $ids, 0, $budget );
		}

		$total        = 0;
		$page         = array();
		$last_page_id = 0;
		$last_scanned = $after;
		$extra        = false;

		foreach ( array_chunk( $ids, self::PRIME_CHUNK ) as $chunk ) {
			_prime_post_caches( $chunk, true, true );

			foreach ( $chunk as $product_id ) {
				$past_cursor = $product_id > $after;
				if ( $past_cursor ) {
					$last_scanned = $product_id;
				}
				$product = wc_get_product( $product_id );
				if ( ! $product instanceof WC_Product || ! $this->is_search_match( $product, $query, $filters['categories'], $term_ids ) ) {
					continue;
				}

				// Mapping is the expensive step, so only products on the requested page or under a price filter are mapped.
				$for_page = $past_cursor && count( $page ) < $per_page;
				$mapped   = null;
				if ( $for_page || $filters['apply_price'] ) {
					$mapped = $this->mapper->to_product( $product );
					if ( $filters['apply_price'] && ! $this->range_overlaps( $mapped, $filters['min'], $filters['max'] ) ) {
						continue;
					}
				}
				if ( $complete ) {
					++$total;
				}
				if ( $for_page ) {
					$page[]       = $mapped;
					$last_page_id = $product_id;
				} elseif ( $past_cursor && ! $extra ) {
					$extra = true;
					if ( ! $complete ) {
						break 2;
					}
				}
			}//end foreach
		}//end foreach

		$has_next   = $extra || $more;
		$pagination = array( 'has_next_page' => $has_next );
		if ( $complete ) {
			$pagination['total_count'] = $total;
		}
		if ( $has_next ) {
			// After a full page the next page starts after its last product; otherwise (budget window
			// exhausted) it starts after the last id scanned, so non-matching rows are not rescanned.
			$pagination['cursor'] = $this->encode_cursor( $extra ? $last_page_id : $last_scanned );
		}

		$payload = array(
			'products'   => $page,
			'pagination' => $pagination,
		);
		if ( $filters['warning'] ) {
			$payload['messages'] = array( $filters['warning'] );
		}

		return array( 'payload' => $payload );
	}

	/**
	 * Batch lookup by product or variation id.
	 *
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>
	 */
	public function lookup( array $body ): array {
		$ids = $this->normalize_ids( $body['ids'] ?? null );
		if ( isset( $ids['error'] ) ) {
			return $ids;
		}

		$filters = $this->parse_filters( $body );
		$groups  = array();
		$missing = array();

		foreach ( $ids['ids'] as $request_id ) {
			$resolved = $this->resolve( $request_id );
			if ( null === $resolved ) {
				$missing[] = $request_id;
				continue;
			}
			$parent_id  = (string) $resolved['parent']->get_id();
			$variant_id = (string) $resolved['variant']->get_id();
			if ( ! isset( $groups[ $parent_id ] ) ) {
				$groups[ $parent_id ] = array(
					'parent'   => $resolved['parent'],
					'variants' => array(),
				);
			}
			if ( ! isset( $groups[ $parent_id ]['variants'][ $variant_id ] ) ) {
				$groups[ $parent_id ]['variants'][ $variant_id ] = array(
					'variant' => $resolved['variant'],
					'inputs'  => array(),
				);
			}
			$groups[ $parent_id ]['variants'][ $variant_id ]['inputs'][] = array(
				'id'    => $request_id,
				'match' => $resolved['match'],
			);
		}//end foreach

		$products = array();
		foreach ( $groups as $group ) {
			$parent = $group['parent'];
			if ( ! $this->matches_categories( $parent, $filters['categories'] ) ) {
				continue;
			}
			$mapped   = $this->mapper->to_product( $parent );
			$variants = array();
			foreach ( $group['variants'] as $entry ) {
				$variant = $this->mapper->to_variant( $entry['variant'], $parent );
				if ( $filters['apply_price'] ) {
					if ( ! isset( $variant['price']['amount'] ) ) {
						continue;
					}
					$amount = (int) $variant['price']['amount'];
					if ( ! $this->amounts_overlap( $amount, $amount, $filters['min'], $filters['max'] ) ) {
						continue;
					}
				}
				$variant['inputs'] = $entry['inputs'];
				$variants[]        = $variant;
			}//end foreach
			if ( ! $variants ) {
				continue;
			}
			$mapped['variants'] = $variants;
			$products[]         = $mapped;
		}//end foreach

		$messages = array();
		foreach ( $missing as $request_id ) {
			$messages[] = array(
				'type'    => 'info',
				'code'    => 'not_found',
				'content' => $request_id,
			);
		}
		if ( $filters['warning'] ) {
			$messages[] = $filters['warning'];
		}

		$payload = array( 'products' => $products );
		if ( $messages ) {
			$payload['messages'] = $messages;
		}

		return array( 'payload' => $payload );
	}

	/**
	 * Single product. Unknown ids are a 200 error envelope, not a transport error.
	 *
	 * @param array<string, mixed> $body Request body.
	 * @return array<string, mixed>
	 */
	public function get_product( array $body ): array {
		$id = $body['id'] ?? null;
		if ( ! is_scalar( $id ) || '' === trim( (string) $id ) ) {
			return $this->error( 'invalid_request', __( 'Product id is required.', 'museconnect' ) );
		}
		$request_id = trim( (string) $id );

		$resolved = $this->resolve( $request_id );
		if ( null === $resolved ) {
			return array(
				'not_found' => $request_id,
			);
		}

		$parent  = $resolved['parent'];
		$forced  = 'exact' === $resolved['match'] ? $resolved['variant'] : null;
		$filters = $this->parse_filters( $body );

		if ( ! $this->matches_categories( $parent, $filters['categories'] ) ) {
			return array( 'not_found' => $request_id );
		}

		$limited_variations = null;
		if ( $filters['apply_price'] && $parent->is_type( 'variable' ) ) {
			$limited_variations = array();
			foreach ( $this->mapper->child_variations( $parent ) as $variation ) {
				$variant = $this->mapper->to_variant( $variation, $parent );
				if ( ! isset( $variant['price']['amount'] ) ) {
					continue;
				}
				$amount = (int) $variant['price']['amount'];
				if ( $this->amounts_overlap( $amount, $amount, $filters['min'], $filters['max'] ) ) {
					$limited_variations[] = $variation;
				}
			}
			if ( ! $limited_variations ) {
				return array( 'not_found' => $request_id );
			}
		}

		$mapped = $this->mapper->to_detail( $parent, $body, $forced, $limited_variations );

		if ( $filters['apply_price'] && ! $parent->is_type( 'variable' ) && ! $this->range_overlaps( $mapped, $filters['min'], $filters['max'] ) ) {
			return array( 'not_found' => $request_id );
		}

		$payload = array( 'product' => $mapped );
		if ( $filters['warning'] ) {
			$payload['messages'] = array( $filters['warning'] );
		}

		return array( 'payload' => $payload );
	}

	/**
	 * Publish, not hidden, and outside the merchant's excluded categories.
	 *
	 * @param WC_Product $product Product or variation. Variations use the parent.
	 */
	public function is_visible( WC_Product $product ): bool {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent instanceof WC_Product && $this->is_visible( $parent );
		}
		if ( 'publish' !== $product->get_status() ) {
			return false;
		}
		if ( '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
			return false;
		}
		if ( 'hidden' === $product->get_catalog_visibility() ) {
			return false;
		}
		if ( Product_Visibility::is_hidden( $product ) ) {
			return false;
		}
		$excluded = Settings::get( 'catalog_excluded_categories' );
		if ( is_array( $excluded ) && $excluded && $this->product_in_excluded_categories( $product, $excluded ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Deduplicate lookup ids and enforce the batch limit.
	 *
	 * @param mixed $raw ids field.
	 * @return array
	 */
	private function normalize_ids( $raw ): array {
		if ( ! is_array( $raw ) || ! $raw ) {
			return $this->error( 'invalid_request', __( 'At least one product id is required.', 'museconnect' ) );
		}

		$ids = array();
		foreach ( $raw as $id ) {
			if ( ! is_scalar( $id ) ) {
				continue;
			}
			$id = trim( (string) $id );
			if ( '' === $id || in_array( $id, $ids, true ) ) {
				continue;
			}
			$ids[] = $id;
		}

		if ( ! $ids ) {
			return $this->error( 'invalid_request', __( 'At least one product id is required.', 'museconnect' ) );
		}
		if ( count( $ids ) > self::MAX_IDS ) {
			return $this->error( 'request_too_large', __( 'Lookup accepts at most 50 ids.', 'museconnect' ) );
		}

		return array( 'ids' => $ids );
	}

	/**
	 * Resolve a product or variation id.
	 *
	 * @param string $id Requested id.
	 * @return array|null Parent, variant, and match, or null when unknown.
	 */
	private function resolve( string $id ): ?array {
		if ( ! ctype_digit( $id ) ) {
			return null;
		}
		$product = wc_get_product( (int) $id );
		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		if ( $product->is_type( 'variation' ) ) {
			if ( 'publish' !== $product->get_status() || ! $this->mapper->has_price( $product ) ) {
				return null;
			}
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product || ! $this->is_visible( $parent ) ) {
				return null;
			}
			return array(
				'parent'  => $parent,
				'variant' => $product,
				'match'   => 'exact',
			);
		}

		if ( ! $this->is_visible( $product ) ) {
			return null;
		}

		if ( $product->is_type( 'variable' ) ) {
			$featured = $this->mapper->featured_variation( $product );
			if ( ! $featured instanceof WC_Product ) {
				return null;
			}
			return array(
				'parent'  => $product,
				'variant' => $featured,
				'match'   => 'featured',
			);
		}

		if ( ! $this->mapper->has_price( $product ) ) {
			return null;
		}

		return array(
			'parent'  => $product,
			'variant' => $product,
			'match'   => 'featured',
		);
	}

	/**
	 * True when the body has a query or a recognized filter.
	 *
	 * @param array $body Request body.
	 */
	private function has_search_input( array $body ): bool {
		if ( array_key_exists( 'query', $body ) && ! is_scalar( $body['query'] ) ) {
			return false;
		}
		if ( '' !== trim( (string) ( $body['query'] ?? '' ) ) ) {
			return true;
		}
		$filters = is_array( $body['filters'] ?? null ) ? $body['filters'] : array();
		if ( is_array( $filters['categories'] ?? null ) ) {
			foreach ( $filters['categories'] as $name ) {
				if ( is_scalar( $name ) && '' !== trim( (string) $name ) ) {
					return true;
				}
			}
		}
		$price = $filters['price'] ?? null;
		if ( is_array( $price ) && ( is_numeric( $price['min'] ?? null ) || is_numeric( $price['max'] ?? null ) ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Page size, default 10, clamped to 50. Values below 1 are an error.
	 *
	 * @param array $body Request body.
	 * @return array
	 */
	private function page_limit( array $body ): array {
		$pagination = is_array( $body['pagination'] ?? null ) ? $body['pagination'] : array();
		if ( ! array_key_exists( 'limit', $pagination ) ) {
			return array( 'limit' => self::DEFAULT_LIMIT );
		}
		$limit = $pagination['limit'];
		if ( ! is_numeric( $limit ) || (int) $limit < 1 ) {
			return $this->error( 'invalid_request', __( 'Pagination limit must be at least 1.', 'museconnect' ) );
		}
		return array( 'limit' => min( self::MAX_LIMIT, (int) $limit ) );
	}

	/**
	 * Decode the pagination cursor into the product id the page starts after (0 = first page).
	 *
	 * @param array $body Request body.
	 * @return array
	 */
	private function page_cursor( array $body ): array {
		$pagination = is_array( $body['pagination'] ?? null ) ? $body['pagination'] : array();
		if ( ! isset( $pagination['cursor'] ) || '' === $pagination['cursor'] ) {
			return array( 'after' => 0 );
		}
		if ( ! is_scalar( $pagination['cursor'] ) ) {
			return $this->error( 'invalid_request', __( 'Pagination cursor is invalid.', 'museconnect' ) );
		}
		$cursor = trim( (string) $pagination['cursor'] );
		if ( '' === $cursor ) {
			return array( 'after' => 0 );
		}
		$after = $this->decode_cursor( $cursor );
		if ( null === $after ) {
			return $this->error( 'invalid_cursor', __( 'Pagination cursor is invalid.', 'museconnect' ) );
		}
		return array( 'after' => $after );
	}

	/**
	 * Opaque base64url keyset cursor: the product id the next page starts after.
	 *
	 * @param int $after_id Last product id covered by this page.
	 */
	private function encode_cursor( int $after_id ): string {
		return rtrim( strtr( base64_encode( 'p:' . $after_id ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Product id encoded in a cursor, or null when the cursor is not `p:<digits>`.
	 * Values above PHP_INT_MAX are clamped before the int cast (an empty page follows).
	 *
	 * @param string $cursor Opaque cursor.
	 */
	private function decode_cursor( string $cursor ): ?int {
		if ( '' === $cursor || 1 === preg_match( '/[^A-Za-z0-9\-_]/', $cursor ) ) {
			return null;
		}
		$padded    = strtr( $cursor, '-_', '+/' );
		$remainder = strlen( $padded ) % 4;
		if ( 0 !== $remainder ) {
			$padded .= str_repeat( '=', 4 - $remainder );
		}
		$raw = base64_decode( $padded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( ! is_string( $raw ) || 1 !== preg_match( '/\Ap:(\d{1,19})\z/', $raw, $match ) ) {
			return null;
		}
		$digits = ltrim( $match[1], '0' );
		$max    = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $max ) || ( strlen( $digits ) === strlen( $max ) && strcmp( $digits, $max ) > 0 ) ) {
			return PHP_INT_MAX;
		}
		return (int) $digits;
	}

	/**
	 * Most candidate products one search request may scan.
	 */
	private function candidate_budget(): int {
		/**
		 * Filters how many published products one catalog search request may scan.
		 *
		 * Stores whose matching candidates fit this budget get an exact total_count; larger
		 * result sets are paged by cursor without one.
		 *
		 * @since 0.1.0
		 *
		 * @param int $max Maximum candidate IDs per request. Default 1000.
		 */
		return max( 1, (int) apply_filters( 'museconnect_catalog_search_max_candidates', self::MAX_CANDIDATES ) );
	}

	/**
	 * Published product ids for search, capped and pre-filtered at the query layer.
	 *
	 * Never uses `limit => -1`. Text, category, stock and hidden-flag constraints are pushed
	 * into the SQL query before the cap applies, so the cap only counts real candidates and
	 * large catalogs are not loaded into PHP. text_matches_product() still runs on each row.
	 *
	 * @param string $query    Trimmed query text, or '' for filter-only searches.
	 * @param int[]  $term_ids Category term ids (already expanded with descendants), or empty.
	 * @param int    $after_id Only ids greater than this (keyset cursor); 0 for the start.
	 * @param int    $limit    Maximum ids returned.
	 * @return int[]
	 */
	private function candidate_ids( string $query, array $term_ids, int $after_id, int $limit ): array {
		$args = array(
			'status'     => 'publish',
			'limit'      => max( 1, $limit ),
			'return'     => 'ids',
			'orderby'    => 'ID',
			'order'      => 'ASC',
			'type'       => array( 'simple', 'variable', 'grouped', 'external' ),
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded catalog search.
				'relation' => 'OR',
				array(
					'key'     => Product_Visibility::META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => Product_Visibility::META_KEY,
					'value'   => 'yes',
					'compare' => '!=',
				),
			),
		);

		// Match is_search_match(): only `outofstock` is dropped when the setting is on; backorder stays.
		if ( $this->exclude_out_of_stock() ) {
			$args['stock_status'] = array( 'instock', 'onbackorder' );
		} else {
			$args['stock_status'] = array( 'instock', 'outofstock', 'onbackorder' );
		}

		if ( $term_ids ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- category filter from request.
				array(
					'taxonomy'         => 'product_cat',
					'field'            => 'term_id',
					'terms'            => array_map( 'absint', $term_ids ),
					'operator'         => 'IN',
					'include_children' => false,
				),
			);
		}

		$words  = self::query_words( $query );
		$filter = array() !== $words || $after_id > 0;
		if ( $words ) {
			$args[ self::TEXT_QUERY_VAR ] = $words;
		}
		if ( $after_id > 0 ) {
			$args[ self::AFTER_QUERY_VAR ] = $after_id;
		}
		if ( $filter ) {
			add_filter( 'posts_where', array( self::class, 'filter_candidate_where' ), 10, 2 );
		}
		try {
			$ids = wc_get_products( $args );
		} finally {
			if ( $filter ) {
				remove_filter( 'posts_where', array( self::class, 'filter_candidate_where' ), 10 );
			}
		}
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();
		sort( $ids );
		return $ids;
	}

	/**
	 * Whitespace-separated query words, the same split text_matches_product() uses.
	 * At most MAX_SQL_WORDS go to SQL; extra words only narrow the PHP check.
	 *
	 * @param string $query Query text.
	 * @return string[]
	 */
	private static function query_words( string $query ): array {
		$words = preg_split( '/\s+/u', trim( $query ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? array_slice( $words, 0, self::MAX_SQL_WORDS ) : array();
	}

	/**
	 * Narrows the candidate query: `ID > after` for the keyset cursor, and one `LIKE` group per
	 * query word (title, content, excerpt or SKU).
	 *
	 * Only touches the query carrying AFTER_QUERY_VAR / TEXT_QUERY_VAR, so other queries run while
	 * the filter is attached are left alone. Every value goes through absint(), esc_like() and prepare().
	 *
	 * @param string    $where    WHERE clause.
	 * @param \WP_Query $wp_query Query being built.
	 */
	public static function filter_candidate_where( $where, $wp_query ) {
		if ( ! $wp_query instanceof \WP_Query ) {
			return $where;
		}
		global $wpdb;
		$after = absint( $wp_query->get( self::AFTER_QUERY_VAR ) );
		if ( $after > 0 ) {
			$where .= $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after );
		}
		$words = $wp_query->get( self::TEXT_QUERY_VAR );
		if ( ! is_array( $words ) || ! $words ) {
			return $where;
		}
		foreach ( $words as $word ) {
			if ( ! is_string( $word ) || '' === $word ) {
				continue;
			}
			$like   = '%' . $wpdb->esc_like( $word ) . '%';
			$where .= $wpdb->prepare(
				" AND ( {$wpdb->posts}.post_title LIKE %s OR {$wpdb->posts}.post_content LIKE %s OR {$wpdb->posts}.post_excerpt LIKE %s OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} museconnect_sku WHERE museconnect_sku.post_id = {$wpdb->posts}.ID AND museconnect_sku.meta_key = '_sku' AND museconnect_sku.meta_value LIKE %s ) )",
				$like,
				$like,
				$like,
				$like
			);
		}
		return $where;
	}

	/**
	 * Whether a product belongs in the search result, before any price filter.
	 *
	 * @param WC_Product $product    Candidate.
	 * @param string     $query      Trimmed query. Empty matches every product.
	 * @param array      $categories Requested category names. Empty means no category constraint.
	 * @param int[]      $term_ids   Term ids resolved from $categories.
	 */
	private function is_search_match( WC_Product $product, string $query, array $categories, array $term_ids ): bool {
		if ( '' !== $query && ! $this->text_matches_product( $product, $query ) ) {
			return false;
		}
		if ( $product->is_type( 'variation' ) || ! $this->is_visible( $product ) ) {
			return false;
		}
		if ( $this->exclude_out_of_stock() && 'outofstock' === $product->get_stock_status() ) {
			return false;
		}
		if ( $categories && ! $this->has_category_term( $product, $term_ids ) ) {
			return false;
		}
		return $product->is_type( 'variable' ) ? null !== $this->mapper->featured_variation( $product ) : $this->mapper->has_price( $product );
	}

	/**
	 * Category names, price bounds, and a warning when the price currency cannot be converted.
	 *
	 * @param array $body Request body.
	 * @return array
	 */
	private function parse_filters( array $body ): array {
		$filters    = is_array( $body['filters'] ?? null ) ? $body['filters'] : array();
		$categories = array();
		if ( is_array( $filters['categories'] ?? null ) ) {
			foreach ( $filters['categories'] as $name ) {
				if ( ! is_scalar( $name ) ) {
					continue;
				}
				$name = trim( (string) $name );
				if ( '' !== $name ) {
					$categories[] = $name;
				}
			}
		}

		$min     = null;
		$max     = null;
		$apply   = false;
		$warning = null;
		$price   = $filters['price'] ?? null;
		if ( is_array( $price ) && ( is_numeric( $price['min'] ?? null ) || is_numeric( $price['max'] ?? null ) ) ) {
			if ( is_numeric( $price['min'] ?? null ) ) {
				$min = (int) $price['min'];
			}
			if ( is_numeric( $price['max'] ?? null ) ) {
				$max = (int) $price['max'];
			}
			$context  = is_array( $body['context'] ?? null ) ? $body['context'] : array();
			$currency = '';
			if ( isset( $context['currency'] ) && is_scalar( $context['currency'] ) ) {
				$currency = strtoupper( trim( (string) $context['currency'] ) );
			}
			$store = strtoupper( (string) get_woocommerce_currency() );
			if ( '' !== $currency && $currency !== $store ) {
				$warning = array(
					'type'    => 'warning',
					'code'    => 'price_filter_ignored',
					'content' => sprintf(
						/* translators: 1: requested currency code, 2: store currency code */
						__( 'Price filter ignored because %1$s cannot be converted to %2$s.', 'museconnect' ),
						$currency,
						$store
					),
				);
			} else {
				$apply = true;
			}
		}//end if

		return array(
			'categories'  => $categories,
			'apply_price' => $apply,
			'min'         => $min,
			'max'         => $max,
			'warning'     => $warning,
		);
	}

	/**
	 * True when the product matches any category name, or when no names were requested.
	 *
	 * @param WC_Product $product Product.
	 * @param array      $names   Category names. Empty means no category constraint.
	 */
	private function matches_categories( WC_Product $product, array $names ): bool {
		if ( ! $names ) {
			return true;
		}
		return $this->has_category_term( $product, $this->category_filter_term_ids( $names ) );
	}

	/**
	 * True when the product is assigned to any of the terms.
	 *
	 * @param WC_Product $product  Product.
	 * @param int[]      $term_ids Category term ids.
	 */
	private function has_category_term( WC_Product $product, array $term_ids ): bool {
		if ( ! $term_ids ) {
			return false;
		}
		$product_terms = get_the_terms( $product->get_id(), 'product_cat' );
		if ( ! is_array( $product_terms ) ) {
			return false;
		}
		foreach ( $product_terms as $term ) {
			if ( in_array( (int) $term->term_id, $term_ids, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True when the mapped price range overlaps the filter.
	 *
	 * @param array    $mapped Mapped product.
	 * @param int|null $min    Filter minimum, minor units.
	 * @param int|null $max    Filter maximum, minor units.
	 */
	private function range_overlaps( array $mapped, ?int $min, ?int $max ): bool {
		if ( ! isset( $mapped['price_range']['min']['amount'], $mapped['price_range']['max']['amount'] ) ) {
			return false;
		}
		$low  = (int) $mapped['price_range']['min']['amount'];
		$high = (int) $mapped['price_range']['max']['amount'];
		return $this->amounts_overlap( $low, $high, $min, $max );
	}

	/**
	 * Product range overlaps the filter when max >= min-filter and min <= max-filter.
	 *
	 * @param int      $low  Product minimum, minor units.
	 * @param int      $high Product maximum, minor units.
	 * @param int|null $min  Filter minimum, minor units.
	 * @param int|null $max  Filter maximum, minor units.
	 */
	private function amounts_overlap( int $low, int $high, ?int $min, ?int $max ): bool {
		if ( null !== $min && $high < $min ) {
			return false;
		}
		if ( null !== $max && $low > $max ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether search should drop out-of-stock products.
	 */
	private function exclude_out_of_stock(): bool {
		return (bool) Settings::get( 'catalog_exclude_out_of_stock' );
	}

	/**
	 * Transport-error payload of code and content.
	 *
	 * @param string $code    Machine code.
	 * @param string $content Human-readable explanation.
	 * @return array
	 */
	private function error( string $code, string $content ): array {
		return array(
			'error' => array(
				'code'    => $code,
				'content' => $content,
			),
		);
	}

	/**
	 * True when every whitespace-delimited token appears in title, description, or SKU.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $query   Search query.
	 */
	private function text_matches_product( WC_Product $product, string $query ): bool {
		$words = preg_split( '/\s+/u', trim( $query ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || ! $words ) {
			return false;
		}
		$haystack = mb_strtolower(
			$product->get_name() . "\n" . $product->get_description() . "\n" . $product->get_short_description() . "\n" . $product->get_sku(),
			'UTF-8'
		);
		foreach ( $words as $word ) {
			if ( false === mb_stripos( $haystack, $word, 0, 'UTF-8' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Term ids for named categories, including all descendant terms.
	 *
	 * @param array<int, string> $names Category names from the request.
	 * @return int[]
	 */
	private function category_filter_term_ids( array $names ): array {
		$all_terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		if ( ! is_array( $all_terms ) ) {
			return array();
		}

		$ids = array();
		foreach ( $all_terms as $term ) {
			$decoded = html_entity_decode( (string) $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			foreach ( $names as $name ) {
				if ( self::names_equal( $decoded, $name ) ) {
					$ids[] = (int) $term->term_id;
					$child = get_term_children( (int) $term->term_id, 'product_cat' );
					if ( is_array( $child ) ) {
						foreach ( $child as $child_id ) {
							$ids[] = (int) $child_id;
						}
					}
					break;
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * True when the product is assigned to an excluded category or any of its ancestors.
	 *
	 * @param WC_Product $product  Product.
	 * @param int[]      $excluded Excluded term ids from settings.
	 */
	private function product_in_excluded_categories( WC_Product $product, array $excluded ): bool {
		foreach ( $product->get_category_ids() as $category_id ) {
			$category_id = (int) $category_id;
			if ( in_array( $category_id, $excluded, true ) ) {
				return true;
			}
			$ancestors = get_ancestors( $category_id, 'product_cat' );
			if ( is_array( $ancestors ) && array_intersect( $ancestors, $excluded ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Case-insensitive UTF-8 string comparison.
	 *
	 * @param string $a First value.
	 * @param string $b Second value.
	 */
	private static function names_equal( string $a, string $b ): bool {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $a, 'UTF-8' ) === mb_strtolower( $b, 'UTF-8' );
		}
		return 0 === strcasecmp( $a, $b );
	}
}
