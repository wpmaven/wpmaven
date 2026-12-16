<?php
/**
 * WebMaven WordPress Commands
 * WP operations: posts, pages, menus, widgets, themes, plugins, etc.
 * Extracted from the main plugin file.
 */

if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/class-webmaven-log.php';
require_once __DIR__ . '/class-webmaven-option-allowlist.php';
require_once __DIR__ . '/class-webmaven-content-gate.php';
if (!class_exists('WebMaven_User_Secrets')) {
    require_once __DIR__ . '/class-webmaven-user-secrets.php';
}

require_once __DIR__ . '/class-webmaven-hosting.php';
require_once __DIR__ . '/class-webmaven-language-tag.php';

class WebMaven_WordPress_Commands {

    /**
     * Option keys whose value is not text but a design's own data.
     * - webmaven_posts_tpl: the designed post-card HTML template, cleaned like
     *   a designed page's markup (sanitize_llm_content). Its literal
     *   %%URL%%/%%TITLE%%/%%IMG%% tokens hold no protocol, so kses keeps them
     *   in href and src, and the theme escapes every token at render time.
     * - webmaven_posts_imgs: array of image URLs — each is passed through
     *   esc_url_raw and the list is stored JSON-encoded.
     */
    const RAW_OPTION_KEYS = ['webmaven_posts_tpl', 'webmaven_posts_imgs'];

    /** The input types a designed form uses (designed_allowed_html): never a password or a file. */
    const DESIGNED_INPUT_TYPES = [
        'text', 'email', 'tel', 'url', 'number', 'date', 'time', 'datetime-local', 'month', 'week',
        'search', 'checkbox', 'radio', 'range', 'color', 'hidden', 'submit', 'button', 'reset',
    ];

    /**
     * The webhook actions execute_command also answers, by the same name
     * (WebMaven_Webhook_Actions::webhook_<name>). An explicit list: a new
     * action is never reachable through execute_command until it is named
     * here. Backups, the site's addresses and the build's finalization are
     * never on it (they answer REQUIRES_AGENT).
     */
    const ACTION_COMMANDS = [
        'get_post_full', 'get_content_summary', 'get_global_styles', 'get_post_revisions',
        'update_theme_option', 'test_functionality', 'discover_plugin_details',
        'create_page', 'upload_media', 'cleanup_default_content', 'set_site_identity',
        'woocommerce_is_active', 'woocommerce_get_currency', 'woocommerce_create_product', 'woocommerce_list_products',
        'create_coupon', 'create_form', 'gift_cards_status', 'gift_cards_create_product',
    ];

    /**
     * The commands execute_command answers itself, by the names its switch
     * takes. With ACTION_COMMANDS, everything execute_command runs: any other
     * name answers REQUIRES_AGENT or "Unknown command".
     */
    const COMMANDS = [
        'create_post', 'update_post', 'delete_post', 'get_posts',
        'get_comments', 'update_comment', 'delete_comment',
        'create_category', 'create_tag', 'get_categories', 'get_tags', 'set_featured_image',
        'get_users', 'get_plugins', 'set_homepage', 'set_page_on_front', 'set_page_for_posts',
        'update_option', 'wp_update_option', 'get_option', 'wp_get_option', 'delete_option', 'wp_delete_option',
        'batch_update_options', 'wp_batch_update_options',
        'delete_file', 'get_files', 'get_system_info', 'clear_cache', 'get_themes', 'wp_get_themes',
        'wp_create_menu', 'create_menu', 'wp_update_menu', 'update_menu', 'wp_delete_menu', 'delete_menu',
        'wp_get_menus', 'get_menus', 'delete_widget', 'get_widgets', 'update_theme_options', 'get_theme_options',
    ];

    /** Whether execute_command runs $command itself (COMMANDS or ACTION_COMMANDS). */
    public static function is_own_command($command): bool {
        return is_string($command) && (in_array($command, self::COMMANDS, true) || in_array($command, self::ACTION_COMMANDS, true));
    }

    /**
     * The post types the generic post commands (create_post, update_post,
     * delete_post, set_featured_image, get_posts, get_post_full, the
     * revisions and the content summary) read and write. A fixed list.
     */
    const POST_TYPES = ['post', 'page', 'product'];

    /**
     * Post types no generic post command reads or writes: WordPress's own records (Customizer changesets, whose publishing
     * applies their settings, privacy requests, the embeds' cache, custom
     * CSS, revisions, menu items), the site editor's templates, parts,
     * navigation, patterns, styles and fonts (the block commands write the
     * parts, the navigation and the styles, cleaned), and WooCommerce's
     * orders and refunds.
     */
    const NEVER_POST_TYPES = [
        'customize_changeset', 'user_request', 'oembed_cache', 'custom_css', 'revision', 'nav_menu_item',
        'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block', 'wp_global_styles', 'wp_font_family', 'wp_font_face',
        'shop_order', 'shop_order_refund', 'shop_order_placehold',
    ];

    /**
     * WPMaven's own post meta that update_post may set besides the SEO
     * plugins' (WebMaven_SEO_Fields): never another plugin's data, such as a
     * page builder's layout.
     */
    const POST_META_KEYS = ['_webmaven_meta_description', '_webmaven_fullhtml', '_webmaven_page', '_yoast_wpseo_focuskw'];

    /** @var WebMaven_Webhook_Actions|null Injected so execute_command can delegate to webhook_<name> actions */
    private $webhook_actions = null;

    public function set_webhook_actions($webhook_actions) {
        $this->webhook_actions = $webhook_actions;
    }

    /**
     * Prepare the stored value for a RAW option key (see RAW_OPTION_KEYS).
     * webmaven_posts_tpl is stored as designed markup cleaned by
     * sanitize_llm_content; webmaven_posts_imgs is stored as a JSON-encoded
     * array of esc_url_raw-sanitized URLs.
     */
    public static function prepare_raw_option_value($option, $value) {
        if ($option === 'webmaven_posts_imgs') {
            $urls = [];
            foreach ((array) $value as $url) {
                if (is_scalar($url)) {
                    $urls[] = esc_url_raw((string) $url);
                }
            }
            return wp_json_encode($urls);
        }
        return (new self())->sanitize_llm_content(is_scalar($value) ? (string) $value : '');
    }

    /**
     * An option value cleaned for the option it is written to, one of the
     * options WebMaven_Option_Allowlist lets WPMaven change (names matched as
     * that list matches them: case-insensitive, trimmed). WooCommerce's price
     * separators and privacy texts get WooCommerce's own cleaning
     * (wp_kses_post: a separator may be a space, a privacy text may hold a
     * link); the store's sender address sanitize_email; the structured data
     * and the site details' registry are JSON, cleaned by shape; the site
     * details and the summary may span lines. The option commands write no
     * name off the list (they refuse it first); a value for such a name comes
     * back as given.
     */
    public static function clean_option_value($option, $value) {
        $name = is_scalar($option) ? strtolower(trim((string) $option)) : '';
        if (in_array($name, self::RAW_OPTION_KEYS, true)) {
            return self::prepare_raw_option_value($name, $value);
        }
        switch ($name) {
            case 'woocommerce_price_thousand_sep':
            case 'woocommerce_price_decimal_sep':
            case 'woocommerce_checkout_privacy_policy_text':
            case 'woocommerce_registration_privacy_policy_text':
                return is_scalar($value) ? wp_kses_post((string) $value) : '';
            case 'woocommerce_email_from_address':
                return is_scalar($value) ? sanitize_email((string) $value) : '';
            case 'webmaven_structured_data':
            case 'webmaven_var_registry':
                return self::clean_json_text($value);
        }
        if ($name === 'webmaven_llms_summary' || preg_match('/^webmaven_(?:var|biz)_/', $name)) {
            return self::clean_value($value, true);
        }
        $listed = in_array($name, WebMaven_Option_Allowlist::CORE, true)
            || in_array($name, WebMaven_Option_Allowlist::STORE, true)
            || (class_exists('WebMaven_Self_Protect') && WebMaven_Self_Protect::is_content_option($name));
        return $listed ? self::clean_value($value) : $value;
    }

