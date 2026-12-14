<?php
/**
 * Lecteur de données WooCommerce pour l'enrichissement Markdown et YAML de GEOBridge.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_WooCommerce_Reader {

	/**
	 * Vérifie si WooCommerce est actif et si le post est un produit valide.
	 *
	 * @param int|WP_Post $post
	 * @return WC_Product|false
	 */
	public static function get_product( $post ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$post_obj = get_post( $post );
		if ( ! $post_obj || 'product' !== $post_obj->post_type ) {
			return false;
		}

		$product = wc_get_product( $post_obj->ID );
		return ( $product instanceof WC_Product ) ? $product : false;
	}

	/**
	 * Extrait toutes les métadonnées structurées d'un produit WooCommerce.
	 *
	 * @param int|WP_Post $post
	 * @return array
	 */
	public static function get_product_data( $post ) {
		$product = self::get_product( $post );
		if ( ! $product ) {
			return array();
		}

		$product_id = $product->get_id();
		$currency   = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';

		// Prix (gestion simple et variable)
		$price         = $product->get_price();
		$regular_price = $product->get_regular_price();
		$sale_price    = $product->get_sale_price();
		$price_display = self::format_price_display( $product, $currency );

		// Stock
		$stock_status   = $product->get_stock_status(); // instock, outofstock, onbackorder
		$manage_stock   = $product->managing_stock();
		$stock_quantity = $manage_stock ? $product->get_stock_quantity() : null;
		$in_stock       = $product->is_in_stock();

		// Taxonomies (marques, catégories, étiquettes)
		$brands     = self::get_product_brands( $product_id );
		$categories = self::get_taxonomy_names( $product_id, 'product_cat', array( 'uncategorized', 'non-classe' ) );
		$tags       = self::get_taxonomy_names( $product_id, 'product_tag' );

		// Attributs visibles ou utilisés pour variations
		$attributes = self::get_product_attributes_data( $product );

		// Images
		$image_id  = $product->get_image_id();
		$image_url = $image_id ? wp_get_attachment_url( $image_id ) : '';
		$image_alt = $image_id ? trim( (string) get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ) : '';
		if ( '' === $image_alt ) {
			$image_alt = $product->get_name();
		}

		$gallery_urls = array();
		$gallery_ids  = $product->get_gallery_image_ids();
		if ( ! empty( $gallery_ids ) ) {
			foreach ( $gallery_ids as $gid ) {
				$gurl = wp_get_attachment_url( $gid );
				if ( $gurl && $gurl !== $image_url ) {
					$gallery_urls[] = $gurl;
				}
			}
		}

		// Avis
		$review_count   = (int) $product->get_review_count();
		$average_rating = $review_count > 0 ? (float) $product->get_average_rating() : 0.0;

		return array(
			'product_type'      => $product->get_type(),
			'sku'               => (string) $product->get_sku(),
			'currency'          => $currency,
			'price'             => '' !== $price ? (float) $price : null,
			'regular_price'     => '' !== $regular_price ? (float) $regular_price : null,
			'sale_price'        => '' !== $sale_price ? (float) $sale_price : null,
			'on_sale'           => $product->is_on_sale(),
			'price_display'     => $price_display,
			'stock_status'      => $stock_status,
			'in_stock'          => $in_stock,
			'stock_quantity'    => $stock_quantity,
			'brands'            => $brands,
			'categories'        => $categories,
			'tags'              => $tags,
			'attributes'        => $attributes,
			'image'             => $image_url ? $image_url : '',
			'image_alt'         => $image_alt,
			'gallery_images'    => $gallery_urls,
			'short_description' => (string) $product->get_short_description(),
			'review_count'      => $review_count,
			'average_rating'    => $average_rating,
		);
	}

	/**
	 * Construit les champs YAML spécifiques à WooCommerce.
	 *
	 * @param array $data Données retournées par get_product_data().
	 * @return array
	 */
	public static function get_frontmatter_fields( $data ) {
		if ( empty( $data ) ) {
			return array();
		}

		$fields = array(
			'product_type' => $data['product_type'],
			'currency'     => $data['currency'],
		);

		if ( '' !== $data['sku'] ) {
			$fields['sku'] = $data['sku'];
		}

		if ( null !== $data['price'] ) {
			$fields['price'] = $data['price'];
		} elseif ( '' !== $data['price_display'] ) {
			$fields['price'] = $data['price_display'];
		}

		if ( $data['on_sale'] && null !== $data['regular_price'] ) {
			$fields['regular_price'] = $data['regular_price'];
		}
		if ( $data['on_sale'] && null !== $data['sale_price'] ) {
			$fields['sale_price'] = $data['sale_price'];
		}

		$fields['in_stock']     = (bool) $data['in_stock'];
		$fields['stock_status'] = $data['stock_status'];

		if ( null !== $data['stock_quantity'] ) {
			$fields['stock_quantity'] = (int) $data['stock_quantity'];
		}

		if ( ! empty( $data['brands'] ) ) {
			$fields['brands'] = $data['brands'];
		}
		if ( ! empty( $data['categories'] ) ) {
			$fields['categories'] = $data['categories'];
		}
		if ( ! empty( $data['tags'] ) ) {
			$fields['tags'] = $data['tags'];
		}
		if ( '' !== $data['image'] ) {
			$fields['image'] = $data['image'];
		}
		if ( ! empty( $data['gallery_images'] ) ) {
			$fields['gallery_images'] = $data['gallery_images'];
		}
		if ( $data['review_count'] > 0 ) {
			$fields['rating']       = $data['average_rating'];
			$fields['review_count'] = $data['review_count'];
		}

		return $fields;
	}

	/**
	 * Construit le bloc Markdown détaillé d'un produit WooCommerce.
	 *
	 * @param array  $data         Données retournées par get_product_data().
	 * @param string $content_body Corps issu de post_content déjà converti.
	 * @return string
	 */
	public static function build_product_markdown_body( $data, $content_body = '' ) {
		if ( empty( $data ) ) {
			return $content_body;
		}

		$sections = array();

		// 1. Image principale en tête
		if ( '' !== $data['image'] ) {
			$sections[] = sprintf( '![%s](%s)', $data['image_alt'], $data['image'] );
		}

		// 2. Description courte (short_description)
		$short_md = '';
		if ( ! empty( trim( $data['short_description'] ) ) ) {
			$short_md = Geo_LLMS_Converter::html_to_clean_markdown( $data['short_description'] );
			if ( '' !== $short_md ) {
				$sections[] = $short_md;
			}
		}

		// 3. Description longue (post_content), si non vide et distincte
		$clean_content = trim( (string) $content_body );
		if ( '' !== $clean_content && $clean_content !== $short_md ) {
			if ( '' !== $short_md ) {
				$sections[] = "## Description\n\n" . $clean_content;
			} else {
				$sections[] = $clean_content;
			}
		}

		// 4. Fiche technique / Disponibilité / Prix / Attributs
		$details = array();

		if ( ! empty( $data['brands'] ) ) {
			$details[] = '- **Marque :** ' . implode( ', ', $data['brands'] );
		}
		if ( ! empty( $data['categories'] ) ) {
			$details[] = '- **Catégories :** ' . implode( ', ', $data['categories'] );
		}
		if ( ! empty( $data['tags'] ) ) {
			$details[] = '- **Mots-clés :** ' . implode( ', ', $data['tags'] );
		}
		if ( '' !== $data['price_display'] ) {
			$details[] = '- **Prix :** ' . $data['price_display'];
		}

		$details[] = '- **Disponibilité :** ' . self::format_stock_label( $data );

		if ( '' !== $data['sku'] ) {
			$details[] = '- **Référence (SKU) :** ' . $data['sku'];
		}

		if ( ! empty( $data['attributes'] ) ) {
			foreach ( $data['attributes'] as $attr_label => $attr_values ) {
				$details[] = sprintf( '- **%s :** %s', $attr_label, implode( ', ', $attr_values ) );
			}
		}

		if ( $data['review_count'] > 0 ) {
			$details[] = sprintf( '- **Avis clients :** %s / 5 (%d avis)', $data['average_rating'], $data['review_count'] );
		}

		if ( ! empty( $details ) ) {
			$sections[] = "## Informations produit\n\n" . implode( "\n", $details );
		}

		// 5. Galerie d'images complémentaires
		if ( ! empty( $data['gallery_images'] ) ) {
			$gallery_lines = array();
			foreach ( $data['gallery_images'] as $index => $gurl ) {
				$gallery_lines[] = sprintf( '![%s - vue %d](%s)', $data['image_alt'], $index + 2, $gurl );
			}
			$sections[] = "## Galerie\n\n" . implode( "\n", $gallery_lines );
		}

		return implode( "\n\n", $sections );
	}

	/**
	 * Résumé compact pour l'entrée llms.txt (ex: "95 EUR · En stock").
	 *
	 * @param int|WP_Post $post
	 * @return string
	 */
	public static function get_llms_summary_badge( $post ) {
		$product = self::get_product( $post );
		if ( ! $product ) {
			return '';
		}

		$currency      = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'EUR';
		$price_display = self::format_price_display( $product, $currency );
		$stock_label   = $product->is_in_stock() ? 'En stock' : 'Rupture de stock';

		if ( '' !== $price_display ) {
			return $price_display . ' · ' . $stock_label;
		}

		return $stock_label;
	}

	/**
	 * Hash des données WooCommerce pour détecter les changements de prix/stock/description courte.
	 *
	 * @param int $post_id
	 * @return string
	 */
	public static function get_product_hash( $post_id ) {
		$data = self::get_product_data( $post_id );
		if ( empty( $data ) ) {
			return '';
		}
		return md5( wp_json_encode( $data ) );
	}

	/**
	 * Formate le prix lisible (simple, promo ou variable).
	 *
	 * @param WC_Product $product
	 * @param string     $currency
	 * @return string
	 */
	private static function format_price_display( WC_Product $product, $currency ) {
		$symbol = ( 'EUR' === $currency ) ? '€' : $currency;

		if ( $product->is_type( 'variable' ) && method_exists( $product, 'get_variation_price' ) ) {
			$min = $product->get_variation_price( 'min', true );
			$max = $product->get_variation_price( 'max', true );
			if ( '' !== $min && '' !== $max ) {
				if ( (float) $min === (float) $max ) {
					return number_format( (float) $min, 2, ',', ' ' ) . ' ' . $symbol;
				}
				return sprintf(
					'%s - %s %s',
					number_format( (float) $min, 2, ',', ' ' ),
					number_format( (float) $max, 2, ',', ' ' ),
					$symbol
				);
			}
		}

		$price = $product->get_price();
		if ( '' === $price ) {
			return '';
		}

		$formatted = number_format( (float) $price, 2, ',', ' ' ) . ' ' . $symbol;
		if ( $product->is_on_sale() && '' !== $product->get_regular_price() ) {
			$regular_formatted = number_format( (float) $product->get_regular_price(), 2, ',', ' ' ) . ' ' . $symbol;
			return sprintf( '%s (au lieu de %s)', $formatted, $regular_formatted );
		}

		return $formatted;
	}

	/**
	 * Formate le statut de stock lisible.
	 *
	 * @param array $data
	 * @return string
	 */
	private static function format_stock_label( $data ) {
		if ( 'onbackorder' === $data['stock_status'] ) {
			return 'Sur commande';
		}

		if ( ! $data['in_stock'] || 'outofstock' === $data['stock_status'] ) {
			return 'Rupture de stock';
		}

		if ( null !== $data['stock_quantity'] ) {
			return sprintf( 'En stock (%d disponible%s)', $data['stock_quantity'], $data['stock_quantity'] > 1 ? 's' : '' );
		}

		return 'En stock';
	}

	/**
	 * Récupère les marques du produit (taxonomie native WooCommerce ou plugins tiers).
	 *
	 * @param int $product_id
	 * @return array
	 */
	private static function get_product_brands( $product_id ) {
		$brand_taxonomies = array( 'product_brand', 'pwb-brand', 'yith_product_brand' );
		foreach ( $brand_taxonomies as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$names = self::get_taxonomy_names( $product_id, $tax );
				if ( ! empty( $names ) ) {
					return $names;
				}
			}
		}
		return array();
	}

	/**
	 * Récupère les noms des termes d'une taxonomie pour un produit.
	 *
	 * @param int    $product_id
	 * @param string $taxonomy
	 * @param array  $exclude_slugs
	 * @return array
	 */
	private static function get_taxonomy_names( $product_id, $taxonomy, $exclude_slugs = array() ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}

		$terms = wp_get_post_terms( $product_id, $taxonomy );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			if ( ! empty( $exclude_slugs ) && in_array( $term->slug, $exclude_slugs, true ) ) {
				continue;
			}
			$names[] = html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $names;
	}

	/**
	 * Extrait les attributs du produit (libellé => liste de valeurs).
	 *
	 * @param WC_Product $product
	 * @return array
	 */
	private static function get_product_attributes_data( WC_Product $product ) {
		$attributes = $product->get_attributes();
		if ( empty( $attributes ) ) {
			return array();
		}

		$result     = array();
		$product_id = $product->get_id();

		foreach ( $attributes as $attr ) {
			if ( ! ( $attr instanceof WC_Product_Attribute ) ) {
				continue;
			}
			if ( ! $attr->get_visible() && ! $attr->get_variation() ) {
				continue;
			}

			$label  = wc_attribute_label( $attr->get_name(), $product );
			$values = array();

			if ( $attr->is_taxonomy() ) {
				$terms = wp_get_post_terms( $product_id, $attr->get_name(), array( 'fields' => 'names' ) );
				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					$values = array_map( function( $v ) {
						return html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}, $terms );
				}
			} else {
				$values = $attr->get_options();
			}

			if ( ! empty( $values ) ) {
				$result[ $label ] = $values;
			}
		}

		return $result;
	}
}
