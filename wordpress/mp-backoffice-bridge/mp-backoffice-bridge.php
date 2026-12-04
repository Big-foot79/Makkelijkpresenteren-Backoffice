<?php

/**
 * Plugin Name: Makkelijkpresenteren Backoffice Bridge
 * Description: Opens the Yoast SEO fields of products to the backoffice (WooCommerce REST API field "mp_seo") and shows the backoffice's availability on the product page.
 * Version: 1.5.0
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
 *
 * Availability: the backoffice writes _mp_stock_status, _mp_stock_label and _mp_stock_next_date to each
 * product. Under WooCommerce > Settings > Products > Inventory, "Beschikbaarheid uit de backoffice" shows
 * that text on the product page, under the price ("Op nalevering, verwacht 10 december"). For themes with
 * their own product template there is the shortcode [mp_beschikbaarheid].
 *
 * Lifecycle (always on): a product the backoffice archived (_mp_archived) redirects with a 301 to
 * _mp_redirect_url (the successor), or else to its product category. A phased-out product with a
 * successor (_mp_successor_url) shows a link to it under the availability.
 *
 * Ons advies (1.4.0): the backoffice writes _mp_advice, a JSON list of {heading, body, author, role}:
 * advice written by a person, not by AI. Under WooCommerce > Settings > Products > Inventory,
 * "Ons advies tonen" places it under the product summary or as a product tab; or use the shortcode
 * [mp_advies]. Markup: section.mp-advice > h2.mp-advice__heading, div.mp-advice__body, p.mp-advice__author.
 *
 * Offertes (1.5.0): the backoffice puts a quote in the shop as one coupon (meta _mp_quote_token and _mp_quote).
 * The customer opens /?mp_offerte=<token>, sees the quote and "Offerte accepteren" fills the cart and applies
 * the coupon. When the backoffice sets _mp_quote_send, the quote mail goes out with WooCommerce's own mailer.
 * Markup: div.mp-quote, table.mp-quote__lines, form.mp-quote__accept.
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

    private const OPTION = 'mp_bridge_show_availability';

    private const ADVICE_OPTION = 'mp_bridge_show_advice';

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'register_fields']);
        add_action('template_redirect', [self::class, 'redirect_archived']);

        // Offertes.
        add_action('template_redirect', [self::class, 'quote_page'], 5);
        add_action('woocommerce_rest_insert_shop_coupon_object', [self::class, 'quote_mail'], 10, 1);

        // Availability on the product page.
        add_filter('woocommerce_inventory_settings', [self::class, 'settings']);
        add_shortcode('mp_beschikbaarheid', fn () => self::availability_html(wc_get_product(get_the_ID())));

        // Ons advies.
        add_shortcode('mp_advies', fn () => self::advice_html(wc_get_product(get_the_ID())));

        match (get_option(self::ADVICE_OPTION, 'no')) {
            'summary' => add_action('woocommerce_after_single_product_summary', [self::class, 'print_advice'], 5),
            'tab' => add_filter('woocommerce_product_tabs', [self::class, 'advice_tab']),
            default => null,
        };

        if (get_option(self::OPTION, 'no') === 'yes') {
            add_action('woocommerce_single_product_summary', [self::class, 'print_availability'], 15);
            add_filter('woocommerce_get_stock_html', [self::class, 'replace_stock_html'], 10, 2);
            // Themes that print their own stock text usually ask WooCommerce for it; answer with ours.
            add_filter('woocommerce_get_availability_text', [self::class, 'availability_text'], 20, 2);
            add_filter('woocommerce_get_availability_class', [self::class, 'availability_class'], 20, 2);
        }
    }

    /** An archived product: 301 to the successor or the category, so links and search engines follow. */
    public static function redirect_archived(): void
    {
        if (! is_singular('product')) {
            return;
        }

        $id = get_queried_object_id();

        if (get_post_meta($id, '_mp_archived', true) !== '1') {
            return;
        }

        $target = (string) get_post_meta($id, '_mp_redirect_url', true);

        if ($target === '') {
            $terms = get_the_terms($id, 'product_cat');
            $link = is_array($terms) && $terms !== [] ? get_term_link($terms[0]) : null;
            $target = is_string($link) ? $link : (function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : home_url('/'));
        }

        wp_safe_redirect($target, 301, 'Makkelijkpresenteren Backoffice');
        exit;
    }

    /** WooCommerce > Settings > Products > Inventory: one switch. */
    public static function settings(array $settings): array
    {
        $field = [
            'title' => 'Beschikbaarheid uit de backoffice',
            'desc' => 'Toon op de productpagina onder de prijs de beschikbaarheid uit de backoffice (bijv. "Ruim op voorraad", "Op nalevering, verwacht 10 december") in plaats van de standaard voorraadtekst.',
            'id' => self::OPTION,
            'type' => 'checkbox',
            'default' => 'no',
        ];

        $advice = [
            'title' => 'Ons advies tonen',
            'desc' => 'Het advies uit de backoffice ("Ons advies voor …", met naam). Of zet de shortcode [mp_advies] zelf in het producttemplate.',
            'id' => self::ADVICE_OPTION,
            'type' => 'select',
            'default' => 'no',
            'options' => ['no' => 'Niet automatisch (shortcode)', 'summary' => 'Onder de productsamenvatting', 'tab' => 'Als tabblad "Ons advies"'],
        ];

        // Before the closing "sectionend" of the inventory section.
        $end = array_key_last($settings);
        array_splice($settings, $end, 0, [$field, $advice]);

        return $settings;
    }

    /** @return list<array{heading: string, body: string, author: ?string, role: ?string}> */
    private static function advices($product): array
    {
        if (! $product instanceof WC_Product) {
            return [];
        }

        $list = json_decode((string) $product->get_meta('_mp_advice'), true);

        return is_array($list) ? array_values(array_filter($list, fn ($a) => is_array($a) && ! empty($a['body']))) : [];
    }

    public static function advice_html($product, bool $withHeading = true): string
    {
        $html = '';

        foreach (self::advices($product) as $advice) {
            $by = implode(', ', array_filter([$advice['author'] ?? '', $advice['role'] ?? '']));
            $html .= '<section class="mp-advice">'
                .($withHeading ? '<h2 class="mp-advice__heading">'.esc_html($advice['heading'] ?? 'Ons advies').'</h2>' : '')
                .'<div class="mp-advice__body">'.wp_kses($advice['body'], ['p' => [], 'br' => [], 'strong' => [], 'em' => [], 'ul' => [], 'ol' => [], 'li' => []]).'</div>'
                .($by !== '' ? '<p class="mp-advice__author">— '.esc_html($by).'</p>' : '')
                .'</section>';
        }

        return $html;
    }

    public static function print_advice(): void
    {
        global $product;

        echo self::advice_html($product); // escaped inside
    }

    public static function advice_tab(array $tabs): array
    {
        global $product;

        if (self::advices($product) !== []) {
            $tabs['mp_advice'] = [
                'title' => 'Ons advies',
                'priority' => 15,
                'callback' => fn () => print (self::advice_html($GLOBALS['product'])),
            ];
        }

        return $tabs;
    }

    public static function print_availability(): void
    {
        global $product;

        echo self::availability_html($product); // escaped inside
    }

    public static function availability_text(string $text, $product): string
    {
        return $product instanceof WC_Product && self::label($product) !== '' ? self::full_label($product) : $text;
    }

    public static function availability_class(string $class, $product): string
    {
        return $product instanceof WC_Product && self::label($product) !== ''
            ? trim($class.' mp-availability mp-availability--'.sanitize_html_class((string) $product->get_meta('_mp_stock_status')))
            : $class;
    }

    /** Our text replaces WooCommerce's own stock line ("Beschikbaar via nabestelling"), so it is not shown twice. */
    public static function replace_stock_html(string $html, $product): string
    {
        return $product instanceof WC_Product && self::label($product) !== '' ? '' : $html;
    }

    public static function availability_html($product): string
    {
        if (! $product instanceof WC_Product) {
            return '';
        }

        if (self::label($product) === '') {
            return '';
        }

        $label = self::full_label($product);
        $status = sanitize_html_class((string) $product->get_meta('_mp_stock_status'));

        $colors = ['ample' => '#1a7f37', 'limited' => '#b35900', 'available' => '#1a7f37', 'backorder' => '#9a6700', 'discontinued' => '#6e7781'];
        $successor = (string) $product->get_meta('_mp_successor_url');

        return sprintf(
            '<p class="mp-availability mp-availability--%1$s" style="font-weight:600;margin:.5em 0;color:%2$s">%3$s%4$s</p>',
            esc_attr($status),
            esc_attr($colors[$status] ?? 'inherit'),
            esc_html($label),
            $successor !== '' ? ' &middot; <a href="'.esc_url($successor).'">Bekijk de opvolger</a>' : '',
        );
    }

    /** The label plus the expected date for a backorder ("Op nalevering, verwacht 10 december"). */
    private static function full_label(WC_Product $product): string
    {
        $label = self::label($product);
        $date = (string) $product->get_meta('_mp_stock_next_date');
        $timestamp = $date !== '' ? strtotime($date.' 12:00:00') : false;

        if ($product->get_meta('_mp_stock_status') === 'backorder' && $timestamp && $timestamp > time()) {
            $label .= ', verwacht '.wp_date('j F', $timestamp);
        }

        return $label;
    }

    private static function label(WC_Product $product): string
    {
        return trim((string) $product->get_meta('_mp_stock_label'));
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

    /** The coupon of a quote, by the secret token in the link. */
    private static function quote_coupon(string $token): ?WC_Coupon
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }

        $ids = get_posts([
            'post_type' => 'shop_coupon',
            'post_status' => 'publish',
            'numberposts' => 1,
            'fields' => 'ids',
            'meta_key' => '_mp_quote_token',
            'meta_value' => $token,
        ]);

        return $ids ? new WC_Coupon($ids[0]) : null;
    }

    private static function quote_data(WC_Coupon $coupon): array
    {
        $data = json_decode((string) $coupon->get_meta('_mp_quote'), true);

        return is_array($data) ? $data : [];
    }

    private static function quote_valid(WC_Coupon $coupon, array $quote): bool
    {
        $expires = $coupon->get_date_expires();

        return ! in_array($quote['status'] ?? '', ['cancelled', 'ordered', 'expired'], true)
            && (! $expires || $expires->getTimestamp() >= time())
            && $coupon->get_usage_count() < max(1, (int) $coupon->get_usage_limit());
    }

    private static function money(float $amount): string
    {
        return wp_strip_all_tags(wc_price($amount));
    }

    /** The quote as HTML: lines, totals, validity. Used on the page and in the mail. */
    private static function quote_table(array $quote): string
    {
        $rows = '';

        foreach ($quote['lines'] ?? [] as $line) {
            $rows .= '<tr>'
                .'<td>'.esc_html($line['name'] ?? '').(! empty($line['sku']) ? '<br><small>'.esc_html($line['sku']).'</small>' : '').'</td>'
                .'<td style="text-align:right">'.(int) ($line['quantity'] ?? 0).'</td>'
                .'<td style="text-align:right">'.esc_html(self::money((float) ($line['quote_price'] ?? 0))).'</td>'
                .'<td style="text-align:right">'.esc_html(self::money((float) ($line['quote_price'] ?? 0) * (int) ($line['quantity'] ?? 0))).'</td>'
                .'</tr>';
        }

        return '<table class="mp-quote__lines" style="width:100%;border-collapse:collapse" cellpadding="6">'
            .'<thead><tr><th style="text-align:left">Product</th><th style="text-align:right">Aantal</th><th style="text-align:right">Prijs p.st.</th><th style="text-align:right">Totaal</th></tr></thead>'
            .'<tbody>'.$rows.'</tbody>'
            .'<tfoot><tr><th colspan="3" style="text-align:right">Totaal excl. btw</th><th style="text-align:right">'.esc_html(self::money((float) ($quote['quote_total'] ?? 0))).'</th></tr></tfoot>'
            .'</table>'
            .'<p><small>Geldig tot '.esc_html(date_i18n('j F Y', strtotime((string) ($quote['valid_until'] ?? 'now')))).'. Prijzen exclusief btw en verzendkosten.</small></p>';
    }

    /** /?mp_offerte=<token>: show the quote; POST "accepteren" fills the cart and applies the coupon. */
    public static function quote_page(): void
    {
        if (! isset($_GET['mp_offerte']) || ! function_exists('WC')) {
            return;
        }

        $token = sanitize_text_field(wp_unslash($_GET['mp_offerte']));
        $coupon = self::quote_coupon($token);
        $quote = $coupon ? self::quote_data($coupon) : [];

        if (! $coupon || ! $quote) {
            status_header(404);
            nocache_headers();
            self::quote_render('<p>Deze offerte bestaat niet (meer). Neem gerust contact met ons op.</p>');
        }

        $valid = self::quote_valid($coupon, $quote);

        if ($valid && isset($_POST['mp_quote_accept']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'mp_quote_accept_'.$token)) {
            WC()->cart->empty_cart();

            foreach ($quote['lines'] ?? [] as $line) {
                WC()->cart->add_to_cart((int) $line['product_id'], max(1, (int) $line['quantity']));
            }

            WC()->cart->apply_coupon($coupon->get_code());
            wc_add_notice('De producten uit offerte '.($quote['number'] ?? '').' staan in je winkelwagen, met de offertekorting. Gebruik bij het afrekenen het e-mailadres waarop je de offerte ontving.', 'success');
            wp_safe_redirect(wc_get_cart_url());
            exit;
        }

        $html = '<div class="mp-quote">'
            .'<h1>Offerte '.esc_html($quote['number'] ?? '').'</h1>'
            .(! empty($quote['company']) ? '<p>Voor '.esc_html($quote['company']).(! empty($quote['contact_name']) ? ', t.a.v. '.esc_html($quote['contact_name']) : '').'</p>' : '')
            .(! empty($quote['message']) ? '<div class="mp-quote__message">'.wpautop(esc_html($quote['message'])).'</div>' : '')
            .self::quote_table($quote);

        $html .= $valid
            ? '<form method="post" class="mp-quote__accept">'.wp_nonce_field('mp_quote_accept_'.$token, '_wpnonce', true, false)
                .'<button type="submit" name="mp_quote_accept" value="1" class="button alt">Offerte accepteren</button>'
                .'<p><small>De producten komen in je winkelwagen met de offertekorting. Daarna reken je af zoals altijd.</small></p></form>'
            : '<p class="mp-quote__expired"><strong>Deze offerte is niet meer geldig.</strong> Neem contact met ons op voor een nieuwe offerte.</p>';

        nocache_headers();
        self::quote_render($html.'</div>');
    }

    private static function quote_render(string $html): void
    {
        // The page is personal: never in search engines.
        add_filter('wp_robots', fn ($robots) => ['noindex' => true, 'nofollow' => true] + $robots);
        add_filter('pre_get_document_title', fn () => 'Offerte');

        get_header();
        echo '<main class="site-main"><div class="woocommerce" style="max-width:960px;margin:2rem auto;padding:0 1rem">'.$html.'</div></main>';
        get_footer();
        exit;
    }

    /** After the backoffice saved the coupon over the REST API: send the quote mail when it asked for one. */
    public static function quote_mail($coupon): void
    {
        if (! $coupon instanceof WC_Coupon) {
            return;
        }

        $send = (string) $coupon->get_meta('_mp_quote_send');

        if ($send === '' || $send === (string) $coupon->get_meta('_mp_quote_sent')) {
            return;
        }

        $quote = self::quote_data($coupon);
        $to = $coupon->get_email_restrictions()[0] ?? '';
        $token = (string) $coupon->get_meta('_mp_quote_token');

        if (! $quote || ! is_email($to) || $token === '') {
            return;
        }

        $url = add_query_arg('mp_offerte', $token, home_url('/'));
        $mailer = WC()->mailer();
        $heading = 'Offerte '.($quote['number'] ?? '');
        $body = '<p>Beste '.esc_html($quote['contact_name'] ?? ($quote['company'] ?? '')).',</p>'
            .(! empty($quote['message']) ? wpautop(esc_html($quote['message'])) : '<p>Hierbij ontvang je onze offerte.</p>')
            .self::quote_table($quote)
            .'<p><a href="'.esc_url($url).'" style="display:inline-block;padding:10px 18px;background:#333;color:#fff;text-decoration:none;border-radius:4px">Offerte bekijken en accepteren</a></p>'
            .'<p>Met de knop komen de producten in je winkelwagen, met de offertekorting. Afrekenen gaat zoals altijd, met dit e-mailadres.</p>';

        $mailer->send($to, $heading.' van '.wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $mailer->wrap_message($heading, $body), ['Content-Type: text/html; charset=UTF-8']);

        $coupon->update_meta_data('_mp_quote_sent', $send);
        $coupon->save_meta_data();
    }
}

MP_Backoffice_Bridge::boot();
