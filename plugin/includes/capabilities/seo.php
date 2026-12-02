<?php
/**
 * Search engine fields for the WPMaven API (1.3.0): the dashboard's Pages tab
 * reads them, and its saves are edit operations (update_post with an seo
 * group: a preview, history and undo) that write them through seo_update.
 * One service underneath, WebMaven_SEO_Fields.
 *
 *   seo_read    {type: page|post, page?, perPage?}
 *               -> {items: [{postId, type, title, url, status, modified,
 *                            seo: {title, description, noindex}}], total, seoPlugin}
 *               {postId}
 *               -> {postId, type, title, url, modified, fields: {title,
 *                   description, ogTitle, ogDescription, ogImage, ogImageUrl,
 *                   noindex}, seoPlugin}
 *   seo_update  {postId, fields}   only the given fields change
 *               -> {previous: {...the same keys}, fields: {...the same keys}}
 *   seo_site_read    {} -> {shareImage, shareImageUrl, hidden, tagline,
 *                           seoPlugin, canSetShareImage, frontPage}  (1.5.0)
 *   seo_site_update  {fields: {shareImage?, hidden?, tagline?}}
 *                    -> {previous: {...}, fields: {...}}             (1.5.0)
 *
 * seoPlugin is the active SEO plugin's name ("Yoast SEO") or null. Failures
 * THROW "CODE: sentence" (NOT_FOUND, VALIDATION), as the edit commands do.
 * Listed in WebMaven_Capabilities, so the execute_command bridge cannot reach
 * these.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once dirname(__DIR__) . '/class-webmaven-remote-caps.php';

require_once dirname(__DIR__) . '/class-webmaven-seo-fields.php';
require_once dirname(__DIR__) . '/class-webmaven-language-tag.php';

final class WebMaven_Cap_Seo {

    const MAX_PER_PAGE = 100;

    public static function seo_read($parameters, $step_id = null) {
        $p = is_array($parameters) ? $parameters : [];
        if (isset($p['postId'])) {
            $post = WebMaven_SEO_Fields::post_or_fail($p['postId']);
            $fields = WebMaven_SEO_Fields::read($post->ID);
            $summary = WebMaven_SEO_Fields::summary($post);
            $fields['ogImageUrl'] = WebMaven_SEO_Fields::image_url($fields['ogImage']);
            return [
                'postId' => $summary['postId'],
                'type' => $summary['type'],
                'title' => $summary['title'],
                'url' => $summary['url'],
                'modified' => $summary['modified'],
                'fields' => $fields,
                'seoPlugin' => WebMaven_SEO_Fields::active_plugin_name(),
            ];
        }

        $type = $p['type'] ?? 'page';
        if ($type !== 'page' && $type !== 'post') {
            throw new Exception('VALIDATION: type must be page or post.');
        }
        $page = max(1, (int) ($p['page'] ?? 1));
        $per_page = min(self::MAX_PER_PAGE, max(1, (int) ($p['perPage'] ?? 50)));
        $args = [
            'post_type' => $type,
            'post_status' => WebMaven_SEO_Fields::LIST_STATUSES,
            'posts_per_page' => $per_page,
            'paged' => $page,
            'orderby' => $type === 'page' ? ['menu_order' => 'ASC', 'title' => 'ASC'] : ['date' => 'DESC'],
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
            // Other plugins' query filters (a language switcher, a membership
            // rule) never hide a page from the SEO list.
            'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- other plugins' query filters (a language switcher, a membership rule) never hide a page from the SEO list
        ];
        // On a site in several languages an add-on may narrow the list to one
        // language and label each page with its language. It reads the list's
        // own parameters, cleaned here, never the raw call; it never widens
        // the query (the type, the statuses and the page size stay these), and
        // only its language labels reach the answer (language_labels).
        $q = ['type' => $type, 'page' => $page, 'perPage' => $per_page];
        $lang = WebMaven_Language_Tag::clean($p['lang'] ?? '');
        if ($lang !== '') {
            $q['lang'] = $lang;
        }
        $more = apply_filters('webmaven_seo_list_query_args', $args, $q);
        if (is_array($more)) {
            $args = array_merge($more, $args);
            unset($args['fields'], $args['post__in'], $args['p'], $args['page_id']);
        }
        $query = new WP_Query($args);
        $items = [];
        foreach ((array) $query->posts as $post) {
            if (!is_object($post) || ($post->post_type ?? '') !== $type || !in_array((string) ($post->post_status ?? ''), WebMaven_SEO_Fields::LIST_STATUSES, true)) {
                continue;
            }
            $item = WebMaven_SEO_Fields::summary($post);
            $labelled = apply_filters('webmaven_seo_list_item', $item, $post);
            $items[] = $item + self::language_labels(is_array($labelled) ? $labelled : []);
        }
        $result = [
            'items' => $items,
            'total' => (int) $query->found_posts,
            'page' => $page,
            'perPage' => $per_page,
            'seoPlugin' => WebMaven_SEO_Fields::active_plugin_name(),
        ];
        $with = apply_filters('webmaven_seo_list_result', $result, $q);
        $languages = self::site_languages(is_array($with) ? ($with['languages'] ?? null) : null);
        return $languages !== null ? $result + ['languages' => $languages] : $result;
    }

    /** A page's language labels an add-on gave: its language tag and the group its versions share. Nothing else. */
    private static function language_labels(array $labelled): array {
        $out = [];
        $tag = WebMaven_Language_Tag::clean($labelled['lang'] ?? '');
        if ($tag !== '') {
            $out['lang'] = $tag;
            $group = $labelled['group'] ?? null;
            if (is_int($group) || (is_string($group) && preg_match('#^[A-Za-z0-9_.:/-]{1,100}$#', $group) === 1)) {
                $out['group'] = $group;
            }
        }
        return $out;
    }

    /** The site's languages an add-on listed ({tag, name, main, prefix}), cleaned, or null. */
    private static function site_languages($listed) {
        if (!is_array($listed)) {
            return null;
        }
        $out = [];
        foreach (array_slice($listed, 0, 50) as $l) {
            $tag = is_array($l) ? WebMaven_Language_Tag::clean($l['tag'] ?? '') : '';
            if ($tag === '') {
                continue;
            }
            $out[] = [
                'tag' => $tag,
                'name' => is_string($l['name'] ?? null) ? sanitize_text_field($l['name']) : $tag,
                'main' => !empty($l['main']),
                'prefix' => is_string($l['prefix'] ?? null) ? sanitize_title($l['prefix']) : '',
            ];
        }
        return $out;
    }

    public static function seo_site_read($parameters = [], $step_id = null) {
        return WebMaven_SEO_Site::read();
    }

    public static function seo_site_update($parameters, $step_id = null) {
        $p = is_array($parameters) ? $parameters : [];
        $fields = $p['fields'] ?? null;
        if (!is_array($fields) || $fields === []) {
            throw new Exception('VALIDATION: fields must name at least one search setting.');
        }
        // The tagline and the sharing picture are the site's identity (the Customizer's site identity).
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the site\'s tagline or sharing picture');
        return WebMaven_SEO_Site::write($fields);
    }

    public static function seo_update($parameters, $step_id = null) {
        $p = is_array($parameters) ? $parameters : [];
        $post = WebMaven_SEO_Fields::post_or_fail($p['postId'] ?? 0);
        $fields = $p['fields'] ?? null;
        if (!is_array($fields) || $fields === []) {
            throw new Exception('VALIDATION: fields must name at least one search engine field.');
        }
        WebMaven_Remote_Caps::check('edit_post', 'change the search settings of post ' . (int) $post->ID, (int) $post->ID);
        // The home page and the posts page stay visible to search engines.
        if (!empty($fields['noindex']) && in_array((int) $post->ID, [(int) get_option('page_on_front'), (int) get_option('page_for_posts')], true)) {
            throw new Exception('KEPT_IN_SEARCH: The home page and the posts page stay visible to search engines. Hide them in your SEO plugin or in WordPress yourself.');
        }
        return WebMaven_SEO_Fields::write($post->ID, $fields);
    }
}
