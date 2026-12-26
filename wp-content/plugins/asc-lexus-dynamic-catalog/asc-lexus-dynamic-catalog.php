<?php
/**
 * Plugin Name: ASC Lexus Dynamic Vehicle Catalog
 * Description: Server-rendered Lexus vehicle catalogue from live WooCommerce product categories and published, catalog-visible products.
 * Version: 1.0.0
 * Author: AutoSourceChina
 * Text Domain: asc-lexus-dynamic-catalog
 * Requires Plugins: woocommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

final class ASC_Lexus_Dynamic_Catalog {
    const ROOT_ID = 175;
    const SHORTCODE = 'asc_lexus_vehicle_directory';

    public static function register() {
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'render'));
    }

    private static function root() {
        $root = get_term(self::ROOT_ID, 'product_cat');
        if ($root instanceof WP_Term && 'lexus' === $root->slug) {
            return $root;
        }
        return get_term_by('slug', 'lexus', 'product_cat');
    }

    private static function fallback($root = null) {
        $url = home_url('/product-category/vehicles/lexus/');
        if ($root instanceof WP_Term) {
            $link = get_term_link($root);
            if (!is_wp_error($link)) {
                $url = $link;
            }
        }
        return '<p>Browse the <a href="' . esc_url($url) . '">Lexus product categories</a>.</p>';
    }

    private static function natural_order($a, $b) {
        return strnatcasecmp($a->name, $b->name);
    }

    private static function product_rows($ids, $products) {
        $html = '';
        foreach ($ids as $id) {
            if (!isset($products[$id])) {
                continue;
            }
            $item = $products[$id];
            $html .= '<p><a href="' . esc_url($item['url']) . '">' .
                esc_html($item['title']) . '</a></p>';
        }
        return $html;
    }

    private static function subtree_products($id, $by_parent, $direct) {
        $set = isset($direct[$id]) ? $direct[$id] : array();
        if (isset($by_parent[$id])) {
            foreach ($by_parent[$id] as $child) {
                $set += self::subtree_products((int) $child->term_id, $by_parent, $direct);
            }
        }
        return $set;
    }

    private static function model_html($model, $by_parent, $direct, $products, $contact) {
        $id = (int) $model->term_id;
        $all = self::subtree_products($id, $by_parent, $direct);
        $own = isset($direct[$id]) ? $direct[$id] : array();
        if (isset($by_parent[$id])) {
            foreach ($by_parent[$id] as $child) {
                $own = array_diff_key($own, self::subtree_products((int) $child->term_id, $by_parent, $direct));
            }
        }
        $html = '<details class="wp-block-details" data-model-id="' . esc_attr($id) . '">';
        $html .= '<summary>' . esc_html($model->name . ' (' . count($all) . ')') . '</summary>';
        $html .= '<div class="asc-model-products">';
        $html .= self::product_rows(array_keys($own), $products);
        if (isset($by_parent[$id])) {
            foreach ($by_parent[$id] as $child) {
                $html .= self::model_html($child, $by_parent, $direct, $products, $contact);
            }
        }
        if (!$all) {
            $html .= '<p><a href="' . esc_url($contact) . '">No products currently assigned &mdash; request a quote</a></p>';
        }
        $html .= '</div></details>';
        return $html;
    }

    public static function render() {
        if (!taxonomy_exists('product_cat') || !function_exists('wc_get_product_visibility_term_ids')) {
            return self::fallback();
        }

        $root = self::root();
        if (!($root instanceof WP_Term)) {
            return self::fallback();
        }

        $root_id = (int) $root->term_id;
        $terms = get_terms(array(
            'taxonomy' => 'product_cat',
            'child_of' => $root_id,
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ));
        if (is_wp_error($terms) || !is_array($terms) || !$terms) {
            return self::fallback($root);
        }

        $by_parent = array();
        $term_ids = array($root_id);
        foreach ($terms as $term) {
            $by_parent[(int) $term->parent][] = $term;
            $term_ids[] = (int) $term->term_id;
        }
        foreach ($by_parent as &$siblings) {
            usort($siblings, array(__CLASS__, 'natural_order'));
        }
        unset($siblings);
        if (empty($by_parent[$root_id])) {
            return self::fallback($root);
        }

        // One catalogue query; use WordPress's current product/term caches only.
        $visibility = wc_get_product_visibility_term_ids();
        $excluded = array();
        if (!empty($visibility['exclude-from-catalog'])) {
            $excluded[] = (int) $visibility['exclude-from-catalog'];
        }
        if ('yes' === get_option('woocommerce_hide_out_of_stock_items') && !empty($visibility['outofstock'])) {
            $excluded[] = (int) $visibility['outofstock'];
        }
        $tax_query = array(
            array(
                'taxonomy' => 'product_cat',
                'field' => 'term_id',
                'terms' => $term_ids,
                'include_children' => false,
                'operator' => 'IN',
            ),
        );
        if ($excluded) {
            $tax_query[] = array(
                'taxonomy' => 'product_visibility',
                'field' => 'term_taxonomy_id',
                'terms' => $excluded,
                'operator' => 'NOT IN',
            );
        }
        $query = new WP_Query(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'has_password' => false,
            'posts_per_page' => -1,
            'no_found_rows' => true,
            'ignore_sticky_posts' => true,
            'orderby' => array('title' => 'ASC', 'ID' => 'ASC'),
            'update_post_term_cache' => true,
            'update_post_meta_cache' => false,
            'tax_query' => $tax_query,
        ));

        $valid = array_fill_keys($term_ids, true);
        $direct = array();
        $products = array();
        foreach ($query->posts as $post) {
            $id = (int) $post->ID;
            $assigned = get_the_terms($id, 'product_cat');
            if (!is_array($assigned)) {
                continue;
            }
            $url = get_permalink($id);
            if (!$url) {
                continue;
            }
            $products[$id] = array(
                'url' => $url,
                'title' => $post->post_title,
            );
            foreach ($assigned as $term) {
                $tid = (int) $term->term_id;
                if (isset($valid[$tid])) {
                    $direct[$tid][$id] = true;
                }
            }
        }

        $contact = home_url('/contact/');
        $html = '<div class="asc-lexus-directory" data-asc-catalog-version="1.0.0">';
        $html .= '<p>Choose a Lexus series, then expand a model to view its currently assigned products.</p>';
        $nav = array();
        foreach ($by_parent[$root_id] as $series) {
            $nav[] = '<a href="#' . esc_attr($series->slug) . '">Lexus ' . esc_html($series->name) . '</a>';
        }
        $html .= '<nav aria-label="Lexus vehicle series"><p>' . implode(' &middot; ', $nav) . '</p></nav>';
        $html .= '<p>Check the OE number and model year before ordering. If you are unsure, <a href="' .
            esc_url($contact) . '">send us your VIN and a photo of the part</a>.</p>';

        $root_only = isset($direct[$root_id]) ? $direct[$root_id] : array();
        foreach ($by_parent[$root_id] as $series) {
            $sid = (int) $series->term_id;
            $html .= '<h2 class="wp-block-heading" id="' . esc_attr($series->slug) . '">Lexus ' . esc_html($series->name) . '</h2>';
            $own = isset($direct[$sid]) ? $direct[$sid] : array();
            $root_only = array_diff_key($root_only, self::subtree_products($sid, $by_parent, $direct));
            if (!empty($by_parent[$sid])) {
                foreach ($by_parent[$sid] as $model) {
                    $own = array_diff_key($own, self::subtree_products((int) $model->term_id, $by_parent, $direct));
                    $html .= self::model_html($model, $by_parent, $direct, $products, $contact);
                }
            }
            if ($own) {
                $html .= '<details class="wp-block-details"><summary>Other Lexus ' . esc_html($series->name) .
                    ' products (' . count($own) . ')</summary>' . self::product_rows(array_keys($own), $products) . '</details>';
            } elseif (empty($by_parent[$sid])) {
                $html .= '<p><a href="' . esc_url($contact) . '">No products currently assigned &mdash; request a quote</a></p>';
            }
        }
        if ($root_only) {
            $html .= '<h2 class="wp-block-heading">Other Lexus products</h2>' . self::product_rows(array_keys($root_only), $products);
        }
        return $html . '</div>';
    }
}
add_action('init', array('ASC_Lexus_Dynamic_Catalog', 'register'));
