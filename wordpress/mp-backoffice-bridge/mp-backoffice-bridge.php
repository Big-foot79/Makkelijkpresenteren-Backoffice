<?php

/**
 * Plugin Name: Makkelijkpresenteren Backoffice Bridge
 * Description: Opens the Yoast SEO fields of products to the backoffice through the WooCommerce REST API (field "mp_seo").
 * Version: 1.0.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: Pro-Vision AV
 * License: GPL-2.0-or-later
 *
 * The backoffice (Laravel) reads and writes product content through /wp-json/wc/v3/products with its
 * WooCommerce API key. WooCommerce's API does not include Yoast's fields; this plugin adds them as one
 * extra field per product:
 *
 *   "mp_seo": {
 *     "title": "…",            Yoast SEO title (may contain Yoast variables such as %%sitename%%)
 *     "description": "…",      Yoast meta description
 *     "focus_keyword": "…",    Yoast focus keyphrase
 *     "noindex": false          true = hide this product from search engines
 *   }
 *
 * Only the keys sent are changed; null or "" clears a value (Yoast then uses its template).
 * Access follows the WooCommerce API key: reading needs read rights, writing needs read/write rights.
 */
defined('ABSPATH') || exit;

final class MP_Backoffice_Bridge
{
    /** Field in the API => Yoast post meta key. */
    private const SEO_META = [
        'title' => '_yoast_wpseo_title',
        'description' => '_yoast_wpseo_metadesc',
        'focus_keyword' => '_yoast_wpseo_focuskw',
    ];

    private const NOINDEX_META = '_yoast_wpseo_meta-robots-noindex';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register_fields']);
    }

    public static function register_fields(): void
    {
        register_rest_field('product', 'mp_seo', [
            'get_callback' => [self::class, 'get_seo'],
            'update_callback' => [self::class, 'update_seo'],
            'schema' => [
                'description' => 'Yoast SEO fields of the product (Makkelijkpresenteren Backoffice Bridge).',
                'type' => 'object',
                'context' => ['view', 'edit'],
                'properties' => [
                    'title' => ['type' => ['string', 'null']],
                    'description' => ['type' => ['string', 'null']],
                    'focus_keyword' => ['type' => ['string', 'null']],
                    'noindex' => ['type' => 'boolean'],
                ],
            ],
        ]);
    }

    /** @param array|WC_Product $object */
    public static function get_seo($object): array
    {
        $id = self::id($object);
        $seo = [];

        foreach (self::SEO_META as $field => $key) {
            $seo[$field] = (string) get_post_meta($id, $key, true);
        }

        // Yoast: '1' = noindex, '2' = index, '' or '0' = the default for products.
        $seo['noindex'] = get_post_meta($id, self::NOINDEX_META, true) === '1';
        $seo['yoast_active'] = defined('WPSEO_VERSION');

        return $seo;
    }

    /**
     * @param  mixed  $value  the "mp_seo" object from the request
     * @param  WC_Product|WP_Post  $object
     */
    public static function update_seo($value, $object): bool|WP_Error
    {
        if (! is_array($value)) {
            return new WP_Error('mp_seo_invalid', 'mp_seo moet een object zijn.', ['status' => 400]);
        }

        $id = self::id($object);

        if (! $id || ! current_user_can('edit_post', $id)) {
            return new WP_Error('mp_seo_forbidden', 'Geen rechten om dit product te bewerken.', ['status' => 403]);
        }

        $changed = false;

        foreach (self::SEO_META as $field => $key) {
            if (! array_key_exists($field, $value)) {
                continue;
            }

            $new = $value[$field] === null ? '' : sanitize_text_field((string) $value[$field]);

            if ((string) get_post_meta($id, $key, true) === $new) {
                continue;
            }

            $new === '' ? delete_post_meta($id, $key) : update_post_meta($id, $key, $new);
            $changed = true;
        }

        if (array_key_exists('noindex', $value)) {
            $current = get_post_meta($id, self::NOINDEX_META, true) === '1';

            if ((bool) $value['noindex'] !== $current) {
                $value['noindex'] ? update_post_meta($id, self::NOINDEX_META, '1') : delete_post_meta($id, self::NOINDEX_META);
                $changed = true;
            }
        }

        // WooCommerce writes extra API fields after it saved the product, so Yoast already built its
        // index for this product with the old values. Save the post once more so Yoast picks them up.
        if ($changed) {
            clean_post_cache($id);
            wp_update_post(['ID' => $id]);
        }

        return true;
    }

    /** @param array|WC_Product|WP_Post $object */
    private static function id($object): int
    {
        return match (true) {
            $object instanceof WC_Product => $object->get_id(),
            $object instanceof WP_Post => $object->ID,
            is_array($object) => (int) ($object['id'] ?? 0),
            default => 0,
        };
    }
}

MP_Backoffice_Bridge::boot();
