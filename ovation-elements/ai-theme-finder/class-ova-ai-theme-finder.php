<?php
/**
 * Ovation AI Theme Finder.
 *
 * Lets the user describe their site ("best theme for my sports website"), pulls keywords out of
 * the description and searches the Ovation Shopify store through the license manager API
 * (getCollections / getFilteredProducts). Only available while the configured theme is active.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Ova_AI_Theme_Finder
{
    /** Themes published by Ovation Themes (author name / author URI host). */
    const THEME_AUTHOR      = 'pewilliams';
    const THEME_AUTHOR_HOST = 'ovationthemes.com';
    const PAGE_SLUG         = 'ova-ai-theme-finder';
    const NONCE_ACTION      = 'ova_ai_finder_nonce';
    const PER_PAGE          = 12;
    const MAX_CANDIDATES    = 60;
    /** wordpress.org author whose free themes may be installed from this page. */
    const WPORG_AUTHOR      = 'pewilliams';

    public static function init()
    {
        add_action('admin_menu', [__CLASS__, 'register_menu'], 20);
        add_action('wp_ajax_ova_ai_finder_search', [__CLASS__, 'ajax_search']);
        add_action('wp_ajax_ova_ai_finder_activate', [__CLASS__, 'ajax_activate']);
    }

    /** True when the active theme (or its parent) is an Ovation Themes theme. */
    public static function is_theme_active()
    {
        $theme = wp_get_theme();
        while ($theme && $theme->exists()) {
            $host = (string) wp_parse_url((string) $theme->get('AuthorURI'), PHP_URL_HOST);
            if (
                strtolower((string) $theme->get('Author')) === self::THEME_AUTHOR
                || self::THEME_AUTHOR_HOST === preg_replace('/^www\./', '', strtolower($host))
            ) {
                return apply_filters('ova_ai_finder_is_ovation_theme', true, $theme);
            }
            $theme = $theme->parent();
        }
        return apply_filters('ova_ai_finder_is_ovation_theme', false, null);
    }

    public static function register_menu()
    {
        if (!self::is_theme_active()) {
            return;
        }
        $hook = add_submenu_page(
            'ovation_elements',
            __('AI Theme Finder', 'ovation-elements'),
            __('AI Theme Finder', 'ovation-elements'),
            'manage_options',
            self::PAGE_SLUG,
            [__CLASS__, 'render_page']
        );
        if ($hook) {
            self::keep_go_pro_last();
            // No admin notices (theme banners, upsells, other plugins) on this page.
            add_action('load-' . $hook, function () {
                foreach (['admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices'] as $tag) {
                    remove_all_actions($tag);
                }
            });
            add_action('admin_enqueue_scripts', function ($current) use ($hook) {
                if ($current === $hook) {
                    self::enqueue();
                }
            });
        }
    }

    /**
     * The plugin's CSS/JS (redirect.js, slider-admin.css) treats the LAST item of the
     * OT Elements submenu as the "Go Pro"/"License Key" link. Keep that item last so this
     * page doesn't get restyled or redirected.
     */
    private static function keep_go_pro_last()
    {
        global $submenu;
        if (empty($submenu['ovation_elements'])) {
            return;
        }
        $items = $submenu['ovation_elements'];
        $mine  = null;
        foreach ($items as $i => $item) {
            if (isset($item[2]) && self::PAGE_SLUG === $item[2]) {
                $mine = $item;
                unset($items[$i]);
                break;
            }
        }
        if (!$mine) {
            return;
        }
        $items = array_values($items);
        array_splice($items, count($items) - 1, 0, [$mine]);
        $submenu['ovation_elements'] = $items;
    }

    private static function enqueue()
    {
        $url = plugin_dir_url(__FILE__) . 'assets/';
        $dir = plugin_dir_path(__FILE__) . 'assets/';
        wp_enqueue_style('ova-ai-finder', $url . 'finder.css', [], filemtime($dir . 'finder.css'));
        wp_enqueue_script('ova-ai-finder', $url . 'finder.js', [], filemtime($dir . 'finder.js'), true);
        wp_localize_script('ova-ai-finder', 'ovaAiFinder', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(self::NONCE_ACTION),
        ]);
    }

    public static function render_page()
    {
        include plugin_dir_path(__FILE__) . 'views/page.php';
    }

    /* ------------------------------------------------------------------ */
    /* Search                                                             */
    /* ------------------------------------------------------------------ */

    public static function ajax_search()
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        if (!current_user_can('manage_options') || !self::is_theme_active()) {
            wp_send_json_error(['message' => __('Not allowed.', 'ovation-elements')], 403);
        }

        $query   = isset($_POST['query']) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        $filter  = isset($_POST['filter']) ? sanitize_key($_POST['filter']) : 'all';
        $page    = max(1, (int) ($_POST['page'] ?? 1));
        $session = isset($_POST['session']) ? sanitize_key($_POST['session']) : '';
        $filter  = in_array($filter, ['all', 'free', 'premium'], true) ? $filter : 'all';

        $data = $session ? get_transient('ova_aif_s_' . $session) : false;
        if (!$data) {
            if (strlen($query) < 3) {
                wp_send_json_error(['message' => __('Tell us a little about your website first.', 'ovation-elements')]);
            }
            $data = self::run_search($query);
            if (is_wp_error($data)) {
                wp_send_json_error(['message' => $data->get_error_message()]);
            }
            $session = wp_generate_password(12, false, false);
            set_transient('ova_aif_s_' . $session, $data, 30 * MINUTE_IN_SECONDS);
        }

        $list = array_values(array_filter($data['themes'], function ($t) use ($filter) {
            return $filter === 'all' || $t['type'] === $filter;
        }));
        $slice = array_slice($list, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $slice = array_map([__CLASS__, 'decorate_free_theme'], $slice);

        wp_send_json_success([
            'session'    => strtolower($session),
            'understood' => $data['understood'],
            'themes'     => $slice,
            'total'      => count($list),
            'has_more'   => count($list) > $page * self::PER_PAGE,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Free themes: install from wordpress.org + activate                 */
    /* ------------------------------------------------------------------ */

    /** slug => name of every theme the Ovation author has on wordpress.org (cached). */
    private static function wporg_themes()
    {
        $cached = get_transient('ova_aif_wporg');
        if (is_array($cached)) {
            return $cached;
        }
        $list = [];
        for ($page = 1; $page <= 5; $page++) {
            $res = wp_remote_get(add_query_arg([
                'action'                => 'query_themes',
                'request[author]'       => self::WPORG_AUTHOR,
                'request[per_page]'     => 100,
                'request[page]'         => $page,
                'request[fields][description]' => 0,
            ], 'https://api.wordpress.org/themes/info/1.2/'), ['timeout' => 20]);
            if (is_wp_error($res) || 200 !== wp_remote_retrieve_response_code($res)) {
                break;
            }
            $json = json_decode(wp_remote_retrieve_body($res), true);
            if (empty($json['themes'])) {
                break;
            }
            foreach ($json['themes'] as $t) {
                $list[$t['slug']] = $t['name'];
            }
            if ($page >= (int) ($json['info']['pages'] ?? 1)) {
                break;
            }
        }
        if ($list) {
            set_transient('ova_aif_wporg', $list, 12 * HOUR_IN_SECONDS);
        }
        return $list;
    }

    /** Finds the wordpress.org slug for a free store product, or '' if it isn't on wordpress.org. */
    private static function find_wporg_slug(array $theme)
    {
        $themes     = self::wporg_themes();
        $candidates = [];
        if (!empty($theme['demo_url'])) {
            $path         = trim((string) wp_parse_url($theme['demo_url'], PHP_URL_PATH), '/');
            $candidates[] = basename($path);
        }
        $candidates[] = preg_replace(['/^free-/', '/-wordpress-theme$/'], '', $theme['id']);
        $candidates[] = sanitize_title(preg_replace('/^Free\s+/i', '', $theme['name']));
        foreach ($candidates as $c) {
            foreach ([$c, preg_replace('/-(pro|lite)$/', '', $c)] as $slug) {
                if ($slug && isset($themes[$slug])) {
                    return $slug;
                }
            }
        }
        return '';
    }

    /** Adds wporg_slug + installed/active state to a free theme card. */
    private static function decorate_free_theme(array $t)
    {
        if ('free' !== $t['type']) {
            return $t;
        }
        $slug = self::find_wporg_slug($t);
        if ($slug) {
            $t['wporg_slug'] = $slug;
            $t['installed']  = wp_get_theme($slug)->exists();
            $t['active']     = get_stylesheet() === $slug;
        }
        return $t;
    }

    public static function ajax_activate()
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        if (!current_user_can('switch_themes') || !self::is_theme_active()) {
            wp_send_json_error(['message' => __('You are not allowed to switch themes.', 'ovation-elements')], 403);
        }
        $slug = isset($_POST['slug']) ? sanitize_key($_POST['slug']) : '';
        // Only themes published by the Ovation author on wordpress.org can be installed here.
        if (!$slug || !isset(self::wporg_themes()[$slug])) {
            wp_send_json_error(['message' => __('This theme is not available for one-click install.', 'ovation-elements')]);
        }

        if (!wp_get_theme($slug)->exists()) {
            if (!current_user_can('install_themes')) {
                wp_send_json_error(['message' => __('You are not allowed to install themes.', 'ovation-elements')], 403);
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/theme.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

            $api = themes_api('theme_information', ['slug' => $slug, 'fields' => ['sections' => false]]);
            if (is_wp_error($api)) {
                wp_send_json_error(['message' => $api->get_error_message()]);
            }
            $skin     = new WP_Ajax_Upgrader_Skin();
            $upgrader = new Theme_Upgrader($skin);
            $result   = $upgrader->install($api->download_link);
            if (is_wp_error($result)) {
                wp_send_json_error(['message' => $result->get_error_message()]);
            }
            if (is_wp_error($skin->result)) {
                wp_send_json_error(['message' => $skin->result->get_error_message()]);
            }
            if ($skin->get_errors()->has_errors()) {
                wp_send_json_error(['message' => $skin->get_error_messages()]);
            }
            if (!$result) {
                wp_send_json_error(['message' => __('The theme could not be installed. Check file permissions.', 'ovation-elements')]);
            }
            wp_clean_themes_cache();
        }

        $theme = wp_get_theme($slug);
        if (!$theme->exists() || $theme->errors()) {
            wp_send_json_error(['message' => __('The theme was installed but is not valid.', 'ovation-elements')]);
        }
        switch_theme($slug);

        wp_send_json_success([
            'name'         => $theme->get('Name'),
            'redirect_url' => self::theme_detail_url($slug),
        ]);
    }

    /**
     * Each Ovation theme registers its own detail page at Appearance > {slug}-pro
     * (the page the theme itself sends users to after activation). Only link to it if the
     * installed theme really registers it, otherwise fall back to Appearance > Themes.
     */
    private static function theme_detail_url($slug)
    {
        $page = $slug . '-pro';
        $dir  = trailingslashit(get_theme_root($slug)) . $slug . '/inc';
        if (is_dir($dir)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ('php' === strtolower($file->getExtension()) && $file->getSize() < 400000
                    && false !== strpos((string) file_get_contents($file->getPathname()), "'" . $page . "'")) {
                    return admin_url('themes.php?page=' . $page);
                }
            }
        }
        return admin_url('themes.php');
    }

    private static function run_search($query)
    {
        $keywords = self::extract_keywords($query);

        // Preferred: the license manager's own searchThemes endpoint (tags + title + collections, ranked server-side).
        $server = self::search_via_api($keywords);
        if ($server) {
            return $server;
        }
        return self::run_search_legacy($keywords);
    }

    /** Returns the search result in the internal format, or null if the endpoint isn't available yet. */
    private static function search_via_api(array $keywords)
    {
        $key    = 'ova_aif_st_' . md5(implode(',', $keywords));
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }
        $data = self::api('searchThemes', [
            'keywords' => array_slice($keywords, 0, 8),
            'type'     => 'all',
            'page'     => 1,
            'perPage'  => self::MAX_CANDIDATES,
        ]);
        if (is_wp_error($data) || !isset($data['themes']) || !is_array($data['themes'])) {
            return null;
        }
        $themes = [];
        foreach ($data['themes'] as $t) {
            $price    = isset($t['price']) ? (float) $t['price'] : 0;
            $themes[] = [
                'id'          => (string) $t['id'],
                'name'        => (string) $t['name'],
                'type'        => 'premium' === ($t['type'] ?? '') ? 'premium' : 'free',
                'price'       => $price > 0 ? '$' . rtrim(rtrim(number_format($price, 2), '0'), '.') : '',
                'image'       => (string) ($t['image'] ?? ''),
                'demo_url'    => (string) ($t['demo_url'] ?? ''),
                'product_url' => (string) ($t['product_url'] ?? ''),
                'match'       => isset($t['match']) ? (int) $t['match'] : null,
            ];
        }
        $result = [
            'understood' => [
                'keywords'    => array_values($keywords),
                'collections' => isset($data['matchedCollections']) ? array_values((array) $data['matchedCollections']) : [],
            ],
            'themes'     => $themes,
        ];
        set_transient($key, $result, HOUR_IN_SECONDS);
        return $result;
    }

    /** Fallback using only getCollections / getFilteredProducts. */
    private static function run_search_legacy(array $keywords)
    {
        $collections = self::get_collections();
        if (is_wp_error($collections)) {
            return $collections;
        }

        // Collections whose title/handle matches a keyword (e.g. "sports", "gym" -> Fitness).
        $matched_cols = [];
        foreach ($collections as $col) {
            if (in_array($col['handle'], ['all-themes', 'premium', 'responsive', 'best', 'bundle', 'sale', 'others', 'free-wordpress-themes'], true)) {
                continue;
            }
            $words = self::tokens($col['title'] . ' ' . str_replace('-', ' ', $col['handle']));
            if (array_intersect($keywords, $words)) {
                $matched_cols[$col['handle']] = $col['title'];
            }
        }

        $candidates = []; // handle => theme
        $add = function ($products, $score) use (&$candidates) {
            foreach ($products as $p) {
                $n = isset($p['node']) ? $p['node'] : $p;
                if (empty($n['handle']) || false !== strpos($n['handle'], 'bundle')) {
                    continue;
                }
                $price = isset($n['variants']['edges'][0]['node']['price']) ? (float) $n['variants']['edges'][0]['node']['price'] : 0;
                $key   = $n['handle'];
                if (!isset($candidates[$key])) {
                    $candidates[$key] = [
                        'id'          => $key,
                        'name'        => preg_replace('/\s+WordPress Theme$/i', '', $n['title']),
                        'title'       => $n['title'],
                        'type'        => $price > 0 ? 'premium' : 'free',
                        'price'       => $price > 0 ? '$' . rtrim(rtrim(number_format($price, 2), '0'), '.') : '',
                        'image'       => isset($n['images']['edges'][0]['node']['src']) ? $n['images']['edges'][0]['node']['src'] : '',
                        'demo_url'    => isset($n['metafield']['value']) ? $n['metafield']['value'] : '',
                        'product_url' => isset($n['onlineStoreUrl']) ? $n['onlineStoreUrl'] : '',
                        'score'       => 0,
                    ];
                }
                $candidates[$key]['score'] += $score;
            }
        };

        foreach (array_slice($keywords, 0, 5) as $kw) {
            $add(self::fetch_products('', $kw), 10);
        }
        foreach (array_slice(array_keys($matched_cols), 0, 4) as $handle) {
            $add(self::fetch_products($handle, ''), 6);
        }

        // Extra boost for every keyword that appears in the theme title.
        foreach ($candidates as &$c) {
            $title_words = self::tokens($c['title']);
            $c['score'] += 5 * count(array_intersect($keywords, $title_words));
        }
        unset($c);

        uasort($candidates, function ($a, $b) {
            return $b['score'] <=> $a['score'] ?: strcmp($a['name'], $b['name']);
        });
        $themes = array_slice(array_values($candidates), 0, self::MAX_CANDIDATES);

        $top = $themes ? $themes[0]['score'] : 0;
        foreach ($themes as &$t) {
            $t['match'] = $top ? min(99, max(40, (int) round(40 + 59 * ($t['score'] / $top)))) : null;
            unset($t['score'], $t['title']);
        }
        unset($t);

        return [
            'understood' => [
                'keywords'    => array_values($keywords),
                'collections' => array_values($matched_cols),
            ],
            'themes'     => $themes,
        ];
    }

    private static function extract_keywords($query)
    {
        $stop = array_flip(explode(' ', 'a an the i me my we our us you your is are am be to for of in on at and or with best good great top theme themes wordpress website websites site sites web page pages want need looking look find show build make create run have has that this it its like some any new real professional'));
        $syn  = [
            'gym' => ['fitness', 'gym'], 'yoga' => ['fitness', 'yoga'], 'workout' => ['fitness'], 'trainer' => ['fitness', 'coach'],
            'sport' => ['sports'], 'sports' => ['sports'], 'football' => ['sports'], 'cricket' => ['sports'], 'soccer' => ['sports'],
            'cafe' => ['restaurant', 'food'], 'food' => ['food', 'restaurant'], 'bakery' => ['bakery', 'food'],
            'shop' => ['ecommerce', 'fashion'], 'store' => ['ecommerce'], 'clothing' => ['fashion'], 'ecommerce' => ['ecommerce'],
            'doctor' => ['medical'], 'clinic' => ['medical'], 'hospital' => ['medical'], 'health' => ['medical'], 'dental' => ['dentist'],
            'law' => ['lawyer'], 'attorney' => ['lawyer'], 'legal' => ['lawyer'],
            'ngo' => ['ngo', 'charity'], 'charity' => ['ngo', 'charity'], 'donation' => ['ngo', 'fund'],
            'car' => ['cars', 'automotive'], 'auto' => ['automotive'], 'garage' => ['automotive'], 'wash' => ['car', 'wash'],
            'school' => ['education'], 'course' => ['education'], 'coaching' => ['coach', 'education'],
            'property' => ['real', 'estate'], 'hotel' => ['travel', 'tours'], 'tour' => ['travel', 'tours'],
            'salon' => ['spa', 'beauty'], 'barber' => ['salon', 'beauty'], 'blog' => ['blog'], 'blogger' => ['blog'],
            'solar' => ['energy', 'solar'], 'portfolio' => ['personal'], 'agency' => ['business', 'marketing'],
        ];

        $out = [];
        foreach (self::tokens($query) as $w) {
            if (isset($stop[$w]) || strlen($w) < 3) {
                continue;
            }
            foreach (isset($syn[$w]) ? $syn[$w] : [$w] as $k) {
                $out[$k] = $k;
            }
            $out[$w] = $w;
        }
        // Original words first so the user's own wording ranks highest.
        return array_values($out);
    }

    /** Lower-case alphanumeric words, with a naive plural fold (sports -> sports + sport). */
    private static function tokens($text)
    {
        preg_match_all('/[a-z0-9]+/', strtolower($text), $m);
        $words = [];
        foreach ($m[0] as $w) {
            $words[] = $w;
            if (strlen($w) > 3 && substr($w, -1) === 's' && substr($w, -2) !== 'ss') {
                $words[] = substr($w, 0, -1);
            }
        }
        return array_values(array_unique($words));
    }

    /* ------------------------------------------------------------------ */
    /* License manager (Shopify) API                                      */
    /* ------------------------------------------------------------------ */

    private static function api($endpoint, array $body)
    {
        $res = wp_remote_post(OVA_ELEMS_LICENSE_ENDPOINT . $endpoint, [
            'timeout' => 20,
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($body),
        ]);
        if (is_wp_error($res)) {
            return $res;
        }
        if (200 !== wp_remote_retrieve_response_code($res)) {
            return new WP_Error('ova_aif_http', __('The theme catalog is temporarily unavailable. Please try again.', 'ovation-elements'));
        }
        $json = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($json) || !isset($json['data'])) {
            return new WP_Error('ova_aif_json', __('Unexpected response from the theme catalog.', 'ovation-elements'));
        }
        return $json['data'];
    }

    private static function get_collections()
    {
        $cached = get_transient('ova_aif_collections');
        if (is_array($cached)) {
            return $cached;
        }
        $data = self::api('getCollections', []);
        if (is_wp_error($data)) {
            return $data;
        }
        set_transient('ova_aif_collections', $data, 12 * HOUR_IN_SECONDS);
        return $data;
    }

    /** Products for a collection handle or a title keyword; failures just yield no results. */
    private static function fetch_products($collection, $keyword)
    {
        $key    = 'ova_aif_p_' . md5($collection . '|' . $keyword);
        $cached = get_transient($key);
        if (is_array($cached)) {
            return $cached;
        }
        $data = self::api('getFilteredProducts', [
            'collectionHandle' => $collection,
            'productHandle'    => $keyword,
            'paginationParams' => ['first' => 30, 'afterCursor' => null, 'beforeCursor' => null, 'reverse' => true],
        ]);
        if (is_wp_error($data) || !isset($data['products']) || !is_array($data['products'])) {
            return [];
        }
        set_transient($key, $data['products'], HOUR_IN_SECONDS);
        return $data['products'];
    }
}

Ova_AI_Theme_Finder::init();