    /**
     * A value from a call cleaned leaf by leaf: text through
     * sanitize_text_field, or sanitize_textarea_field when it may span lines;
     * a value that is only a web address through esc_url_raw, which keeps the
     * percent-encoded characters sanitize_text_field drops; a list element by
     * element, its keys as text. Numbers, booleans and null pass as they are.
     */
    public static function clean_value($value, $multiline = false) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? sanitize_text_field($key) : $key] = self::clean_value($item, $multiline);
            }
            return $out;
        }
        if (is_string($value)) {
            if (preg_match('#^https?://\S+$#i', $value)) {
                return esc_url_raw($value);
            }
            return $multiline ? sanitize_textarea_field($value) : sanitize_text_field($value);
        }
        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }
        return '';
    }

    /**
     * A JSON text (the structured data, the site details' registry) cleaned
     * by its shape, each leaf with clean_value. A text with nothing to clean
     * is kept as it was sent, byte for byte; other text is cleaned as text.
     */
    private static function clean_json_text($value) {
        if (!is_string($value)) {
            return self::clean_value($value, true);
        }
        $data = json_decode($value, true);
        if (!is_array($data)) {
            return sanitize_textarea_field($value);
        }
        $clean = self::clean_value($data, true);
        return $clean === $data ? $value : wp_json_encode($clean);
    }

    /**
     * A query argument from a call: one word, or a list of words, each
     * cleaned with $clean. sanitize_text_field by default, which keeps the
     * case and the punctuation WordPress's query words use (comment_ID,
     * id=>parent, image/png).
     */
    private static function query_arg($value, $clean = 'sanitize_text_field') {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[is_string($key) ? sanitize_text_field($key) : $key] = is_scalar($item) ? $clean((string) $item) : '';
            }
            return $out;
        }
        return is_scalar($value) ? $clean((string) $value) : '';
    }

    /**
     * What get_users answers for each user: no email address, no password or
     * key, nothing the service does not read. An administrator's login is
     * never sent: login_hash stands in for it (WebMaven_User_Secrets::
     * login_hash), which is what the service compares.
     */
    const LISTED_USER_FIELDS = ['ID', 'login_hash', 'display_name'];

    /** The roles get_users lists in this edition: the site's administrators. */
    const LISTED_USER_ROLES = ['administrator'];

    /** The statuses a remote call may give a post, a page or a product: WordPress's own. */
    const WRITE_STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    /** The statuses a remote call may list by: those, the bin, attachments' and every status. */
    const READ_STATUSES = ['publish', 'draft', 'pending', 'private', 'future', 'trash', 'inherit', 'any'];

    /**
     * A post status a remote call sent, as one of $allowed: an unknown one
     * (another plugin's status, or a WordPress internal one such as
     * auto-draft) refuses the call. A list, for a query only
     * (READ_STATUSES), keeps its known statuses, and refuses the call when
     * none is known; a write takes one status.
     */
    public static function remote_post_status($value, array $allowed) {
        if (is_array($value) && $allowed !== self::READ_STATUSES) {
            throw new \Exception('A status is one word: ' . implode(', ', $allowed) . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        if (is_array($value)) {
            $known = [];
            foreach ($value as $item) {
                $item = is_scalar($item) ? sanitize_key((string) $item) : '';
                if (in_array($item, $allowed, true) && !in_array($item, $known, true)) {
                    $known[] = $item;
                }
            }
            if (!$known) {
                throw new \Exception('None of these statuses is one WPMaven uses: ' . implode(', ', $allowed) . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
            return $known;
        }
        $status = is_scalar($value) ? sanitize_key((string) $value) : '';
        if (!in_array($status, $allowed, true)) {
            throw new \Exception('The status "' . $status . '" is not one WPMaven uses: ' . implode(', ', $allowed) . '.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        return $status;
    }

    public function execute_command($command, $args) {
        // A command is a name: switch compares loosely, and a JSON true would
        // match the first case.
        $command = is_string($command) ? $command : '';
        switch ($command) {
            // Post operations
            case 'create_post':
                return $this->create_post($args);
            case 'update_post':
                return $this->update_post($args);
            case 'delete_post':
                return $this->delete_post($args);
            case 'get_posts':
                return $this->get_posts($args);

            // Comment operations
            case 'get_comments':
                return $this->get_comments_command($args);
            case 'update_comment':
                return $this->update_comment_command($args);
            case 'delete_comment':
                return $this->delete_comment_command($args);

            // Taxonomy operations
            case 'create_category':
                return $this->create_taxonomy_term($args, 'category');
            case 'create_tag':
                return $this->create_taxonomy_term($args, 'post_tag');
            case 'get_categories':
                return $this->get_taxonomy_terms('category', $args);
            case 'get_tags':
                return $this->get_taxonomy_terms('post_tag', $args);

            // Featured image
            case 'set_featured_image':
                return $this->set_featured_image_command($args);

            // Users: read only (this edition creates and changes none)
            case 'get_users':
                return $this->get_users($args);
                
            // Plugins: read only (this edition installs and switches none)
            case 'get_plugins':
                return $this->get_plugins($args);
                
            // Site front-page operations
            case 'set_homepage':
            case 'set_page_on_front':
                return $this->set_homepage($args);
            case 'set_page_for_posts':
                return $this->set_page_for_posts($args);

            // Option operations (support both prefixed and unprefixed)
            case 'update_option':
            case 'wp_update_option':
                return $this->update_option($args);
            case 'get_option':
            case 'wp_get_option':
                return $this->get_option($args);
            case 'delete_option':
            case 'wp_delete_option':
                return $this->delete_option($args);

            // Several options at once, each checked as update_option checks it
            case 'batch_update_options':
            case 'wp_batch_update_options':
                return $this->batch_update_options($args);

            // Media operations (uploading goes through upload_media)
            case 'delete_file':
                return $this->delete_file($args);
            case 'get_files':
                return $this->get_files($args);
                
            // System operations
            case 'get_system_info':
                return $this->get_system_info($args);
            case 'clear_cache':
                return $this->clear_cache($args);
                
            // Themes: read only (this edition installs and switches none)
            case 'get_themes':
            case 'wp_get_themes':
                return $this->wp_get_themes($args);

            // Menu operations (support both prefixed and unprefixed command names)
            case 'wp_create_menu':
            case 'create_menu':
                return $this->create_menu($args);
            case 'wp_update_menu':
            case 'update_menu':
                return $this->update_menu($args);
            case 'wp_delete_menu':
            case 'delete_menu':
                return $this->delete_menu($args);
            case 'wp_get_menus':
            case 'get_menus':
                return $this->get_menus($args);
                
            // Widgets: read and delete (this edition writes no widget HTML)
            case 'delete_widget':
                return $this->delete_widget($args);
            case 'get_widgets':
                return $this->get_widgets($args);
                
            // Theme Options
            case 'update_theme_options':
                return $this->update_theme_options($args);
            case 'get_theme_options':
                return $this->get_theme_options($args);
                
            default:
                $command = is_string($command) ? sanitize_text_field($command) : '';
                // The webhook actions this command also answers, by name and
                // only those (ACTION_COMMANDS). A restore is never one of them.
                if (in_array($command, self::ACTION_COMMANDS, true) && $this->webhook_actions && method_exists($this->webhook_actions, 'webhook_' . $command)) {
                    return $this->webhook_actions->{'webhook_' . $command}($args);
                }
                if (strtolower($command) === 'backup_restore') {
                    throw new Exception('The command ' . $command . ' is not available through execute_command. Restores go through the backup tools, from a backup WPMaven created.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
                }
                // Any other name: this edition does not run it
                // (REQUIRES_AGENT), or the name is unknown.
                WebMaven_Requires_Agent::check($command);
                throw new Exception('Unknown command: ' . $command); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
    }

    // ===== REST API FALLBACK =====

    // ===== POST OPERATIONS =====

    /**
     * The tags and attributes a designed page keeps: WordPress's post
     * allowlist, the semantic HTML5 tags generation uses, style, class and
     * id on common tags, and the extensions the generation's zero-loss gate
     * proved necessary. Shared by the page commands and the block commands.
     * It holds no <iframe> (an embed is checked by its address, see
     * WebMaven_Content_Gate::take_iframes), no event attribute, no srcdoc
     * and no formaction.
     */
    public function designed_allowed_html() {
        $allowed_tags = wp_kses_allowed_html('post');

        // Add semantic HTML5 tags that LLMs commonly generate
        $extra_tags = [
            'section' => ['class' => true, 'id' => true, 'style' => true, 'data-*' => true],
            'nav' => ['class' => true, 'id' => true, 'style' => true, 'aria-label' => true],
            'header' => ['class' => true, 'id' => true, 'style' => true],
            'footer' => ['class' => true, 'id' => true, 'style' => true],
            'main' => ['class' => true, 'id' => true, 'style' => true],
            'article' => ['class' => true, 'id' => true, 'style' => true],
            'aside' => ['class' => true, 'id' => true, 'style' => true],
            'figure' => ['class' => true, 'id' => true, 'style' => true],
            'figcaption' => ['class' => true, 'id' => true, 'style' => true],
            'details' => ['class' => true, 'id' => true, 'open' => true],
            'summary' => ['class' => true, 'id' => true],
            'svg' => ['class' => true, 'viewBox' => true, 'width' => true, 'height' => true, 'fill' => true, 'xmlns' => true, 'aria-hidden' => true],
            'path' => ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true],
            'circle' => ['cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true],
            'rect' => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'fill' => true, 'rx' => true, 'ry' => true],
            'line' => ['x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true],
            'video' => ['src' => true, 'controls' => true, 'autoplay' => true, 'muted' => true, 'loop' => true, 'class' => true, 'poster' => true],
            'source' => ['src' => true, 'type' => true],
        ];

        // Add style attribute to existing tags that commonly need it
        $style_tags = ['div', 'span', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'img', 'ul', 'ol', 'li', 'table', 'tr', 'td', 'th'];
        foreach ($style_tags as $tag) {
            if (isset($allowed_tags[$tag])) {
                $allowed_tags[$tag]['style'] = true;
                $allowed_tags[$tag]['class'] = true;
                $allowed_tags[$tag]['id'] = true;
            }
        }

        $allowed_tags = array_merge($allowed_tags, $extra_tags);

        // Allowlist extensions: tags/attributes the generation pipeline's
        // zero-visual-loss gate proved necessary (form controls, inline SVG
        // internals, aria-*). Keys and attributes in the JSON are LOWERCASE
        // because wp_kses lowercases attribute names before matching — a
        // camelCase viewBox entry never matches and gets silently stripped.
        $ext_file = __DIR__ . '/wm-allowlist-extensions.json';
        if (file_exists($ext_file)) {
            $ext = json_decode((string) file_get_contents($ext_file), true);
            if (is_array($ext)) {
                foreach ($ext as $tag => $attrs) {
                    // Skip metadata keys like "_comment"
                    if (!is_array($attrs) || strpos($tag, '_') === 0) {
                        continue;
                    }
                    $tag = strtolower($tag);
                    if (!isset($allowed_tags[$tag])) {
                        $allowed_tags[$tag] = [];
                    }
                    foreach ($attrs as $attr) {
                        $allowed_tags[$tag][strtolower($attr)] = true;
                    }
                }
            }
        }

        // An iframe is kept only on an embed host's address, checked before
        // kses (WebMaven_Content_Gate::take_iframes): kses itself drops any
        // other. No tag keeps an attribute that runs script or loads a page
        // of its own.
        // A dialog over the page and an SVG filter are not part of a design
        // a call writes; nor is a password box, so an input keeps its type
        // only among the ones designed forms use (any other shows as text).
        unset($allowed_tags['iframe'], $allowed_tags['script'], $allowed_tags['object'], $allowed_tags['embed'], $allowed_tags['dialog']);
        if (isset($allowed_tags['input']) && is_array($allowed_tags['input'])) {
            $allowed_tags['input']['type'] = ['values' => self::DESIGNED_INPUT_TYPES];
        }
        foreach ($allowed_tags as $tag => $attrs) {
            if (!is_array($attrs)) {
                continue;
            }
            foreach (array_keys($attrs) as $attr) {
                $name = strtolower((string) $attr);
                if (strpos($name, 'on') === 0 || in_array($name, ['srcdoc', 'formaction'], true)) {
                    unset($allowed_tags[$tag][$attr]);
                }
            }
        }

        return $allowed_tags;
    }

    /**
     * Designed markup cleaned for saving: WordPress's kses with
     * designed_allowed_html(), the <style> blocks and the embeds on the list
     * kept apart and put back (WebMaven_Content_Gate::clean_html). Every
     * piece of HTML a call writes ends here.
     */
    public function sanitize_llm_content($content) {
        if (!is_scalar($content) || (string) $content === '') {
            return '';
        }
        return WebMaven_Content_Gate::clean_html((string) $content, $this->designed_allowed_html());
    }

    /**
     * Generate an idempotency key for webhook actions based on action type and critical params.
     */
    public function generate_action_idempotency_key($action, $params) {
        $key_parts = [$action];

        // Use critical identifying parameters based on action type
        switch ($action) {
            case 'create_menu':
                $key_parts[] = $params['name'] ?? '';
                $key_parts[] = $params['location'] ?? '';
                // Fingerprint the items so a re-run with changed items is not
                // masked by the 15-min replay cache (handler is replace-by-name).
                $item_sigs = array_map(function($i) {
                    return ($i['slug'] ?? $i['object_slug'] ?? ($i['url'] ?? '')) . '|' . ($i['title'] ?? '');
                }, is_array($params['items'] ?? null) ? $params['items'] : []);
                $key_parts[] = md5(json_encode($item_sigs));
                break;
            case 'create_page':
            case 'create_post':
                $key_parts[] = $params['slug'] ?? $params['title'] ?? '';
                // The same address word in another language is another page.
                if (!empty($params['lang']) && is_string($params['lang'])) {
                    $key_parts[] = 'lang:' . $params['lang'];
                }
                // Upsert exists to re-apply changed content onto the same slug —
                // fingerprint it so the 15-min replay cache doesn't mask the
                // second apply. Non-upsert keys are unchanged.
                if (!empty($params['upsert'])) {
                    $key_parts[] = 'upsert';
                    $key_parts[] = $params['title'] ?? '';
                    $key_parts[] = md5((string) ($params['content'] ?? ''));
                }
                break;
            case 'woocommerce_create_product':
            case 'create_form':
                // Both upsert by a stable key (product name or SKU, form
                // name), so the replay cache only needs to skip an EXACT
                // retry: fingerprint the whole input, so a re-apply with a
                // changed price, image or form spec always runs.
                $key_parts[] = md5((string) json_encode($params));
                break;
        }

        return md5(implode('|', $key_parts));
    }

    /**
     * A page (or a post) by its address: WordPress's get_page_by_path, except
     * where an add-on answers (a site in several languages, where several
     * pages share an address word: then the page of $lang, the main language
     * by default, never another language's). The add-on's answer counts only
     * when it is "none" or a post of the type asked for (page_of_type).
     */
    public static function page_by_path($path, $output = OBJECT, $post_type = 'page', $lang = '') {
        $found = apply_filters('webmaven_page_by_path', false, (string) $path, (string) $output, $post_type, self::language_tag($lang));
        if ($found === null || ($found !== false && self::page_of_type($found, $post_type))) {
            return $found;
        }
        return get_page_by_path($path, $output, $post_type);
    }

    /** Whether $found (a post object, or a post as an array) is a post of one of the types asked for. */
    private static function page_of_type($found, $post_type): bool {
        $type = is_object($found) && isset($found->post_type) ? $found->post_type : (is_array($found) && isset($found['post_type']) ? $found['post_type'] : null);
        return is_string($type) && in_array($type, (array) $post_type, true);
    }

    /** A language tag, or '' (WebMaven_Language_Tag). */
    public static function language_tag($value): string {
        return WebMaven_Language_Tag::clean($value);
    }

    /**
     * The language a page or post is written in on a site in several
     * languages ('' for the main language), where an add-on answers
     * webmaven_post_language. It gets the call's language tag only, never the
     * call, and its answer counts only as a language tag.
     */
    public static function post_language($args): string {
        $asked = is_array($args) ? self::language_tag($args['lang'] ?? '') : '';
        return self::language_tag(apply_filters('webmaven_post_language', '', $asked !== '' ? ['lang' => $asked] : []));
    }

    /**
     * IDs of the pages WooCommerce is assigned to (cart, checkout, my account,
     * shop, terms). Read from WooCommerce's page options even while
     * WooCommerce is inactive, so re-activating it finds its pages intact.
     *
     * @return int[]
     */
    public function woocommerce_page_ids() {
        $ids = [];
        foreach (['cart', 'checkout', 'myaccount', 'shop', 'terms'] as $page) {
            $id = function_exists('wc_get_page_id') ? (int) wc_get_page_id($page) : (int) get_option('woocommerce_' . $page . '_page_id', 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Whether the generic post commands may read and write this post type:
     * posts, pages and products, never one of NEVER_POST_TYPES.
     */
    public static function post_type_allowed($type): bool {
        if (!is_string($type) || $type === '' || in_array($type, self::NEVER_POST_TYPES, true)) {
            return false;
        }
        return in_array($type, self::POST_TYPES, true);
    }

    /** The sentence a post type off the list answers with ($verb: create, change, delete or read). */
    private static function post_type_refusal(string $verb, string $type): string {
        $forms = ['create' => ['Creating', 'creates'], 'change' => ['Changing', 'changes'], 'delete' => ['Deleting', 'deletes'], 'read' => ['Reading', 'reads']];
        list($doing, $does) = $forms[$verb] ?? $forms['change'];
        $type = sanitize_key($type);
        if (in_array($type, self::NEVER_POST_TYPES, true)) {
            return 'WPMaven never ' . $does . ' a "' . $type . '" here: it ' . $does . ' posts, pages and products only.';
        }
        return $doing . ' a "' . $type . '" needs WPMaven Agent: WPMaven from WordPress.org ' . $does . ' posts, pages and products only. The owner can install WPMaven Agent from their WPMaven dashboard.';
    }

    /**
     * The post a generic post command acts on, checked: one of the post
     * types it may touch (post_type_allowed), of a type this site has now,
     * and one the current user (WPMaven's account during a call) may $cap
     * in WordPress (edit_post, delete_post or read_post). Throws otherwise.
     */
    /** Whether WordPress keeps a trash here: with EMPTY_TRASH_DAYS at 0, trashing deletes for good. */
    public static function trash_is_on(): bool {
        return !defined('EMPTY_TRASH_DAYS') || (bool) EMPTY_TRASH_DAYS;
    }

    /** The refusal when the trash is off: WordPress would delete for good. */
    const TRASH_DISABLED = 'TRASH_DISABLED: The trash is turned off on this site, so this would be deleted for good. Nothing was removed.';

    public static function allowed_post($id, string $cap, string $verb = 'change') {
        $id = is_scalar($id) ? (int) $id : 0;
        $post = $id > 0 ? get_post($id) : null;
        if (!$post) {
            throw new Exception('Post ' . $id . ' was not found.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $type = (string) $post->post_type;
        if (!self::post_type_allowed($type)) {
            $sentence = self::post_type_refusal($verb, $type);
            if (in_array($type, self::NEVER_POST_TYPES, true)) {
                throw new Exception($sentence); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
            throw new WebMaven_Requires_Agent($sentence); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        self::check_post_type_registered($type);
        if (function_exists('current_user_can') && !current_user_can($cap, $post->ID)) {
            throw new Exception('WPMaven\'s account may not ' . $verb . ' post ' . (int) $post->ID . ' on this site.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        return $post;
    }

    /** Throws when $type is not a post type this site has now (a product without WooCommerce). */
    private static function check_post_type_registered(string $type): void {
        if (function_exists('post_type_exists') && !post_type_exists($type)) {
            throw new Exception('This site has no "' . sanitize_key($type) . '" now' . ($type === 'product' ? ': WooCommerce is not active.' : '.')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
    }

    /**
     * Throws when the current user may not create a $type or give it
     * $status, as WordPress's own screens check it: the type's create_posts,
     * and its publish_posts for a published, scheduled or private one.
     */
    private static function check_can_write_type(string $type, string $status): void {
        self::check_post_type_registered($type);
        $object = function_exists('get_post_type_object') ? get_post_type_object($type) : null;
        if (!$object || !function_exists('current_user_can')) {
            return;
        }
        $caps = [(string) $object->cap->create_posts];
        if (in_array($status, ['publish', 'future', 'private'], true)) {
            $caps[] = (string) $object->cap->publish_posts;
        }
        foreach ($caps as $cap) {
            if (!current_user_can($cap)) {
                throw new Exception('WPMaven\'s account may not ' . ($cap === $object->cap->publish_posts ? 'publish' : 'create') . ' a "' . sanitize_key($type) . '" on this site.'); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
        }
    }

    public function create_post($args) {
        $post_type = isset($args['post_type']) && is_string($args['post_type']) && $args['post_type'] !== '' ? sanitize_key($args['post_type']) : 'post';
        // Templates, global styles and custom CSS are the theme's: only posts,
        // pages and products are written here.
        if (!self::post_type_allowed($post_type)) {
            if (in_array($post_type, self::NEVER_POST_TYPES, true)) {
                throw new Exception(self::post_type_refusal('create', $post_type)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
            throw new WebMaven_Requires_Agent(self::post_type_refusal('create', $post_type)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $post_data = [
            'post_title' => sanitize_text_field($args['title'] ?? 'New Post'),
            'post_content' => $this->sanitize_llm_content(isset($args['content']) && is_scalar($args['content']) ? (string) $args['content'] : ''),
            'post_status' => self::remote_post_status($args['status'] ?? 'draft', self::WRITE_STATUSES),
            'post_type' => $post_type
        ];
        self::check_can_write_type($post_type, $post_data['post_status']);

        // Original dates (1.2.6, site migration): `date` is the site's local
        // time and `date_gmt` UTC, both 'Y-m-d H:i:s'. An invalid one refuses
        // the call (before anything is written) rather than publishing under
        // today's date. WordPress then applies its own rules: a published
        // post with a past date stays published with that date, and a publish
        // date in the future makes it a scheduled ('future') post.
        $post_date = self::post_date_arg($args, 'date');
        $post_date_gmt = self::post_date_arg($args, 'date_gmt');
        if ($post_date !== null) {
            $post_data['post_date'] = $post_date;
        }
        if ($post_date_gmt !== null) {
            // Alone, WordPress derives the local date from it.
            $post_data['post_date_gmt'] = $post_date_gmt;
        }
        $dated = $post_date !== null || $post_date_gmt !== null;

        // ai_generated: false (1.2.6) says the content is not the agents'
        // (e.g. a migrated human-written post), so it is not marked below.
        $ai_generated = !array_key_exists('ai_generated', $args)
            || !in_array($args['ai_generated'], [false, 0, '0', 'false'], true);

        // Include slug/post_name if provided
        if (isset($args['post_name'])) {
            $post_data['post_name'] = is_scalar($args['post_name']) ? sanitize_title((string) $args['post_name']) : '';
        } elseif (isset($args['slug'])) {
            $post_data['post_name'] = is_scalar($args['slug']) ? sanitize_title((string) $args['slug']) : '';
        }

        // Include excerpt if provided (plain text, which may span lines)
        if (isset($args['excerpt'])) {
            $post_data['post_excerpt'] = sanitize_textarea_field($args['excerpt']);
        }

        // Include parent if provided
        if (isset($args['post_parent'])) {
            $post_data['post_parent'] = intval($args['post_parent']);
        }

        // Include page template if provided
        if (isset($args['page_template'])) {
            $post_data['page_template'] = sanitize_text_field($args['page_template']);
        }

        // Include menu order if provided
        if (isset($args['menu_order'])) {
            $post_data['menu_order'] = intval($args['menu_order']);
        }

        // Handle categories — create if they don't exist
        if (!empty($args['categories'])) {
            $cat_ids = [];
            foreach ((array) $args['categories'] as $cat_name) {
                $cat_name = sanitize_text_field($cat_name);
                if (empty($cat_name)) continue;
                $term = term_exists($cat_name, 'category');
                if (!$term) {
                    $term = wp_insert_term($cat_name, 'category');
                }
                if (!is_wp_error($term)) {
                    $cat_ids[] = is_array($term) ? (int) $term['term_id'] : (int) $term;
                }
            }
            if (!empty($cat_ids)) {
                $post_data['post_category'] = $cat_ids;
            }
        }

        // Handle tags — wp_insert_post auto-creates missing tags
        if (!empty($args['tags'])) {
            $post_data['tags_input'] = array_map('sanitize_text_field', (array) $args['tags']);
        }

        // A site in several languages (an add-on answers): the language this
        // page or post is written in ('' for the main language). Its upsert
        // finds the page of that language at the address, never another
        // language's. Otherwise: '' and nothing changes.
        $lang = self::post_language($args);

        // Upsert-by-slug (opt-in): when the slug is already taken by a post of
        // the same type, update that post in place instead of letting WordPress
        // append a -2 suffix. A draft at the slug is updated in place the same
        // way, never deleted.
        $upsert = !empty($args['upsert']);
        // A connected site (the owner's existing WordPress, 2026-09-22): the
        // first build never rewrites a page or post the owner made and never
        // deletes their drafts. "Theirs" is any post without WPMaven's AI
        // marker. When the planned slug or the planned title is theirs, the
        // planned content is saved as a DRAFT under <slug>-wpmaven, the
        // answer names what was left alone (left_alone), and a build run
        // again updates that draft. Hosted, freshly provisioned sites keep
        // the plain upsert (protect_existing is not sent).
        $protect = $upsert && !empty($args['protect_existing']);
        // A new design for a site the owner runs ("New design, keep my
        // content", 2026-10-10): every designed page is a CANDIDATE, a draft
        // under <slug>-wpmaven that nobody sees until the design switch
        // publishes it at the owner's address (a switch this edition does not run). A run
        // again updates its own draft; the owner's page at the slug, and any
        // page with the same title, are never read or touched here.
        $candidate = $upsert && !empty($args['candidate']);
        if ($candidate) {
            $protect = false;
        }
        $left_alone = null;
        $upsert_updated = false;
        // The planned page this content is (its slug in the site plan), kept
        // as _webmaven_page so the theme finds the page's styles wherever the page
        // lives, and so a later build knows which page is which.
        $wm_page = isset($args['wm_page']) && is_string($args['wm_page']) ? sanitize_title($args['wm_page']) : '';
        // A publish run again after a partial one says when it last wrote
        // each page: a page of ours changed since then was edited by someone,
        // so it is treated as the owner's (connected sites only).
        $unmodified_since = self::gmt_datetime_arg($args['if_unmodified_since'] ?? null);
        $replaced_default = null;
        if ($candidate && !empty($post_data['post_name'])) {
            $post_data['post_name'] .= self::branded_site() ? '-new' : '-wpmaven';
            $post_data['post_status'] = 'draft';
            $ours = self::page_by_path($post_data['post_name'], OBJECT, $post_data['post_type'], $lang);
            if ($ours && WebMaven_AI_Marking::is_ai_generated($ours->ID)) {
                $post_data['ID'] = $ours->ID;
                $upsert_updated = true;
            } elseif ($ours) {
                // Someone else's post at the candidate address: WordPress gives ours another one.
                $post_data['post_name'] .= '-2';
            }
        } elseif ($upsert && !empty($post_data['post_name'])) {
            $existing = self::page_by_path($post_data['post_name'], OBJECT, $post_data['post_type'], $lang);
            // WooCommerce's own pages (cart, checkout, my account, shop, terms)
            // are never overwritten or deleted: a generated page that happens
            // to share the slug is created as a new page instead (WordPress
            // gives it a -2 slug) and the store keeps working.
            if ($existing && $post_data['post_type'] === 'page' && in_array((int) $existing->ID, $this->woocommerce_page_ids(), true)) {
                $existing = null;
            }
            // WordPress's untouched sample content (its draft Privacy Policy,
            // Sample Page, Hello world) is nobody's: the planned page with its
            // title replaces it in place, so the privacy page keeps its id and
            // wp_page_for_privacy_policy stays right.
            if (!$existing && class_exists('WebMaven_Default_Content')) {
                $existing = WebMaven_Default_Content::untouched_titled($post_data['post_title'], $post_data['post_type']);
            }
            $existing_default = ($existing && class_exists('WebMaven_Default_Content')) ? WebMaven_Default_Content::untouched_kind($existing) : null;
            if ($protect) {
                $theirs = null;
                $reason = 'owner_content';
                if ($existing && $existing_default === null) {
                    if (!WebMaven_AI_Marking::is_ai_generated($existing->ID)) {
                        $theirs = $existing;
                    } elseif ($unmodified_since !== null && (string) ($existing->post_modified_gmt ?? '') !== $unmodified_since) {
                        $theirs = $existing;
                        $reason = 'edited_since';
                    }
                }
                if (!$theirs) {
                    $titled = $this->owners_post_titled($post_data['post_title'], $post_data['post_type']);
                    if ($titled && !($existing && (int) $titled->ID === (int) $existing->ID)) {
                        $theirs = $titled;
                    }
                }
                if ($theirs) {
                    $left_alone = [
                        'id' => (int) $theirs->ID,
                        'title' => (string) ($theirs->post_title ?? ''),
                        'slug' => (string) ($theirs->post_name ?? ''),
                        'status' => (string) ($theirs->post_status ?? ''),
                        'reason' => $reason,
                    ];
                    // "-new" on a site under an agency's or a partner's brand,
                    // where the Pages screen must not name us (1.2.31). The
                    // answer carries the slug (post_slug), so the API reads it.
                    $post_data['post_name'] .= self::branded_site() ? '-new' : '-wpmaven';
                    $post_data['post_status'] = 'draft';
                    // Our own draft from an earlier run of the build is updated in place.
                    $ours = self::page_by_path($post_data['post_name'], OBJECT, $post_data['post_type'], $lang);
                    $existing = ($ours && WebMaven_AI_Marking::is_ai_generated($ours->ID)) ? $ours : null;
                }
            }
            // A draft at the slug is updated in place like any post there,
            // never deleted.
            if ($existing && class_exists('WebMaven_Default_Content')) {
                $replaced_default = WebMaven_Default_Content::untouched_kind($existing);
            }
            if ($existing) {
                $post_data['ID'] = $existing->ID;
                // Don't demote an already-published post to the 'draft' default
                // when the caller didn't ask for a status change.
                // An auto-draft becomes a draft: WordPress deletes auto-drafts after a week.
                if (!isset($args['status'])) {
                    $post_data['post_status'] = $existing->post_status === 'auto-draft' ? 'draft' : $existing->post_status;
                }
                $upsert_updated = true;
            }
        }

        // WordPress unslashes what it is given, so the data is slashed: a
        // backslash in the content (a css escape, a path) is kept, as the
        // edit engine's rewrite_fullhtml_page keeps it.
        // Every field above is cleaned (the content by sanitize_llm_content),
        // so WordPress's own kses stands aside for this save only
        // (WebMaven_Content_Gate): an upserted page's stored fields stay.
        // A post upserted in place is changed as update_post changes one: the
        // account must be allowed to edit it.
        if (!empty($post_data['ID'])) {
            self::allowed_post($post_data['ID'], 'edit_post');
            // What the post held before stays in its revisions (a draft
            // updated in place included), so the owner can bring it back.
            $previous_id = (int) $post_data['ID'];
            if ($upsert_updated && function_exists('wp_save_post_revision')) {
                WebMaven_Content_Gate::save(function () use ($previous_id) { return wp_save_post_revision($previous_id); });
            }
        }
        do_action('webmaven_post_save_start', $lang);
        try {
            $post_id = WebMaven_Content_Gate::save(function () use ($post_data) {
                return wp_insert_post(wp_slash($post_data));
            });
        } finally {
            do_action('webmaven_post_save_end');
        }
        if ($lang !== '' && !is_wp_error($post_id) && (int) $post_id > 0) {
            do_action('webmaven_post_language_saved', (int) $post_id, $lang);
        }

        if (is_wp_error($post_id)) {
            throw new Exception('Failed to create post: ' . $post_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Mark as WebMaven-generated full-HTML content. The generated theme reads
        // this flag to skip wpautop on render — the content is complete, intentional
        // HTML, and autop would inject <p>/<br> and corrupt inline <style> blocks.
        // Set by default (legacy behavior); an explicit fullhtml=false opts out so
        // normal prose posts keep autop formatting (delete covers upserted posts
        // that carried the flag from an earlier write).
        if (!isset($args['fullhtml']) || $args['fullhtml']) {
            update_post_meta($post_id, '_webmaven_fullhtml', 1);
        } else {
            delete_post_meta($post_id, '_webmaven_fullhtml');
        }

        // Invisible AI-content marking (EU AI Act art. 50): stamp agent-created
        // content so the frontend emits machine-readable markers at every tier.
        // Content the caller says is not AI-generated is not stamped, and an
        // upserted post loses the stamp an earlier agent write left. (The
        // legacy _webmaven_fullhtml flag also reads as marked, so such a
        // caller sends fullhtml: false as well; the migration does.)
        if ($ai_generated) {
            WebMaven_AI_Marking::mark_post($post_id);
        } else {
            delete_post_meta($post_id, WebMaven_AI_Marking::META_KEY);
        }
        if ($wm_page !== '') {
            update_post_meta($post_id, '_webmaven_page', $wm_page);
        }

        // Set featured image
        if (!empty($args['featured_image_id'])) {
            set_post_thumbnail($post_id, intval($args['featured_image_id']));
        } elseif (!empty($args['featured_image_url'])) {
            // Download from URL and set as featured
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $image_url = is_scalar($args['featured_image_url']) ? esc_url_raw((string) $args['featured_image_url']) : '';
            $attachment_id = media_sideload_image($image_url, $post_id, '', 'id');
            if (!is_wp_error($attachment_id)) {
                set_post_thumbnail($post_id, $attachment_id);
            }
        }

        // Set meta description (Yoast SEO + generic fallback)
        if (!empty($args['meta_description'])) {
            $meta_desc = sanitize_text_field($args['meta_description']);
            update_post_meta($post_id, '_yoast_wpseo_metadesc', $meta_desc);
            update_post_meta($post_id, '_webmaven_meta_description', $meta_desc);
        }

        // Get the actual slug that was used (may differ if slug already existed)
        $post = get_post($post_id);

        $result = [
            'post_id' => $post_id,
            'post_slug' => $post->post_name,
            'post_url' => get_permalink($post_id),
            'edit_url' => get_edit_post_link($post_id),
        ];
        // Only reported when the caller opted into upsert, so the legacy
        // response shape stays byte-identical for everyone else.
        if ($upsert) {
            $result['updated'] = $upsert_updated;
        }
        // When WordPress last saved it, so a publish run again can tell an
        // edit made since (if_unmodified_since); and which of WordPress's
        // untouched sample pages it replaced in place.
        if ($upsert || $wm_page !== '') {
            $result['post_modified_gmt'] = (string) ($post->post_modified_gmt ?? '');
        }
        if ($replaced_default !== null) {
            $result['replaced_default'] = $replaced_default;
        }
        if ($candidate) {
            $result['candidate'] = true;
        }
        // Only in the connected-site mode: whether the content was saved as
        // a draft beside the owner's, and which post of theirs was left alone.
        if ($protect) {
            $result['saved_as_draft'] = $left_alone !== null;
            if ($left_alone !== null) {
                $result['left_alone'] = $left_alone;
            }
        }
        // Only when the caller sent a date or ai_generated (1.2.6), for the
        // same reason: what WordPress stored, so the caller can confirm it (a
        // plugin before 1.2.6 ignores both and answers without these keys).
        if ($dated) {
            $result['post_status'] = $post->post_status;
            $result['post_date'] = $post->post_date;
            $result['post_date_gmt'] = $post->post_date_gmt;
        }
        if (array_key_exists('ai_generated', $args)) {
            $result['ai_generated'] = $ai_generated;
        }
        return $result;
    }

    /**
     * A create_post date argument ('date' or 'date_gmt'): a real calendar
     * date and time as 'Y-m-d H:i:s', returned as given. null when absent,
     * empty, or WordPress's own "no date" (0000-00-00 00:00:00). Anything else
     * throws, so a bad date refuses the call instead of being ignored.
     * Pure function, tested on its own.
     */
    public static function post_date_arg($args, $key) {
        if (!is_array($args) || !array_key_exists($key, $args) || $args[$key] === null || $args[$key] === '') {
            return null;
        }
        $value = is_string($args[$key]) ? trim($args[$key]) : $args[$key];
        if ($value === '0000-00-00 00:00:00') {
            return null;
        }
        $parsed = is_string($value) ? \DateTime::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC')) : false;
        if (!$parsed || $parsed->format('Y-m-d H:i:s') !== $value || (int) $parsed->format('Y') < 1000) {
            $shown = is_scalar($value) ? (string) $value : gettype($value);
            throw new Exception("Invalid {$key} '{$shown}': expected a real date and time as 'Y-m-d H:i:s'" . ($key === 'date' ? ' in the site timezone' : ' in UTC')); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        return $value;
    }

    /**
     * A page's content cleaned as sanitize_llm_content cleans it:
     * [clean content, scripts kept]. This edition keeps no script a call
     * sends, so the second is always empty.
     */
    public function sanitize_page_content($content) {
        return [$this->sanitize_llm_content((string) $content), []];
    }

    /**
     * Rewrite a page's content in place the way create_post writes a
     * full-HTML page: sanitize_llm_content (the same kses allowlist, inline
     * scripts taken out), the _webmaven_fullhtml flag
     * and the AI marker. Status, slug and dates stay as they are. The content
     * is slashed for wp_update_post, so a backslash in it is kept. Used by
     * the edit engine's wm_page_update (capabilities/edit-operations.php).
     * $keep, when given, takes the cleaned content and answers what is
     * saved (the owner's blocks of a designed page put back: they are what
     * WordPress already stored, never cleaned again).
     *
     * @return int|\WP_Error The post id, or why WordPress refused the save.
     */
    public function rewrite_fullhtml_page($post_id, $content, $title = null, $keep = null) {
        $post_id = (int) $post_id;
        // The page's own <style> blocks go through unchanged; in WPMaven from
        // WordPress.org any other one refuses the write (WebMaven_Content_Gate::take_styles).
        $stored = $post_id > 0 ? get_post($post_id) : null;
        list($clean) = WebMaven_Content_Gate::keeping_styles_of($stored ? (string) $stored->post_content : '', function () use ($content) {
            return $this->sanitize_page_content($content);
        });
        if (is_callable($keep)) {
            $clean = (string) $keep($clean);
        }
        $data = [
            'ID' => $post_id,
            'post_content' => $clean,
        ];
        if ($title !== null) {
            // A title is text: saved below past WordPress's kses, so cleaned here.
            $data['post_title'] = sanitize_text_field((string) $title);
        }

        // The new content is cleaned and the owner's blocks kept are what
        // WordPress stored: neither goes through kses again (WebMaven_Content_Gate).
        $result = WebMaven_Content_Gate::save(function () use ($data) {
            return wp_update_post(wp_slash($data), true);
        });
        if (is_wp_error($result)) {
            return $result;
        }
        if (!$result) {
            return new \WP_Error('update_failed', 'The page could not be saved.');
        }

        update_post_meta($post_id, '_webmaven_fullhtml', 1);
        WebMaven_AI_Marking::mark_post($post_id);
        // The inline scripts taken out of the new content are dropped: this
        // edition runs no script a call sends.
        return $post_id;
    }

    public function update_post($args) {
        $id = isset($args['id']) && is_scalar($args['id']) ? (int) $args['id'] : 0;
        if ($id <= 0) {
            throw new Exception('Post ID is required for update');
        }
        $this->refuse_owners_post_if_protected($args, $id, 'edit');
        // Only a post, a page or a product, which the account may edit: never
        // a template, a changeset or another plugin's record.
        $post = self::allowed_post($id, 'edit_post');

        $post_data = ['ID' => $id];

        if (isset($args['title'])) $post_data['post_title'] = sanitize_text_field($args['title']);
        if (isset($args['content'])) {
            // A <style> block the post already holds goes through unchanged;
            // in WPMaven from WordPress.org any other one refuses the write
            // (WebMaven_Content_Gate::take_styles).
            $content = is_scalar($args['content']) ? (string) $args['content'] : '';
            $post_data['post_content'] = WebMaven_Content_Gate::keeping_styles_of((string) ($post->post_content ?? ''), function () use ($content) {
                return $this->sanitize_llm_content($content);
            });
        }
        if (isset($args['status'])) {
            $post_data['post_status'] = self::remote_post_status($args['status'], self::WRITE_STATUSES);
            if ($post_data['post_status'] !== $post->post_status) {
                self::check_can_write_type((string) $post->post_type, $post_data['post_status']);
            }
        }
        if (isset($args['excerpt'])) $post_data['post_excerpt'] = sanitize_textarea_field($args['excerpt']);

        // Meta input: WPMaven's own fields and the SEO plugins' only, never
        // another plugin's data (a page builder's layout, a form's settings).
        $meta_refused = [];
        if (!empty($args['meta_input']) && is_array($args['meta_input'])) {
            $post_data['meta_input'] = self::clean_post_meta(self::allowed_post_meta($args['meta_input'], $meta_refused));
        }

        // The fields given are cleaned above; a field not given (a status-only
        // update) stays exactly as stored (WebMaven_Content_Gate).
        $post_id = WebMaven_Content_Gate::save(function () use ($post_data) {
            return wp_update_post(wp_slash($post_data));
        });

        if (is_wp_error($post_id)) {
            throw new Exception('Failed to update post: ' . $post_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Keep the full-HTML flag in sync when content is (re)written, so edited
        // pages also skip wpautop. No-op for title/status-only updates.
        if (isset($args['content'])) {
            update_post_meta($post_id, '_webmaven_fullhtml', 1);
            // The agent (re)wrote the content: (re)stamp the AI marker too.
            WebMaven_AI_Marking::mark_post($post_id);
        }

        // Update individual meta fields if provided separately (the same keys).
        if (!empty($args['meta']) && is_array($args['meta'])) {
            foreach (self::allowed_post_meta($args['meta'], $meta_refused) as $key => $value) {
                update_post_meta($post_id, $key, is_scalar($value) ? sanitize_text_field((string) $value) : '');
            }
        }

        $out = [
            'post_id' => $post_id,
            'post_url' => get_permalink($post_id),
            'edit_url' => get_edit_post_link($post_id)
        ];
        // Only when a field was left out, so every other answer keeps its shape.
        if ($meta_refused) {
            $out['meta_refused'] = array_values(array_unique($meta_refused));
        }
        return $out;
    }

    /**
     * The meta fields update_post may write (POST_META_KEYS and the SEO
     * plugins' fields), the others named in $refused. A fixed list.
     */
    /**
     * The values of meta fields allowed_post_meta let through, cleaned: those
     * of WPMaven's own and the SEO plugins' fields with clean_value (a share
     * image address stays an address).
     * given.
     */
    private static function clean_post_meta(array $meta): array {
        $seo = class_exists('WebMaven_SEO_Fields') ? WebMaven_SEO_Fields::meta_keys() : [];
        foreach ($meta as $key => $value) {
            if (in_array($key, self::POST_META_KEYS, true) || in_array($key, $seo, true)) {
                $meta[$key] = self::clean_value($value);
            }
        }
        return $meta;
    }

    public static function allowed_post_meta(array $meta, array &$refused): array {
        $seo = class_exists('WebMaven_SEO_Fields') ? WebMaven_SEO_Fields::meta_keys() : [];
        $out = [];
        foreach ($meta as $key => $value) {
            $key = is_string($key) ? $key : '';
            if ($key === '') {
                continue;
            }
            if (in_array($key, self::POST_META_KEYS, true) || in_array($key, $seo, true)) {
                $out[$key] = $value;
            } else {
                $refused[] = $key;
            }
        }
        return $out;
    }

    public function delete_post($args) {
        $id = isset($args['id']) && is_scalar($args['id']) ? (int) $args['id'] : 0;
        if ($id <= 0) {
            throw new Exception('Post ID is required for deletion');
        }
        $this->refuse_owners_post_if_protected($args, $id, 'delete');
        $post = self::allowed_post($id, 'delete_post', 'delete');

        // To the trash, never deleted for good (a call's "force" is not read):
        // the owner brings it back from the Trash, and WordPress empties it.
        if ((string) $post->post_status === 'trash') {
            return ['deleted' => true, 'trashed' => true, 'post_id' => $id];
        }
        if (!self::trash_is_on()) {
            throw new Exception(self::TRASH_DISABLED); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        // WordPress saves the post again on its way to the trash: its content stays as stored.
        $result = WebMaven_Content_Gate::save(function () use ($id) {
            return wp_trash_post($id);
        });

        if (!$result) {
            throw new Exception('Failed to move the post to the trash');
        }

        return ['deleted' => true, 'trashed' => true, 'post_id' => $id];
    }
    
    /**
     * The post types a listing asks for, as the generic commands may read
     * them: 'any' (or nothing) is every searchable type on the list, a type
     * or a list of types keeps those on the list. Throws when none is.
     */
    public static function readable_post_types($asked, $default = 'post'): array {
        $asked = $asked === null || $asked === '' || $asked === [] ? $default : $asked;
        if ($asked === 'any') {
            $types = function_exists('get_post_types') ? array_values((array) get_post_types(['exclude_from_search' => false])) : self::POST_TYPES;
        } else {
            $types = array_map(function ($type) {
                return is_scalar($type) ? sanitize_key((string) $type) : '';
            }, is_array($asked) ? array_values($asked) : [$asked]);
        }
        $types = array_values(array_unique(array_filter($types, [__CLASS__, 'post_type_allowed'])));
        if (!$types) {
            throw new Exception('WPMaven lists posts, pages and products only.');
        }
        return $types;
    }

    /** Whether the current user (WPMaven's account during a call) may read this row of a listing. */
    private static function row_readable($row): bool {
        $id = is_object($row) ? (int) ($row->ID ?? 0) : (is_scalar($row) ? (int) $row : 0);
        return $id > 0 && (!function_exists('current_user_can') || current_user_can('read_post', $id));
    }

    public function get_posts($args) {
        $query_args = [
            'post_type' => self::readable_post_types($args['post_type'] ?? 'post'),
            'post_status' => self::remote_post_status($args['status'] ?? 'publish', self::READ_STATUSES),
            'numberposts' => intval($args['number'] ?? 10),
            'fields' => self::query_arg($args['fields'] ?? 'all')
        ];

        if (isset($args['date_query'])) {
            $query_args['date_query'] = self::clean_value($args['date_query']);
        }

        // Each row the account may read only, as WordPress's own lists show them.
        $posts = array_values(array_filter(get_posts($query_args), [__CLASS__, 'row_readable']));

        // A page password is a secret like any other (2026-09-22): the rows
        // came back as WP_Post objects with post_password in the clear. Each
        // row now says whether the post is protected, never the password.
        $posts = array_map([__CLASS__, 'redact_post_row'], $posts);

        return [
            'posts' => $posts,
            'count' => count($posts)
        ];
    }

    /**
     * One post row as it may leave the site: a WP_Post (or any object) as
     * its public fields, post_password replaced by "[redacted]" when set,
     * and a password_protected flag beside it. Ids and other scalars pass.
     */
    public static function redact_post_row($post) {
        if (is_object($post)) {
            $post = get_object_vars($post);
        }
        if (!is_array($post)) {
            return $post;
        }
        if (array_key_exists('post_password', $post)) {
            $protected = is_string($post['post_password']) && $post['post_password'] !== '';
            $post['post_password'] = $protected ? WebMaven_User_Secrets::REDACTED : '';
            $post['password_protected'] = $protected;
        }
        return $post;
    }

    // ===== TAXONOMY OPERATIONS =====

    public function create_taxonomy_term($args, $taxonomy) {
        if (empty($args['name'])) {
            throw new \Exception('Term name is required');
        }

        $name = sanitize_text_field($args['name']);
        $term_args = [];
        if (!empty($args['description'])) $term_args['description'] = sanitize_text_field($args['description']);
        if (!empty($args['slug']) && is_scalar($args['slug'])) $term_args['slug'] = sanitize_title((string) $args['slug']);
        if (!empty($args['parent'])) $term_args['parent'] = intval($args['parent']);

        // Check if it already exists
        $existing = term_exists($name, $taxonomy);
        if ($existing) {
            $term_id = is_array($existing) ? $existing['term_id'] : $existing;
            return [
                'term_id' => (int) $term_id,
                'name' => $name,
                'taxonomy' => $taxonomy,
                'already_existed' => true,
            ];
        }

        $result = wp_insert_term($name, $taxonomy, $term_args);

        if (is_wp_error($result)) {
            throw new \Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        return [
            'term_id' => (int) $result['term_id'],
            'name' => $name,
            'taxonomy' => $taxonomy,
            'already_existed' => false,
        ];
    }

    public function get_taxonomy_terms($taxonomy, $args = []) {
        $query_args = [
            'taxonomy' => $taxonomy,
            'hide_empty' => !empty($args['hide_empty']),
            'number' => absint($args['number'] ?? 100),
            'orderby' => self::query_arg($args['orderby'] ?? 'name'),
            'order' => self::query_arg($args['order'] ?? 'ASC'),
        ];

        if (!empty($args['search'])) {
            $query_args['search'] = sanitize_text_field($args['search']);
        }

        $terms = get_terms($query_args);

        if (is_wp_error($terms)) {
            throw new \Exception($terms->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        $result = [];
        foreach ($terms as $term) {
            $result[] = [
                'term_id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
                'description' => $term->description,
                'count' => $term->count,
                'parent' => $term->parent,
            ];
        }

        return [
            'terms' => $result,
            'count' => count($result),
            'taxonomy' => $taxonomy,
        ];
    }

    // ===== FEATURED IMAGE =====

    public function set_featured_image_command($args) {
        if (empty($args['post_id'])) {
            throw new \Exception('post_id is required');
        }

        $post_id = intval($args['post_id']);
        self::allowed_post($post_id, 'edit_post');

        if (!empty($args['image_id'])) {
            // Set by attachment ID
            $result = set_post_thumbnail($post_id, intval($args['image_id']));
        } elseif (!empty($args['image_url'])) {
            // Download from URL and set
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $image_url = is_scalar($args['image_url']) ? esc_url_raw((string) $args['image_url']) : '';
            $attachment_id = media_sideload_image($image_url, $post_id, '', 'id');
            if (is_wp_error($attachment_id)) {
                throw new \Exception('Failed to download image: ' . $attachment_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
            $result = set_post_thumbnail($post_id, $attachment_id);
        } else {
            throw new \Exception('image_id or image_url is required');
        }

        if (!$result) {
            throw new \Exception('Failed to set featured image');
        }

        return [
            'success' => true,
            'post_id' => $post_id,
            'thumbnail_id' => get_post_thumbnail_id($post_id),
        ];
    }

    // ===== COMMENT OPERATIONS =====

    public function get_comments_command($args) {
        $query_args = [
            'number' => absint($args['number'] ?? 20),
            'status' => self::query_arg($args['status'] ?? 'approve', 'sanitize_key'),
            'orderby' => self::query_arg($args['orderby'] ?? 'comment_date_gmt'),
            'order' => self::query_arg($args['order'] ?? 'DESC'),
        ];

        if (isset($args['post_id'])) {
            $query_args['post_id'] = intval($args['post_id']);
        }
        if (isset($args['search'])) {
            $query_args['search'] = sanitize_text_field($args['search']);
        }
        if (isset($args['type'])) {
            $query_args['type'] = sanitize_text_field($args['type']);
        }

        $comments = get_comments($query_args);

        $result = [];
        foreach ($comments as $comment) {
            $result[] = [
                'id' => $comment->comment_ID,
                'post_id' => $comment->comment_post_ID,
                'post_title' => get_the_title($comment->comment_post_ID),
                'author' => $comment->comment_author,
                'author_email' => $comment->comment_author_email,
                'content' => $comment->comment_content,
                'date' => $comment->comment_date,
                'status' => wp_get_comment_status($comment),
                'parent' => $comment->comment_parent,
            ];
        }

        return [
            'comments' => $result,
            'count' => count($result),
        ];
    }

    public function update_comment_command($args) {
        if (empty($args['comment_id'])) {
            throw new \Exception('comment_id is required');
        }

        $comment_data = ['comment_ID' => intval($args['comment_id'])];
        WebMaven_Remote_Caps::check('edit_comment', 'change comment ' . $comment_data['comment_ID'], $comment_data['comment_ID']);

        $status = isset($args['status']) ? sanitize_key($args['status']) : '';
        if ($status !== '') {
            $status_map = [
                'approve' => 1,
                'approved' => 1,
                'hold' => 0,
                'pending' => 0,
                'spam' => 'spam',
                'trash' => 'trash',
            ];
            $comment_data['comment_approved'] = $status_map[$status] ?? $status;
        }
        if (isset($args['content'])) {
            $comment_data['comment_content'] = wp_kses_post(is_scalar($args['content']) ? (string) $args['content'] : '');
        }

        // WordPress filters the whole stored comment again on any update (a
        // status change too): the new text is cleaned above, the rest stays.
        $result = WebMaven_Content_Gate::save(function () use ($comment_data) {
            return wp_update_comment($comment_data);
        });

        if (is_wp_error($result)) {
            throw new \Exception($result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        return ['success' => true, 'comment_id' => $comment_data['comment_ID']];
    }

    public function delete_comment_command($args) {
        if (empty($args['comment_id'])) {
            throw new \Exception('comment_id is required');
        }

        $comment_id = intval($args['comment_id']);
        WebMaven_Remote_Caps::check('edit_comment', 'delete comment ' . $comment_id, $comment_id);
        // To the trash, never deleted for good (a call's "force" is not read).
        $comment = get_comment($comment_id);
        if ($comment && (string) $comment->comment_approved === 'trash') {
            return ['success' => true, 'trashed' => true, 'comment_id' => $comment_id];
        }
        if (!self::trash_is_on()) {
            throw new \Exception(self::TRASH_DISABLED); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $result = wp_trash_comment($comment_id);

        if (!$result) {
            throw new \Exception('Failed to move the comment to the trash');
        }

        return ['success' => true, 'trashed' => true, 'comment_id' => $comment_id];
    }

    // ===== USER OPERATIONS =====

    
    
    public function get_users($args) {
        // Never return user_pass, user_activation_key or session tokens,
        // whatever `fields` asks for (2026-09-22). Fetch
        // full objects so `roles` is available, then project every row through
        // the safe redactor before it can be json_encode'd back to the API.
        // This edition lists the site's administrators only (what the
        // service checks: the hashes of their logins), never WPMaven's own
        // account.
        $roles = self::LISTED_USER_ROLES;
        $asked = self::query_arg($args['role'] ?? '');
        $query_args = [
            'number' => intval($args['number'] ?? 10),
            'fields' => 'all',
            // A role off the list reads as the list's: nothing else is listed.
            'role__in' => (is_string($asked) && $asked !== '' && in_array($asked, $roles, true)) ? [$asked] : $roles,
        ];
        if (class_exists('WebMaven_Service_Account') && WebMaven_Service_Account::stored_id() > 0) {
            $query_args['exclude'] = [WebMaven_Service_Account::stored_id()]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- one user (WPMaven's own account) left out of a short list of administrators
        }

        $users = get_users($query_args);
        $safe = array_map(function ($user) {
            $row = WebMaven_User_Secrets::redact_user($user);
            // The login stays on the site: its hash stands in for it.
            $row['login_hash'] = WebMaven_User_Secrets::login_hash((string) ($row['user_login'] ?? ''));
            unset($row['user_login']);
            return $row;
        }, (array) $users);

        // An explicit (safe) fields subset narrows the projection (asking for
        // user_login answers login_hash); 'all' or no fields returns every
        // listed field. The users' email addresses are not listed: they stay
        // on the site.
        $asked_fields = WebMaven_User_Secrets::safe_fields_subset(self::query_arg($args['fields'] ?? 'all'));
        if (in_array('user_login', $asked_fields, true)) {
            $asked_fields[] = 'login_hash';
        }
        $subset = array_values(array_intersect(self::LISTED_USER_FIELDS, $asked_fields));
        if (!$subset) {
            $subset = self::LISTED_USER_FIELDS;
        }
        $safe = array_map(function ($row) use ($subset) {
            $out = [];
            foreach ($subset as $field) {
                if (array_key_exists($field, $row)) {
                    $out[$field] = $row[$field];
                }
            }
            return $out;
        }, $safe);

        return [
            'users' => array_values($safe),
            'count' => count($safe),
        ];
    }

    // ===== PLUGIN OPERATIONS =====
    

    /** Whether this WordPress meets a plugin's "Requires at least". */
    /** The WordPress version this site runs. */
    public static function current_wp_version() {
        global $wp_version;
        if (is_string($wp_version) && $wp_version !== '') {
            return $wp_version;
        }
        return function_exists('get_bloginfo') ? (string) get_bloginfo('version') : '';
    }

    public static function wp_version_ok($required) {
        $required = trim((string) $required);
        if ($required === '') {
            return true;
        }
        if (function_exists('is_wp_version_compatible')) {
            return (bool) is_wp_version_compatible($required);
        }
        return version_compare(self::current_wp_version(), $required, '>=');
    }

    /** Whether this PHP meets a plugin's "Requires PHP". */
    public static function php_version_ok($required) {
        $required = trim((string) $required);
        if ($required === '') {
            return true;
        }
        if (function_exists('is_php_version_compatible')) {
            return (bool) is_php_version_compatible($required);
        }
        return version_compare(PHP_VERSION, $required, '>=');
    }

    /**
     * Find the main plugin file for a given slug
     */
    public function find_plugin_file($slug) {
        $plugins = get_plugins();
        foreach ($plugins as $file => $data) {
            // Check if plugin file starts with the slug directory
            if (strpos($file, $slug . '/') === 0) {
                return $file;
            }
        }
        return null;
    }

    
    
    
    public function get_plugins($args) {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        
        $plugins = get_plugins();
        $active_plugins = get_option('active_plugins', []);
        
        $plugin_list = [];
        foreach ($plugins as $plugin_file => $plugin_data) {
            $plugin_list[] = [
                'file' => $plugin_file,
                'name' => $plugin_data['Name'],
                'version' => $plugin_data['Version'],
                'active' => in_array($plugin_file, $active_plugins),
                'description' => $plugin_data['Description']
            ];
        }
        
        return [
            'plugins' => $plugin_list,
            'count' => count($plugin_list),
            'active_count' => count($active_plugins)
        ];
    }

    // ===== OPTION OPERATIONS =====
    
    public function update_option($args) {
        // Support both parameter naming conventions
        $option = $args['option'] ?? $args['option_name'] ?? null;
        // The name as the guards below and WordPress then read it; never
        // lowercased, since WordPress's own names keep their case (WPLANG).
        $option = is_scalar($option) ? sanitize_text_field((string) $option) : '';
        $value = $args['value'] ?? $args['option_value'] ?? null;

        if (!$option || !isset($value)) {
            throw new Exception('Option name and value are required');
        }

        // Security: the core options that could compromise the site (one
        // list for every option command, see CORE_PROTECTED_OPTIONS).
        if (WebMaven_Self_Protect::is_core_protected_option($option)) {
            throw new Exception('Cannot modify protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // WPMaven's connection and hosting options, and the plugin-state
        // options that keep it active (edge key + primary host: only
        // set_edge_config writes them).
        if (WebMaven_Self_Protect::is_protected_option($option)) {
            throw new Exception('Cannot modify protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // The store currency relabels every price: only the Store currency
        // setting changes it (2026-09-30).
        if (WebMaven_Self_Protect::is_store_currency_option($option)) {
            throw new Exception(WebMaven_Self_Protect::STORE_CURRENCY_REFUSAL); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Only the options on WPMaven's list; another plugin's answer REQUIRES_AGENT.
        WebMaven_Option_Allowlist::check($option);

        $value = self::clean_option_value($option, $value);

        $result = update_option($option, $value);

        return ['updated' => $result, 'option' => $option, 'value' => $value];
    }
    
    public function get_option($args) {
        if (!isset($args['option'])) {
            throw new Exception('Option name is required');
        }
        $option = is_scalar($args['option']) ? sanitize_text_field((string) $args['option']) : '';
        if ($option === '') {
            throw new Exception('Option name is required');
        }
        
        // The edge key is a secret: no generic read of the edge options.
        if (WebMaven_Hosting::is_edge_option($option)) {
            throw new Exception('Cannot read protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Auth-related options (2026-09-22): the plugin's own OAuth credentials
        // and tokens (webmaven_wp_*) and the core secret keys/salts must never
        // be read back to the API. The write side already refuses webmaven_wp_;
        // this closes the read side too.
        if (WebMaven_User_Secrets::is_secret_option($option)) {
            throw new Exception('Cannot read protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Only the settings WPMaven works with (WebMaven_Option_Allowlist::readable):
        // another plugin's option answers REQUIRES_AGENT.
        if (!WebMaven_Option_Allowlist::readable($option)) {
            throw new WebMaven_Requires_Agent(WebMaven_Option_Allowlist::read_refusal($option)); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        $default = self::clean_value($args['default'] ?? false);
        $value = get_option($option, $default);

        // Every other secret stays on the site too (2026-09-22): a
        // secret-named option comes back as "[redacted]", and so do the
        // secret fields and secret-shaped strings inside any other value
        // (woocommerce_stripe_settings keeps "enabled", loses "secret_key").
        // The caller's own default passes untouched, so "not set" still reads
        // as not set.
        $redacted = 0;
        if ($value !== $default) {
            $value = WebMaven_User_Secrets::redact_option_value($option, $value, $redacted);
        }

        $out = ['option' => $option, 'value' => $value];
        if ($redacted > 0) {
            $out['redacted'] = $redacted;
        }
        return $out;
    }
    
    public function delete_option($args) {
        if (!isset($args['option'])) {
            throw new Exception('Option name is required');
        }
        $option = is_scalar($args['option']) ? sanitize_text_field((string) $args['option']) : '';

        // The same core options update_option refuses: deleting siteurl,
        // admin_email, a salt or the roles option is no safer than writing it.
        if (WebMaven_Self_Protect::is_core_protected_option($option)) {
            throw new Exception('Cannot modify protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        if (WebMaven_Self_Protect::is_protected_option($option)) {
            throw new Exception('Cannot modify protected option: ' . $option); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        if (WebMaven_Self_Protect::is_store_currency_option($option)) {
            throw new Exception(WebMaven_Self_Protect::STORE_CURRENCY_REFUSAL); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // Only the options on WPMaven's list; another plugin's answer REQUIRES_AGENT.
        WebMaven_Option_Allowlist::check($option);

        $result = delete_option($option);

        return ['deleted' => $result, 'option' => $option];
    }

    /**
     * Set the static front page (show_on_front=page + page_on_front=ID).
     * Accepts { page_id } | { slug } | { title }. Mirrors webhook_set_homepage
     * so the agent's `execute_command(set_homepage)` calls work.
     */
    public function set_homepage($args) {
        $page_id = isset($args['page_id']) ? (int) $args['page_id'] : 0;
        $slug = isset($args['slug']) ? sanitize_title((string) $args['slug']) : '';
        $title = isset($args['title']) ? sanitize_text_field((string) $args['title']) : '';

        if (!$page_id && $slug) {
            $page = self::page_by_path($slug);
            if ($page) $page_id = (int) $page->ID;
        }
        if (!$page_id && $title) {
            // WP_Query's title argument: the oldest page with exactly this title.
            $found = get_posts([
                'post_type' => 'page',
                'title' => $title,
                'post_status' => ['publish', 'draft', 'private'],
                'numberposts' => 1,
                'orderby' => 'ID',
                'order' => 'ASC',
                'fields' => 'ids',
                // Every language's pages: Polylang otherwise lists one.
                'lang' => '',
            ]);
            if ($found) $page_id = (int) $found[0];
        }
        if (!$page_id) {
            throw new Exception('page_id, slug, or title required to set homepage');
        }
        $page = get_post($page_id);
        if (!$page || $page->post_type !== 'page' || $page->post_status === 'trash') {
            throw new Exception("Page {$page_id} not found"); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        $this->refuse_owners_post_if_protected($args, $page_id, 'make the homepage of');
        // The front page and the posts page are the site's look; the page itself is changed too.
        WebMaven_Remote_Caps::check('edit_theme_options', 'choose the site\'s home page');
        WebMaven_Remote_Caps::check('edit_post', 'make page ' . (int) $page_id . ' the site\'s home page', (int) $page_id);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $page_id);
        return [
            'show_on_front' => 'page',
            'page_on_front' => $page_id,
            'page_title' => get_the_title($page_id),
            'permalink' => get_permalink($page_id),
        ];
    }

    /**
     * A connected site's first build (protect_existing, 2026-09-22): a page
     * or post without WPMaven's AI marker is the owner's, and the build never
     * edits, deletes or repurposes it (homepage, posts page). The API sends
     * the flag on every content action of that build; without it (a hosted
     * build, any later owner-approved change) nothing here changes.
     */
    private function refuse_owners_post_if_protected($args, $post_id, $verb) {
        if (empty($args['protect_existing'])) {
            return;
        }
        $post_id = (int) $post_id;
        if ($post_id > 0 && class_exists('WebMaven_AI_Marking') && WebMaven_AI_Marking::is_ai_generated($post_id)) {
            return;
        }
        throw new Exception("This page or post (#{$post_id}) is the owner's, not one WPMaven made: the first build leaves it alone and does not {$verb} it. Ask for the change after the build, so the owner can approve it."); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
    }

    /**
     * Set the page that displays blog posts. Accepts { page_id } or { slug }.
     */
    public function set_page_for_posts($args) {
        $page_id = isset($args['page_id']) ? (int) $args['page_id'] : 0;
        $slug = isset($args['slug']) ? sanitize_title((string) $args['slug']) : '';
        if (!$page_id && $slug) {
            $page = self::page_by_path($slug);
            if ($page) $page_id = (int) $page->ID;
        }
        if (!$page_id) {
            throw new Exception('page_id or slug required');
        }
        $target = get_post($page_id);
        if (!$target || $target->post_type !== 'page') {
            throw new Exception('page_for_posts target must be an existing page');
        }
        $this->refuse_owners_post_if_protected($args, $page_id, 'make the posts page of');
        // The front page and the posts page are the site's look; the page itself is changed too.
        WebMaven_Remote_Caps::check('edit_theme_options', 'choose the site\'s posts page');
        WebMaven_Remote_Caps::check('edit_post', 'make page ' . (int) $page_id . ' the site\'s posts page', (int) $page_id);
        if ((int) get_option('page_on_front') === $page_id) {
            throw new Exception('page_for_posts cannot be the same as the front page');
        }
        update_option('page_for_posts', $page_id);
        // Only flip to a static front when one actually exists, else the
        // homepage goes blank (show_on_front='page' + page_on_front=0).
        if (get_option('show_on_front') !== 'page' && (int) get_option('page_on_front') > 0) {
            update_option('show_on_front', 'page');
        }
        return ['page_for_posts' => (int) $page_id, 'show_on_front' => get_option('show_on_front')];
    }

    /**
     * Several options at once, each through the same checks as update_option.
     */
    public function batch_update_options($args) {
        $options = is_array($args['options'] ?? null) ? $args['options'] : [];
        $delete_transients = is_array($args['delete_transients'] ?? null) ? $args['delete_transients'] : [];

        if (empty($options) && empty($delete_transients)) {
            return [
                'success' => true,
                'options_updated' => 0,
                'transients_deleted' => 0,
                'message' => 'No options or transients to process'
            ];
        }

        $updated_options = [];
        $failed_options = [];
        $deleted_transients = [];

        // Process options
        foreach ($options as $opt) {
            $option_name = is_array($opt) && isset($opt['name']) && is_scalar($opt['name']) ? sanitize_text_field((string) $opt['name']) : '';
            $option_value = is_array($opt) ? ($opt['value'] ?? null) : null;

            if (empty($option_name)) {
                continue;
            }

            // Skip the core options (CORE_PROTECTED_OPTIONS and the roles
            // option). active_plugins and uninstall_plugins are plugin state,
            // refused just below; rewrite_rules and the other addresses are
            // off WPMaven's list (REQUIRES_AGENT).
            if (WebMaven_Self_Protect::is_core_protected_option($option_name)) {
                $failed_options[] = [
                    'name' => $option_name,
                    'error' => 'Protected option cannot be modified'
                ];
                continue;
            }

            // Skip webmaven internal options (and the edge options, which
            // only set_edge_config writes)
            if (WebMaven_Self_Protect::is_protected_option($option_name)) {
                $failed_options[] = [
                    'name' => $option_name,
                    'error' => 'Internal option cannot be modified'
                ];
                continue;
            }

            // The store currency: only the Store currency setting changes it.
            if (WebMaven_Self_Protect::is_store_currency_option($option_name)) {
                $failed_options[] = [
                    'name' => $option_name,
                    'error' => WebMaven_Self_Protect::STORE_CURRENCY_REFUSAL
                ];
                continue;
            }

            // Only the options on WPMaven's list; another plugin's answer REQUIRES_AGENT.
            if (!WebMaven_Option_Allowlist::allows($option_name)) {
                $failed_options[] = [
                    'name' => $option_name,
                    'error' => WebMaven_Option_Allowlist::refusal($option_name),
                    'code' => WebMaven_Requires_Agent::CODE,
                ];
                continue;
            }
            // And only with the capability WordPress's own screen for it asks.
            $cap = WebMaven_Option_Allowlist::capability($option_name);
            if (function_exists('current_user_can') && !current_user_can($cap)) {
                $failed_options[] = [
                    'name' => $option_name,
                    'error' => 'WPMaven\'s account may not change the setting "' . $option_name . '" on this site (WordPress asks for the ' . $cap . ' capability, which its role does not have).',
                    'code' => WebMaven_Remote_Caps::NOT_ALLOWED,
                ];
                continue;
            }

            $option_value = self::clean_option_value($option_name, $option_value);

            // Handle different value types
            if (is_array($option_value) || is_object($option_value)) {
                // For complex values, store as-is (WordPress will serialize)
                $result = update_option($option_name, $option_value);
            } else {
                $result = update_option($option_name, $option_value);
            }

            if ($result) {
                $updated_options[] = $option_name;
            }
        }

        // Delete transients: WPMaven's own caches only, never another
        // plugin's. Its bookkeeping (the webhook replay nonces, the
        // idempotency keys) asks the same list as an option write, by its
        // bare name and by the row WordPress stores it in.
        $failed_transients = [];
        foreach ($delete_transients as $transient) {
            if (empty($transient) || !is_scalar($transient)) {
                continue;
            }
            $transient = sanitize_text_field((string) $transient);
            if ($transient === '') {
                continue;
            }
            if (WebMaven_Self_Protect::is_protected_option($transient)
                || WebMaven_Self_Protect::is_protected_option('_transient_' . $transient)) {
                $failed_transients[] = [
                    'name' => $transient,
                    'error' => 'Internal transient cannot be deleted'
                ];
                continue;
            }
            if (!self::is_own_transient($transient)) {
                $failed_transients[] = [
                    'name' => $transient,
                    'error' => 'WPMaven from WordPress.org deletes only its own cached data, never another plugin\'s.',
                    'code' => WebMaven_Requires_Agent::CODE,
                ];
                continue;
            }
            $deleted = delete_transient($transient);
            if ($deleted) {
                $deleted_transients[] = $transient;
            }
        }

        return [
            'success' => true,
            'options_updated' => count($updated_options),
            'options_updated_list' => $updated_options,
            'options_failed' => count($failed_options),
            'options_failed_list' => $failed_options,
            'transients_deleted' => count($deleted_transients),
            'transients_deleted_list' => $deleted_transients,
            'transients_failed' => count($failed_transients),
            'transients_failed_list' => $failed_transients,
        ];
    }

    // ===== MEDIA OPERATIONS =====
    
    public function delete_file($args) {
        $id = isset($args['id']) && is_scalar($args['id']) ? (int) $args['id'] : 0;
        if ($id <= 0) {
            throw new Exception('File ID is required');
        }
        
        if (!current_user_can('delete_posts')) {
            throw new Exception('Insufficient permissions to delete files');
        }
        WebMaven_Remote_Caps::check('delete_post', 'delete file ' . $id, $id);
        // A file a page, a post, a product or the site's look still uses is
        // never deleted (media_delete's check): its sentence says where.
        if (class_exists('WebMaven_Media_Usage')) {
            $uses = WebMaven_Media_Usage::fresh_uses([$id])['uses'][$id] ?? [];
            if ($uses) {
                throw new Exception('IN_USE: ' . WebMaven_Media_Usage::in_use_sentence($id, count($uses))); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
        }

        $result = wp_delete_attachment($id, !empty($args['force']) && rest_sanitize_boolean($args['force']));
        
        if (!$result) {
            throw new Exception('Failed to delete file');
        }
        
        return ['deleted' => true, 'file_id' => $id];
    }
    
    public function get_files($args) {
        $query_args = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'numberposts' => intval($args['number'] ?? 20),
            'post_mime_type' => self::query_arg($args['mime_type'] ?? '')
        ];
        
        $files = get_posts($query_args);
        
        $file_list = [];
        foreach ($files as $file) {
            $file_list[] = [
                'id' => $file->ID,
                'title' => $file->post_title,
                'url' => wp_get_attachment_url($file->ID),
                'mime_type' => $file->post_mime_type,
                'date' => $file->post_date
            ];
        }
        
        return [
            'files' => $file_list,
            'count' => count($file_list)
        ];
    }

    // ===== SYSTEM OPERATIONS =====
    
    public function get_system_info($args) {
        global $wp_version, $wpdb;
        
        return [
            'wordpress_version' => $wp_version,
            'php_version' => PHP_VERSION,
            'mysql_version' => $wpdb->db_version(),
            'theme' => get_stylesheet(),
            'active_plugins' => get_option('active_plugins', []),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size')
        ];
    }
    
    /**
     * Clears what a change leaves cached: the options WordPress keeps in its
     * object cache, and the page caches of the caching plugins it knows
     * (WebMaven_Cap_Edit_Operations::purge_all_caches). Never the whole
     * object cache: with a persistent one that would drop every transient
     * (the signed calls' replay protection among them) and, on a shared one,
     * other sites' entries. The transients in the database stay: they are
     * rows of the options table, and this edition runs no raw SQL write.
     */
    public function clear_cache($args) {
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
        if (class_exists('WebMaven_Cap_Edit_Operations')) {
            WebMaven_Cap_Edit_Operations::purge_all_caches();
        }
        return ['cache_cleared' => true, 'transients_cleared' => false];
    }

    /** Whether a transient is one of WPMaven's own caches (webmaven_*, wpmaven_*). */
    public static function is_own_transient($name): bool {
        return is_string($name) && preg_match('/^(?:webmaven|wpmaven)_[a-z0-9_-]+$/i', $name) === 1;
    }

    /** Set once the leftover wpai_backup_* options no longer autoload. */
    const LEGACY_BACKUPS_DONE_OPTION = 'webmaven_wp_legacy_backups_autoload_off';

    /**
     * Once, on the first request after the plugin update (hooked on init):
     * the wpai_backup_* options the retired backup_database wrote hold a copy
     * of the whole database and were autoloaded, so every page load read them
     * into memory. They are set to autoload off, NOT deleted (the owner may
     * still want the data), and a flag records that it is done. Returns the
     * number of options changed, or null when it had already run.
     */
    public static function retire_legacy_backup_options() {
        if (get_option(self::LEGACY_BACKUPS_DONE_OPTION)) {
            return null;
        }
        global $wpdb;
        $names = (array) $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the backup options an older release wrote, found by the prefix of their names, which get_option cannot list; read once, on the first request after the update
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like('wpai_backup_') . '%'
        ));
        if (!empty($names)) {
            // One query, and it refreshes the caches (WordPress 6.4 and later).
            wp_set_option_autoload_values(array_fill_keys($names, false));
        }
        update_option(self::LEGACY_BACKUPS_DONE_OPTION, 1, true);
        return count($names);
    }
    
    // ===== THEME OPERATIONS =====
    
    
    
    
    public function wp_get_themes($args) {
        $themes = wp_get_themes();
        $active_theme = wp_get_theme();
        
        $themes_list = [];
        foreach ($themes as $slug => $theme) {
            $themes_list[] = [
                'slug' => $slug,
                'name' => $theme->get('Name'),
                'version' => $theme->get('Version'),
                'description' => $theme->get('Description'),
                'author' => $theme->get('Author'),
                'active' => $theme->get_stylesheet() === $active_theme->get_stylesheet()
            ];
        }
        
        return [
            'themes' => $themes_list,
            'count' => count($themes_list),
            'active_theme' => $active_theme->get_stylesheet()
        ];
    }

    // ===== MENU OPERATIONS =====
    
    /**
     * Create (or upsert) a navigation menu.
     * Upsert-by-name is the standing behavior: an existing menu with the same
     * name has its items replaced and the location assignment re-pointed. The
     * optional `upsert` flag other create_* handlers take is therefore
     * accepted here for driver symmetry but changes nothing.
     */
    public function create_menu($args) {
        if (empty($args['name'])) {
            throw new Exception('name parameter is required');
        }
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the site\'s menus');

        $name = sanitize_text_field($args['name']);
        // Each item's fields are cleaned once, here: the page lookups, the
        // log lines and the answer below all read the cleaned item.
        $items = is_array($args['items'] ?? null) ? array_map([__CLASS__, 'clean_menu_item'], $args['items']) : [];
        $location = isset($args['location']) ? sanitize_text_field($args['location']) : null;
        // A connected site (the owner's existing WordPress, 2026-09-22): a
        // menu of theirs that happens to share the planned name keeps every
        // item. "Theirs" is a menu with any item WPMaven did not mark; the
        // planned menu is created under "<name> (WPMaven)" instead, and the
        // answer names the menu left alone. Hosted, fresh sites keep the
        // upsert-by-name (protect_existing is not sent).
        $protect = !empty($args['protect_existing']);
        $menu_left_alone = null;

        // Check if menu already exists
        $existing_menu = wp_get_nav_menu_object($name);
        if ($existing_menu && $protect && $this->menu_has_owner_items($existing_menu->term_id)) {
            $menu_left_alone = ['id' => (int) $existing_menu->term_id, 'name' => $name];
            $name = $name . (self::branded_site() ? ' (new)' : ' (WPMaven)');
            $existing_menu = wp_get_nav_menu_object($name);
            // Our own menu from an earlier run of the build is replaced;
            // a same-named menu of theirs is left alone too.
            if ($existing_menu && $this->menu_has_owner_items($existing_menu->term_id)) {
                $existing_menu = null;
                $name = $name . ' ' . gmdate('Ymd-His');
            }
        }
        if ($existing_menu) {
            $menu_id = $existing_menu->term_id;
            // Clear existing items
            $existing_items = wp_get_nav_menu_items($menu_id);
            if ($existing_items) {
                foreach ($existing_items as $item) {
                    wp_delete_post($item->ID, true);
                }
            }
        } else {
            $menu_id = wp_create_nav_menu($name);
            if (is_wp_error($menu_id)) {
                throw new Exception('Failed to create menu: ' . $menu_id->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
            }
        }

        // Add menu items if provided
        $added_items = [];
        $skipped_items = [];
        if (!empty($items) && is_array($items)) {
            // What was added and what was skipped (with why) goes back in the
            // answer; nothing of it is written to the log.
            foreach ($items as $index => $item) {
                $menu_item_data = [
                    // Text only (clean_menu_item): WordPress prints a menu label as it is stored.
                    'menu-item-title' => sanitize_text_field($item['title'] ?? ''),
                    'menu-item-status' => 'publish',
                    'menu-item-position' => $item['order'] ?? $index
                ];

                $item_slug = $item['object_slug'] ?? $item['slug'] ?? '';

                // Handle different item types
                if (!empty($item['object']) && $item['object'] === 'page') {
                    // Page menu item - look up by slug
                    $page = self::page_by_path($item_slug);

                    // If found page is a draft, prefer a published page with the same slug
                    if ($page && $page->post_status !== 'publish') {
                        $published = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'name' => $item_slug, 'numberposts' => 1]);
                        if (!empty($published)) {
                            $page = $published[0];
                        }
                    }

                    // Hold a non-published hit as a LAST resort instead of accepting
                    // it now: a published title-match (rungs below) must win, since a
                    // menu link to a draft 404s for visitors. Seen live: WP's default
                    // draft privacy page shadowing the real published one.
                    $non_published = null;
                    if ($page && $page->post_status !== 'publish') {
                        $non_published = $page;
                        $page = null;
                    }

                    // If not found by path, try querying by slug directly
                    if (!$page) {
                        $pages_query = get_posts([
                            'post_type' => 'page',
                            'name' => $item_slug,
                            'post_status' => ['publish', 'draft'],
                            'numberposts' => 1
                        ]);
                        if (!empty($pages_query)) {
                            $page = $pages_query[0];
                            if ($page->post_status !== 'publish') {
                                if (!$non_published) {
                                    $non_published = $page;
                                }
                                $page = null;
                            }
                        }
                    }

                    // Slug missed — fall back to the item title (exact match via
                    // the WP_Query 'title' var; the legacy title-lookup helper is
                    // deprecated since WP 6.2). Catches user-renamed/title-drifted pages.
                    if (!$page && !empty($item['title'])) {
                        $by_title = get_posts([
                            'post_type' => 'page',
                            'title' => sanitize_text_field($item['title']),
                            'post_status' => 'publish',
                            'numberposts' => 1
                        ]);
                        if (!empty($by_title)) {
                            $page = $by_title[0];
                        }
                    }

                    // Last rung: slug derived from the title, published only
                    if (!$page && !empty($item['title'])) {
                        $by_title_slug = self::page_by_path(sanitize_title($item['title']));
                        if ($by_title_slug && $by_title_slug->post_status === 'publish') {
                            $page = $by_title_slug;
                        }
                    }

                    // Nothing published matched anywhere — fall back to the held
                    // draft/private hit (previous behavior, now demoted to last).
                    if (!$page && $non_published) {
                        $page = $non_published;
                    }

                    if ($page) {
                        $menu_item_data['menu-item-type'] = 'post_type';
                        $menu_item_data['menu-item-object'] = 'page';
                        $menu_item_data['menu-item-object-id'] = $page->ID;
                    } else {
                        $skipped_items[] = [
                            'slug' => $item_slug,
                            'title' => $item['title'] ?? '',
                            'reason' => 'page_not_found'
                        ];
                        continue;
                    }
                } elseif (!empty($item['url'])) {
                    // Custom URL
                    $menu_item_data['menu-item-type'] = 'custom';
                    $menu_item_data['menu-item-url'] = $item['url'];
                } else {
                    $skipped_items[] = [
                        'slug' => $item_slug,
                        'title' => $item['title'] ?? '',
                        'reason' => 'invalid_item'
                    ];
                    continue;
                }

                $item_id = WebMaven_Content_Gate::save(function () use ($menu_id, $menu_item_data) {
                    return wp_update_nav_menu_item($menu_id, 0, $menu_item_data);
                });
                if (!is_wp_error($item_id)) {
                    // Ours: a later build on a connected site tells our menu
                    // items from the owner's by this marker.
                    if (class_exists('WebMaven_AI_Marking')) {
                        WebMaven_AI_Marking::mark_post((int) $item_id);
                    }
                    $added_items[] = [
                        'id' => $item_id,
                        'title' => $item['title'] ?? '',
                        'slug' => $item_slug
                    ];
                } else {
                    $skipped_items[] = [
                        'slug' => $item_slug,
                        'title' => $item['title'] ?? '',
                        'reason' => $item_id->get_error_message()
                    ];
                }
            }
        }

        // Assign menu to theme location if specified
        $location_assigned = false;
        $location_error = null;
        if ($location) {
            $registered_menus = get_registered_nav_menus();
            if (!isset($registered_menus[$location])) {
                $available = implode(', ', array_keys($registered_menus));
                $location_error = "Location '{$location}' not registered. Available: {$available}";
                $location_assigned = false;
            } else {
                $locations = get_theme_mod('nav_menu_locations', []);
                $locations[$location] = $menu_id;
                set_theme_mod('nav_menu_locations', $locations);
                $location_assigned = true;
            }
        }

        $out = [
            'menu_id' => $menu_id,
            'name' => $name,
            'items_count' => count($added_items),
            'items' => $added_items,
            'skipped_items' => $skipped_items,
            'skipped_count' => count($skipped_items),
            'location' => $location,
            'location_assigned' => $location_assigned,
            'location_error' => $location_error,
            'created' => true
        ];
        if ($protect) {
            $out['menu_left_alone'] = $menu_left_alone;
        }
        return $out;
    }

    /**
     * One create_menu item with its fields cleaned; a field the item does not
     * have stays absent, so the fallbacks between them read as before. A page
     * address is cleaned part by part, so a child page's parent/child stays.
     */
    private static function clean_menu_item($item) {
        if (!is_array($item)) {
            return [];
        }
        $out = [];
        if (isset($item['title'])) {
            $out['title'] = sanitize_text_field($item['title']);
        }
        foreach (['object_slug', 'slug'] as $key) {
            if (isset($item[$key])) {
                $out[$key] = is_scalar($item[$key]) ? implode('/', array_map('sanitize_title', explode('/', (string) $item[$key]))) : '';
            }
        }
        if (isset($item['object'])) {
            $out['object'] = sanitize_key($item['object']);
        }
        if (isset($item['url'])) {
            $out['url'] = is_scalar($item['url']) ? esc_url_raw((string) $item['url']) : '';
        }
        if (isset($item['order'])) {
            $out['order'] = intval($item['order']);
        }
        return $out;
    }

    /** Whether a menu holds any item WPMaven did not create (no AI marker). */
    private function menu_has_owner_items($menu_id): bool {
        $items = wp_get_nav_menu_items($menu_id);
        if (!$items) {
            return false;
        }
        foreach ($items as $item) {
            $id = (int) ($item->ID ?? 0);
            if ($id <= 0 || !class_exists('WebMaven_AI_Marking') || !WebMaven_AI_Marking::is_ai_generated($id)) {
                return true;
            }
        }
        return false;
    }
    
    public function update_menu($args) {
        if (empty($args['id'])) {
            throw new Exception('id parameter is required');
        }
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the site\'s menus');
        
        $menu_id = intval($args['id']);
        $menu = wp_get_nav_menu_object($menu_id);
        
        if (!$menu) {
            throw new Exception('Menu not found');
        }
        
        if (isset($args['name'])) {
            wp_update_nav_menu_object($menu_id, ['menu-name' => sanitize_text_field($args['name'])]);
        }
        
        if (isset($args['items']) && is_array($args['items'])) {
            // Clear existing items
            $existing_items = wp_get_nav_menu_items($menu_id);
            foreach ($existing_items as $item) {
                wp_delete_post($item->ID, true);
            }
            
            // Add new items (each field cleaned: the label as text, the address as one)
            foreach ($args['items'] as $item) {
                $item = is_array($item) ? $item : [];
                $menu_item_data = [
                    'menu-item-title' => sanitize_text_field(is_scalar($item['title'] ?? null) ? (string) $item['title'] : ''),
                    'menu-item-url' => isset($item['url']) && is_scalar($item['url']) ? esc_url_raw((string) $item['url']) : '',
                    'menu-item-type' => sanitize_key(is_scalar($item['type'] ?? null) ? (string) $item['type'] : 'custom'),
                    'menu-item-status' => 'publish'
                ];
                WebMaven_Content_Gate::save(function () use ($menu_id, $menu_item_data) {
                    return wp_update_nav_menu_item($menu_id, 0, $menu_item_data);
                });
            }
        }
        
        return [
            'menu_id' => $menu_id,
            'updated' => true
        ];
    }
    
    public function delete_menu($args) {
        if (empty($args['id'])) {
            throw new Exception('id parameter is required');
        }
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the site\'s menus');
        
        $menu_id = intval($args['id']);
        $result = wp_delete_nav_menu($menu_id);
        
        if (is_wp_error($result)) {
            throw new Exception('Failed to delete menu: ' . $result->get_error_message()); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }
        
        return [
            'deleted' => true,
            'menu_id' => $menu_id
        ];
    }
    
    public function get_menus($args) {
        $menus = wp_get_nav_menus();
        
        $menus_list = [];
        foreach ($menus as $menu) {
            $items = wp_get_nav_menu_items($menu->term_id);
            $items_list = [];
            
            if ($items) {
                foreach ($items as $item) {
                    $items_list[] = [
                        'id' => $item->ID,
                        'title' => $item->title,
                        'url' => $item->url,
                        'type' => $item->type
                    ];
                }
            }
            
            $menus_list[] = [
                'id' => $menu->term_id,
                'name' => $menu->name,
                'slug' => $menu->slug,
                'count' => $menu->count,
                'items' => $items_list
            ];
        }
        
        return [
            'menus' => $menus_list,
            'count' => count($menus_list)
        ];
    }

    // ===== WIDGET OPERATIONS =====
    
    
    
    public function delete_widget($args) {
        if (empty($args['id'])) {
            throw new Exception('id parameter is required');
        }
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the site\'s widgets');
        
        $widget_id = sanitize_text_field($args['id']);

        // A content removal: the widget leaves the widget areas
        // (sidebars_widgets, WordPress's list of what each area shows, which
        // the theme's options let an editor of menus and widgets change). Its
        // settings stay, nothing is written into a widget, and no other
        // option is touched.
        $sidebars_widgets = get_option('sidebars_widgets', []);
        $removed = false;
        
        foreach ($sidebars_widgets as $sidebar => $widgets) {
            $key = array_search($widget_id, $widgets);
            if ($key !== false) {
                unset($sidebars_widgets[$sidebar][$key]);
                $sidebars_widgets[$sidebar] = array_values($sidebars_widgets[$sidebar]);
                $removed = true;
            }
        }
        
        if (!$removed) {
            throw new Exception('Widget not found in any sidebar');
        }
        
        update_option('sidebars_widgets', $sidebars_widgets);
        
        return [
            'widget_id' => $widget_id,
            'deleted' => true
        ];
    }
    
    public function get_widgets($args) {
        $sidebars_widgets = get_option('sidebars_widgets', []);
        $widgets_list = [];
        $redacted = 0;
        
        foreach ($sidebars_widgets as $sidebar => $widgets) {
            if ($sidebar === 'wp_inactive_widgets' || !is_array($widgets)) {
                continue;
            }
            
            foreach ($widgets as $widget_id) {
                $parts = explode('-', $widget_id);
                $type = $parts[0];
                
                $widget_settings = get_option('widget_' . $type, []);
                $settings = [];
                
                // Find widget settings
                foreach ($widget_settings as $key => $widget_setting) {
                    if (is_numeric($key) && strpos($widget_id, (string)$key) !== false) {
                        $settings = $widget_setting;
                        break;
                    }
                }
                
                $widgets_list[] = [
                    'id' => $widget_id,
                    'type' => $type,
                    'sidebar' => $sidebar,
                    // A widget's settings are a plugin's stored option: a
                    // newsletter or captcha widget keeps its API key there.
                    // Same redaction get_option applies (2026-09-22).
                    'settings' => WebMaven_User_Secrets::redact_value($settings, $redacted)
                ];
            }
        }

        return [
            'widgets' => $widgets_list,
            'count' => count($widgets_list),
            'redacted' => $redacted,
        ];
    }

    // ===== CUSTOM POST TYPE & TAXONOMY =====
    
    
    /**
     * A post of the given type, any status but trash, titled exactly $title
     * (as MySQL compares it) that WPMaven did not create (no AI marker), or
     * null. The connected-site mode of create_post leaves it alone.
     */
    private function owners_post_titled($title, $type) {
        $title = trim((string) $title);
        if ($title === '' || !function_exists('get_posts')) {
            return null;
        }
        $ids = get_posts([
            'post_type' => $type,
            'post_status' => 'any',
            'title' => $title,
            'numberposts' => -1,
            'fields' => 'ids',
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);
        foreach ((array) $ids as $id) {
            $id = (int) $id;
            if ($id <= 0 || WebMaven_AI_Marking::is_ai_generated($id)) {
                continue;
            }
            $post = get_post($id);
            // WordPress's untouched sample content is nobody's.
            if ($post && class_exists('WebMaven_Default_Content') && WebMaven_Default_Content::untouched_kind($post) !== null) {
                continue;
            }
            if ($post) {
                return $post;
            }
        }
        return null;
    }

    /** A 'Y-m-d H:i:s' UTC time from a call, or null when absent or malformed. */
    private static function gmt_datetime_arg($value) {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) ? $value : null;
    }

    // ===== THEME OPTIONS =====
    
    /**
     * A theme's settings are one array, theme_mods_{stylesheet}, which
     * get_theme_mod() reads and set_theme_mod() writes into. Until 1.2.22
     * each setting went to an option of its own,
     * theme_mods_{stylesheet}_{key}, which WordPress never reads, and the
     * call still answered updated (delete_theme_mod_junk_options() removes
     * them). The answer now lists what the theme reads back.
     */
    public function update_theme_options($args) {
        if (empty($args['options']) || !is_array($args['options'])) {
            throw new Exception('options parameter must be a non-empty array');
        }
        WebMaven_Remote_Caps::check('edit_theme_options', 'change the theme\'s settings');

        $requested = [];
        $failed = [];
        foreach ($args['options'] as $option_name => $option_value) {
            $name = sanitize_key((string) $option_name);
            if ($name === '') {
                $failed[] = ['name' => (string) $option_name, 'error' => 'Not a theme setting name'];
                continue;
            }
            // Only the named display settings, each value cleaned
            // (WebMaven_Option_Allowlist::THEME_MODS).
            $allowed = false;
            $clean = WebMaven_Option_Allowlist::theme_mod_value($name, $option_value, $allowed);
            if (!$allowed) {
                $failed[] = ['name' => $name, 'error' => WebMaven_Option_Allowlist::refusal($name), 'code' => WebMaven_Requires_Agent::CODE];
                continue;
            }
            set_theme_mod($name, $clean);
            $requested[$name] = $clean;
        }
        // Nothing on the list was asked: the whole call answers REQUIRES_AGENT.
        $refused = array_values(array_filter($failed, function ($f) { return ($f['code'] ?? '') === WebMaven_Requires_Agent::CODE; }));
        if ($requested === [] && $refused !== [] && count($refused) === count($failed)) {
            throw new WebMaven_Requires_Agent(WebMaven_Option_Allowlist::refusal($refused[0]['name'])); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the error text of a JSON answer to the API, never printed in a page
        }

        // What the theme reads now (a pre_set_theme_mod filter may change a value).
        $mods = get_theme_mods();
        $mods = is_array($mods) ? $mods : [];
        $updated = [];
        foreach ($requested as $name => $value) {
            if (array_key_exists($name, $mods) && $mods[$name] === $value) {
                $updated[] = $name;
            } else {
                $failed[] = [
                    'name' => $name,
                    'error' => 'The site kept a different value for this setting',
                    'value' => $mods[$name] ?? null,
                ];
            }
        }

        return [
            'updated' => $updated !== [] && $failed === [],
            'theme' => (string) get_option('stylesheet'),
            'options_updated' => $updated,
            'options_failed' => $failed,
            'count' => count($updated),
        ];
    }

    /** Set once the theme_mods_{stylesheet}_{key} options are gone. */
    const THEME_MOD_JUNK_DONE_OPTION = 'webmaven_wp_theme_mod_junk_deleted';

    /**
     * Once, on the first request after the 1.2.22 update (hooked on init):
     * deletes the options the old update_theme_options wrote, one per
     * setting, named theme_mods_{stylesheet}_{key}. WordPress never read them.
     * A name is one only when it starts with an installed theme's
     * theme_mods_{stylesheet}_ exactly as that code wrote it (same case) and
     * the rest is a key sanitize_key() gives back unchanged. The real
     * theme_mods_{stylesheet} arrays are never touched, the active theme's or
     * another installed theme's (theme_mods_acme_dark, the array of a theme
     * named acme_dark, is not a setting of acme). Returns the number deleted,
     * or null when it had already run.
     */
    public static function delete_theme_mod_junk_options() {
        if (get_option(self::THEME_MOD_JUNK_DONE_OPTION)) {
            return null;
        }
        global $wpdb;
        $stylesheets = array_map('strval', array_keys((array) wp_get_themes()));
        $theme_arrays = [];
        foreach ($stylesheets as $stylesheet) {
            $theme_arrays[strtolower('theme_mods_' . $stylesheet)] = true;
        }
        $deleted = 0;
        foreach ($stylesheets as $stylesheet) {
            $prefix = 'theme_mods_' . $stylesheet . '_';
            $names = (array) $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the options an older release wrote under theme_mods_<theme>_, found by the prefix of their names, which get_option cannot list; read once, on the first request after the update
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
            foreach ($names as $name) {
                $name = (string) $name;
                // LIKE ignores case; the old code wrote the stylesheet as it is.
                if (strncmp($name, $prefix, strlen($prefix)) !== 0) continue;
                if (isset($theme_arrays[strtolower($name)])) continue;
                $key = substr($name, strlen($prefix));
                if ($key === '' || sanitize_key($key) !== $key) continue;
                if (delete_option($name)) $deleted++;
            }
        }
        update_option(self::THEME_MOD_JUNK_DONE_OPTION, 1, true);
        return $deleted;
    }
    
    public function get_theme_options($args) {
        $theme_mods = get_theme_mods();
        $count = is_array($theme_mods) ? count($theme_mods) : 0;

        // Customizer settings hold API keys as often as plugin options do (a
        // maps key, a captcha secret). This is a free read whose answer goes
        // straight to the AI, so it is redacted like get_option's (2026-09-22).
        $redacted = 0;
        $theme_mods = WebMaven_User_Secrets::redact_value($theme_mods, $redacted);

        return [
            'options' => $theme_mods,
            'count' => $count,
            'redacted' => $redacted,
        ];
    }

    /** True on a site under an agency's or a partner's brand, or while it is unknown (WebMaven_Brand, 1.2.31). */
    private static function branded_site() {
        return class_exists('WebMaven_Brand') && !WebMaven_Brand::is_wpmaven();
    }
}
