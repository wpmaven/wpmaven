<?php
/**
 * How content a call from WPMaven's service writes is saved.
 *
 * Calls run as WPMaven's own account (WebMaven_Service_Account), which does
 * not have unfiltered_html. For such a user WordPress runs its save-time
 * kses on everything a post save writes, and a save of any field (a status,
 * a title) writes the whole stored post again: the owner's own embeds,
 * forms and styles, saved long before, would be filtered away by any
 * WPMaven update. So:
 *
 *   - every NEW piece of HTML a call writes ends in WordPress's own kses
 *     (clean_html(): wp_kses with the designed-page allowlist,
 *     WebMaven_WordPress_Commands::designed_allowed_html, reached through
 *     sanitize_llm_content or WebMaven_Cap_Blocks::clean; wp_kses also
 *     filters block attributes, through WordPress's pre_kses filter), which
 *     keeps layout tags, SVG and form markup and never a script, an event
 *     attribute or a javascript: address; <style> blocks are taken out
 *     before it and put back after it behind placeholders with a random
 *     mark. In WPMaven from WordPress.org a call never writes CSS: a
 *     <style> block stays only when it is, byte for byte, one the post
 *     being written already holds (keeping_styles_of), and is put back
 *     exactly as it was; any other block (new, or changed) refuses the
 *     whole write with REQUIRES_AGENT, nothing saved. In the single plugin
 *     a block is cleaned by clean_css() (which leaves nothing in it that
 *     could start markup, no @import and no outside address); an <iframe> stays
 *     only with an https address on a short list of embed hosts, sandboxed
 *     (take_iframes());
 *   - WordPress's save-time kses filters are lifted only around the plugin's
 *     own save of that cleaned content (save()), only while a call runs, and
 *     only until WordPress has read that save's own fields: they come back
 *     at its wp_insert_post_data, before the post is written and before any
 *     hook (save_post, wp_insert_post, another plugin's) runs. WordPress's
 *     own revision of that save is read the same way (lifted from
 *     _wp_post_revision_data to the revision's wp_insert_post_data), so the
 *     revision holds what the post holds. Stored content the call does not
 *     change is kept exactly as the owner saved it.
 *   - Anything else saved during the call still goes through WordPress's
 *     kses, since the account has no unfiltered_html: a save another plugin
 *     makes from a hook of the plugin's own save included.
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-webmaven-edition.php';

// The capability check every writing handler runs (WebMaven_Remote_Caps::check).
if (!class_exists('WebMaven_Remote_Caps')) {
    require_once __DIR__ . '/class-webmaven-remote-caps.php';
}

final class WebMaven_Content_Gate {

    /**
     * The hosts an <iframe> may show, each matched exactly, and the path its
     * address must start with ('' = any path on that host).
     */
    const EMBED_HOSTS = [
        'www.youtube.com' => '',
        'youtube.com' => '',
        'www.youtube-nocookie.com' => '',
        'youtube-nocookie.com' => '',
        'player.vimeo.com' => '',
        'www.google.com' => '/maps',
        'google.com' => '/maps',
        'maps.google.com' => '',
        'www.openstreetmap.org' => '',
        'openstreetmap.org' => '',
    ];

    /** What an <iframe> on the list keeps from the call (never a style, never its own sandbox). */
    const IFRAME_ATTRIBUTES = [
        'src', 'title', 'width', 'height', 'name', 'loading', 'allow', 'allowfullscreen', 'referrerpolicy',
        'frameborder', 'class', 'id', 'aria-label', 'aria-hidden',
    ];

    /**
     * The sandbox every kept iframe gets: a video or a map still plays and
     * opens its own links in a new tab, and it can never move the visitor's
     * page somewhere else.
     */
    const IFRAME_SANDBOX = 'allow-scripts allow-same-origin allow-popups allow-presentation';

    /** What a <style> element keeps. */
    const STYLE_ATTRIBUTES = ['id', 'class', 'media'];

    /** A <style> element, as take_styles and style_elements read one. */
    const STYLE_ELEMENT = '/<style([^>]*)>(.*?)<\/style>/si';

    /** The answer to a write that adds or changes a <style> block, in WPMaven from WordPress.org. */
    const STYLE_REFUSAL = 'Adding or changing CSS on a page needs WPMaven Agent: WPMaven from WordPress.org writes the page\'s text, images and layout, and never writes CSS code.';

    /**
     * @var string[] WPMaven from WordPress.org: the <style> elements the
     * write running now may carry, each exactly as the post it writes holds
     * it (keeping_styles_of). Empty otherwise: every <style> block is then
     * new CSS.
     */
    private static $kept_styles = [];

    /** @var int How deep save() calls run inside each other. */
    private static $depth = 0;

    /** @var bool Whether the outermost save() lifted WordPress's kses. */
    private static $lifted = false;

    /** @var bool Lifted now: the save's own fields (or its revision's) have not reached wp_insert_post_data yet. */
    private static $pending = false;

    // ── The save ───────────────────────────────────────────────────────────

    /**
     * Runs $write, the plugin's own save of content its sanitizer cleaned,
     * with WordPress's save-time kses filters lifted while a call from the
     * service runs, and put back afterwards (also when $write throws).
     * Answers what $write answers.
     */
    public static function save(callable $write) {
        if (!self::active()) {
            return $write();
        }
        if (self::$depth === 0) {
            self::$lifted = self::kses_on();
            if (self::$lifted) {
                kses_remove_filters();
                self::$pending = true;
                add_filter('wp_insert_post_data', [__CLASS__, 'fields_read'], PHP_INT_MAX, 1);
                add_filter('wp_insert_attachment_data', [__CLASS__, 'fields_read'], PHP_INT_MAX, 1);
                add_filter('_wp_post_revision_data', [__CLASS__, 'revision_of_the_save'], PHP_INT_MAX, 1);
            }
        }
        self::$depth++;
        try {
            return $write();
        } finally {
            self::$depth--;
            if (self::$depth === 0 && self::$lifted) {
                remove_filter('wp_insert_post_data', [__CLASS__, 'fields_read'], PHP_INT_MAX);
                remove_filter('wp_insert_attachment_data', [__CLASS__, 'fields_read'], PHP_INT_MAX);
                remove_filter('_wp_post_revision_data', [__CLASS__, 'revision_of_the_save'], PHP_INT_MAX);
                self::$lifted = false;
                self::$pending = false;
                kses_init_filters();
            }
        }
    }

    /**
     * wp_insert_post_data, last: WordPress has read the gated save's fields,
     * so its kses comes back before the post is written and before any hook
     * of that save runs.
     */
    public static function fields_read($data) {
        if (self::$depth > 0 && self::$lifted && self::$pending) {
            self::$pending = false;
            kses_init_filters();
        }
        return $data;
    }

    /** _wp_post_revision_data: WordPress's revision of the gated save copies what the post now holds, unfiltered again until its own fields are read. */
    public static function revision_of_the_save($data) {
        if (self::$depth > 0 && self::$lifted && !self::$pending) {
            kses_remove_filters();
            self::$pending = true;
        }
        return $data;
    }

    /** Whether a call from WPMaven's service runs (the gate does nothing otherwise). */
    public static function active(): bool {
        return class_exists('WebMaven_Admin_Guard') && WebMaven_Admin_Guard::is_active();
    }

    /** Whether WordPress's save-time kses filters are on now. */
    public static function kses_on(): bool {
        return function_exists('has_filter')
            && (has_filter('content_save_pre', 'wp_filter_post_kses') !== false
                || has_filter('title_save_pre', 'wp_filter_kses') !== false);
    }

    /** Whether a gated save is running (for tests). */
    public static function lifted(): bool {
        return self::$depth > 0 && self::$lifted;
    }

    // ── HTML ───────────────────────────────────────────────────────────────

    /**
     * HTML a call writes, cleaned for saving: its <style> blocks and its
     * embeds on the list taken out (take_styles, take_iframes), its script
     * elements dropped with their code (without_script_elements), the rest
     * through WordPress's wp_kses with $allowed (block attributes included,
     * through WordPress's own pre_kses filter), then after_kses, and the
     * cleaned <style> blocks and embeds put back where they were.
     */
    public static function clean_html(string $html, array $allowed): string {
        if ($html === '') {
            return '';
        }
        list($html, $styles) = self::take_styles($html, 'WM_STYLE_');
        list($html, $frames) = self::take_iframes(self::without_script_elements($html));
        $html = self::after_kses((string) wp_kses($html, $allowed));
        return strtr($html, $styles + $frames);
    }

    /**
     * $html without its script elements, their code with them, repeated
     * until nothing changes, so the code never shows as page text once kses
     * has taken the tags off. It is tidiness only: kses, which runs after
     * it, is what keeps scripts out.
     */
    public static function without_script_elements(string $html): string {
        for ($round = 0; $round < 20 && stripos($html, '<script') !== false; $round++) {
            $out = preg_replace('#<script\b[^>]*>.*?</script\s*>#is', '', $html);
            if ($out === null || $out === $html) {
                break;
            }
            $html = $out;
        }
        return $html;
    }

    // ── <style> ────────────────────────────────────────────────────────────

    /**
     * A "<" that could start markup: a tag, a closing tag, a comment or a
     * declaration. HTML starts one only when a letter, "/", "!" or "?"
     * follows; a "<" before a space, "=" or a digit (a media query's
     * `width < 600px`, `width <= 600px`) never does.
     */
    const CSS_MARKUP_START = '/<(?![\s=0-9])/';

    /**
     * The CSS of a <style> block or a global styles value, made unable to
     * hold markup or script, whatever the input nests:
     *   - its comments go (they never change how a page looks, and they could
     *     hide a word below);
     *   - every "<" that could start markup becomes the CSS escape "\3c "
     *     (the same character inside a CSS string, never needed elsewhere),
     *     so nothing in it can close the <style> element or open a tag;
     *   - expression(), javascript: and vbscript: (in url() or anywhere),
     *     -moz-binding and behavior: are removed, also when written with CSS
     *     escapes or spaces inside the word;
     *   - every @import goes, whatever it imports;
     *   - an address in url() or image-set() stays only when it is this
     *     site's own (a relative address, a #fragment, or one of the site's
     *     hosts), one of WPMaven's media hosts (css_url_allowed), or an
     *     image written in the address itself (data:image/..., an SVG one
     *     only without script); any other becomes url() of nothing, so the
     *     page never loads a style, a font or a picture from elsewhere;
     * repeated until the text no longer changes, so a word cut in two by
     * another word comes out removed too. Valid CSS passes as it is, its ">"
     * and "&" included. A text the pattern engine gives up on comes out
     * empty.
     */
    public static function clean_css(string $css): string {
        $css = str_replace("\0", '', $css);
        $patterns = self::css_script_patterns();
        for ($round = 0; $round < 100; $round++) {
            $before = $css;
            $css = self::without_css_comments($css);
            $css = $css === null ? null : preg_replace(self::CSS_MARKUP_START, '\\\\3c ', $css);
            foreach ($patterns as $pattern) {
                $css = $css === null ? null : preg_replace($pattern, '', $css);
            }
            $css = $css === null ? null : self::without_imports($css);
            $css = $css === null ? null : self::with_allowed_urls($css);
            if ($css === null) {
                return '';
            }
            if ($css === $before) {
                return $css;
            }
        }
        return '';
    }

    /** A CSS string, double or single quoted (an unclosed one runs to the end of its line). */
    const CSS_STRING = '"(?:[^"\\\\\n]|\\\\.)*+"?|\'(?:[^\'\\\\\n]|\\\\.)*+\'?';

    /** $css without its @import rules (to their ";" or the end), strings read as strings. null when the pattern engine gives up. */
    private static function without_imports(string $css) {
        if (stripos($css, '@') === false) {
            return $css;
        }
        return preg_replace('/@' . self::css_word('import') . '(?:' . self::CSS_STRING . '|[^;"\'])*+;?/is', '', $css);
    }

    /**
     * $css with every address of a url() or an image-set() that
     * css_url_allowed refuses replaced by nothing: url() and "" (an empty
     * address loads nothing). null when the pattern engine gives up.
     */
    private static function with_allowed_urls(string $css) {
        // An unquoted address reads its escapes as a browser does: a hex
        // escape takes one space after it ("evil\2e example" is
        // evil.example), so the address is checked as the browser loads it.
        $unquoted = '(?:\\\\[0-9a-f]{1,6}(?:\r\n|[ \t\r\n\f])?|\\\\[^\n\r\f0-9a-f]|[^)\s"\'\\\\])*+';
        $url = '/(?<![a-z0-9_-])' . self::css_word('url') . '\s*\(\s*(' . self::CSS_STRING . '|' . $unquoted . ')\s*\)/is';
        $css = preg_replace_callback($url, function ($m) {
            return self::css_url_allowed(self::css_unquote($m[1])) ? $m[0] : 'url()';
        }, $css);
        if ($css === null) {
            return null;
        }
        // Any unquoted url( left unread (a form the pattern above does not
        // take) with a backslash before its ")" loads nothing: its address
        // could be escaped.
        $css = preg_replace('/(?<![a-z0-9_-])' . self::css_word('url') . '\s*\(\s*+(?![)"\'])[^)]*\\\\[^)]*\)?/is', 'url()', $css);
        if ($css === null) {
            return null;
        }
        // image-set("a.png" 1x, url(b.png) 2x) and src("a.woff"): their plain
        // strings are addresses too. A custom property (var()), an
        // environment value (env()) or an attribute (attr()) inside them
        // could bring an address no check here reads: the whole value goes.
        $names = '(?:' . self::css_word('image-set') . '|(?<![a-z0-9_-])' . self::css_word('src') . ')';
        $set = '/' . $names . '\s*\(((?:' . self::CSS_STRING . '|[^()"\']|\((?:' . self::CSS_STRING . '|[^()"\'])*+\))*+)\)/is';
        $unread = '/(?<![a-z0-9_-])(?:' . self::css_word('var') . '|' . self::css_word('env') . '|' . self::css_word('attr') . ')\s*\(/i';
        return preg_replace_callback($set, function ($m) use ($unread) {
            if (preg_match($unread, $m[1])) {
                return 'none';
            }
            $inner = preg_replace_callback('/' . self::CSS_STRING . '/s', function ($s) {
                return self::css_url_allowed(self::css_unquote($s[0])) ? $s[0] : '""';
            }, $m[1]);
            return $inner === null ? 'none' : substr($m[0], 0, strlen($m[0]) - strlen($m[1]) - 1) . $inner . ')';
        }, $css);
    }

    /** The text of a CSS string or an unquoted address, its quotes taken off and its escapes read. */
    private static function css_unquote(string $raw): string {
        $raw = trim($raw);
        if ($raw !== '' && ($raw[0] === '"' || $raw[0] === "'")) {
            $quote = $raw[0];
            $raw = substr($raw, 1);
            if (substr($raw, -1) === $quote) {
                $raw = substr($raw, 0, -1);
            }
        }
        $out = preg_replace_callback('/\\\\(?:([0-9a-f]{1,6})\s?|(.))/is', function ($m) {
            if (isset($m[1]) && $m[1] !== '') {
                $code = hexdec($m[1]);
                return ($code > 0 && $code <= 0x10FFFF) ? (function_exists('mb_chr') ? (string) mb_chr($code, 'UTF-8') : html_entity_decode('&#' . $code . ';', ENT_QUOTES, 'UTF-8')) : '';
            }
            return $m[2] === "\n" ? '' : $m[2];
        }, $raw);
        return $out === null ? $raw : $out;
    }

    /**
     * Whether a page may load the address $value from its CSS:
     *   - nothing, a #fragment, or a relative address (the site's own);
     *   - http or https on one of the site's own hosts (css_site_hosts) or
     *     WPMaven's media hosts (WebMaven_Cap_Hosted_Images::hosts);
     *   - data:image/... in png, jpeg, gif, webp, avif or bmp, or an SVG
     *     without script, event attribute or foreignObject.
     * Anything else (another host, another scheme, data:text) is refused.
     */
    public static function css_url_allowed(string $value): bool {
        // A browser drops tabs and line breaks anywhere in an address, and spaces at its ends.
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $value) ?? '');
        if ($value === '' || $value[0] === '#') {
            return true;
        }
        if (preg_match('#^data:#i', $value)) {
            return self::css_data_image_allowed($value);
        }
        // A browser reads a backslash in an address as a slash.
        $value = str_replace('\\', '/', $value);
        if (strpos($value, '//') === 0) {
            $value = 'https:' . $value;
        } elseif (!preg_match('#^[a-z][a-z0-9+.\-]*:#i', $value)) {
            return true;
        }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if (in_array($host, self::css_site_hosts(), true)) {
            return true;
        }
        if (class_exists('WebMaven_Cap_Hosted_Images')) {
            $path = (string) ($parts['path'] ?? '');
            foreach (WebMaven_Cap_Hosted_Images::hosts() as $media) {
                if ($media['host'] === $host && ($path === $media['path'] || strpos($path, $media['path'] . '/') === 0)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** A data: address that is an image (an SVG one without script). */
    private static function css_data_image_allowed(string $value): bool {
        if (!preg_match('#^data:image/(png|jpe?g|gif|webp|avif|bmp|svg\+xml)((?:;[a-z0-9=._+-]*)*),(.*)$#is', $value, $m)) {
            return false;
        }
        if (strtolower($m[1]) !== 'svg+xml') {
            return true;
        }
        $body = stripos($m[2], ';base64') !== false ? (string) base64_decode(str_replace(' ', '+', $m[3]), true) : rawurldecode($m[3]);
        $body = html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return $body !== '' && !preg_match('/<\s*(?:script|foreignobject|iframe|object|embed|handler)\b|\son[a-z]+\s*=|javascript\s*:|<!entity/i', $body);
    }

    /** @var string[]|null The site's own hosts, read once. */
    private static $site_hosts = null;

    /** The hosts the site serves its own pages and files from (home, WordPress, content and uploads addresses). */
    private static function css_site_hosts(): array {
        if (self::$site_hosts === null) {
            $urls = [];
            foreach (['home_url', 'site_url', 'content_url', 'includes_url'] as $fn) {
                if (function_exists($fn)) {
                    $urls[] = (string) $fn();
                }
            }
            if (function_exists('wp_get_upload_dir')) {
                $uploads = wp_get_upload_dir();
                $urls[] = is_array($uploads) ? (string) ($uploads['baseurl'] ?? '') : '';
            }
            $hosts = [];
            foreach ($urls as $url) {
                $host = strtolower(rtrim((string) wp_parse_url($url, PHP_URL_HOST), '.'));
                if ($host !== '') {
                    $hosts[$host] = true;
                }
            }
            self::$site_hosts = array_keys($hosts);
        }
        return self::$site_hosts;
    }

    /**
     * $css without its comments, read as CSS reads them: a "/*" inside a
     * string is text, a comment left open runs to the end. null when the
     * pattern engine gives up.
     */
    private static function without_css_comments(string $css) {
        if (strpos($css, '/*') === false) {
            return $css;
        }
        return preg_replace_callback('#"(?:[^"\\\\\n]|\\\\.)*+"?|\'(?:[^\'\\\\\n]|\\\\.)*+\'?|/\*.*?(?:\*/|$)#s', function ($m) {
            return $m[0][0] === '/' ? '' : $m[0];
        }, $css);
    }

    /** Whether $text holds anything that could start markup (CSS_MARKUP_START). */
    public static function css_has_markup(string $text): bool {
        return preg_match(self::CSS_MARKUP_START, $text) === 1;
    }

    /** @var string[]|null The patterns of clean_css's words, built once. */
    private static $css_patterns = null;

    /**
     * The words CSS never needs and old browsers ran as script, each letter
     * matched as itself or as a CSS escape (\65, \000065, \E), with spaces
     * or escaped spaces allowed between the letters.
     */
    private static function css_script_patterns(): array {
        if (self::$css_patterns === null) {
            self::$css_patterns = [
                '/' . self::css_word('expression') . self::CSS_GAP . self::css_char('(') . '/is',
                '/' . self::css_word('javascript') . self::CSS_GAP . self::css_char(':') . '/is',
                '/' . self::css_word('vbscript') . self::CSS_GAP . self::css_char(':') . '/is',
                '/' . self::css_word('-moz-binding') . '/is',
                // Not the end of scroll-behavior or overscroll-behavior.
                '/(?<![a-z0-9_-])' . self::css_word('behavior') . self::CSS_GAP . self::css_char(':') . '/is',
            ];
        }
        return self::$css_patterns;
    }

    /** What may stand between the letters of a word: spaces and escaped spaces, read once (atomic). */
    const CSS_GAP = '(?>(?:\s|\\\\0{0,4}(?:9|a|c|d|20)(?![0-9a-f])\s?)*)';

    /** The pattern of $word, letter by letter, CSS_GAP between them. */
    private static function css_word(string $word): string {
        $chars = [];
        foreach (str_split($word) as $c) {
            $chars[] = self::css_char($c);
        }
        return implode(self::CSS_GAP, $chars);
    }

    /** One character: itself, its CSS escape (both cases of a letter), or a backslash and itself. */
    private static function css_char(string $c): string {
        $codes = array_unique([strtolower(dechex(ord(strtolower($c)))), strtolower(dechex(ord(strtoupper($c))))]);
        $literal = preg_quote($c, '/');
        $alternatives = [$literal, '\\\\0{0,4}(?:' . implode('|', $codes) . ')(?![0-9a-f])\s?'];
        if (preg_match('/^[0-9a-f]$/i', $c) !== 1) {
            $alternatives[] = '\\\\' . $literal;
        }
        return '(?:' . implode('|', $alternatives) . ')';
    }

    /**
     * Takes the <style> blocks out of $html, each replaced by a placeholder:
     * [html, placeholder => <style> element]. Each placeholder carries a
     * random mark, so a text the call wrote can never name one.
     *
     * In WPMaven from WordPress.org a block is kept only when it is exactly
     * one the post being written already holds (keeping_styles_of), and it is
     * put back unchanged; any other block throws WebMaven_Requires_Agent
     * (STYLE_REFUSAL) and nothing is written. In the single plugin a block
     * keeps its CSS (clean_css) and only its id, class and media attributes.
     *
     * @throws WebMaven_Requires_Agent A new or changed <style> block, in WPMaven from WordPress.org.
     */
    public static function take_styles(string $html, string $mark = 'WM_STYLE_'): array {
        $styles = [];
        $new_css = false;
        $writes_no_css = !WebMaven_Edition::is_full();
        $mark .= self::placeholder_mark();
        $out = preg_replace_callback(self::STYLE_ELEMENT, function ($m) use (&$styles, &$new_css, $mark, $writes_no_css) {
            $key = '<!--' . $mark . count($styles) . '-->';
            if ($writes_no_css) {
                if (!in_array($m[0], self::$kept_styles, true)) {
                    $new_css = true;
                }
                $styles[$key] = $m[0];
                return $key;
            }
            $styles[$key] = self::clean_style_element($m[1], $m[2]);
            return $key;
        }, $html);
        if ($new_css) {
            throw new WebMaven_Requires_Agent(self::STYLE_REFUSAL); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a constant sentence, answered as JSON.
        }
        // A text the pattern engine gives up on stays as it was: kses then
        // reads its <style> blocks as text, never as styles.
        return $out === null ? [$html, []] : [$out, $styles];
    }

    /**
     * A <style> element made from its attributes and its CSS as written: the
     * CSS cleaned (clean_css), only the id, class and media attributes kept.
     */
    public static function clean_style_element(string $attributes, string $css): string {
        return '<style' . self::kept_attributes($attributes, self::STYLE_ATTRIBUTES) . '>' . self::clean_css($css) . '</style>';
    }

    /** The <style> elements of $html, each exactly as written. */
    public static function style_elements(string $html): array {
        return preg_match_all(self::STYLE_ELEMENT, $html, $m) ? $m[0] : [];
    }

    /**
     * Runs $write with the <style> blocks of $stored (the post it writes, as
     * the database holds it now) allowed through unchanged, in WPMaven from
     * WordPress.org: an edit that keeps a page's own CSS goes on, one that
     * adds or changes CSS is refused (take_styles). Answers what $write
     * answers.
     *
     * @param string|string[] $stored The stored HTML (one field or several).
     */
    public static function keeping_styles_of($stored, callable $write) {
        $before = self::$kept_styles;
        foreach ((array) $stored as $html) {
            if (is_string($html) && $html !== '') {
                self::$kept_styles = array_merge(self::$kept_styles, self::style_elements($html));
            }
        }
        try {
            return $write();
        } finally {
            self::$kept_styles = $before;
        }
    }

    // ── <iframe> ───────────────────────────────────────────────────────────

    /**
     * Takes the <iframe> elements out of $html: one whose address is https
     * on EMBED_HOSTS is rebuilt from its kept attributes and replaced by a
     * placeholder, any other one is dropped. [html, placeholder => iframe].
     * The allowlist given to kses then holds no iframe, so an iframe this
     * misses (broken markup) is stripped.
     */
    public static function take_iframes(string $html, string $mark = 'WM_IFRAME_'): array {
        $frames = [];
        $mark .= self::placeholder_mark();
        $pattern = '/<iframe\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)(?:\/>|>(.*?)<\/iframe\s*>|>)/si';
        $out = preg_replace_callback($pattern, function ($m) use (&$frames, $mark) {
            $attrs = self::parse_attributes($m[1]);
            $src = $attrs['src'] ?? '';
            if (!self::embed_allowed($src) || array_key_exists('srcdoc', $attrs)) {
                return '';
            }
            $key = '<!--' . $mark . count($frames) . '-->';
            $frames[$key] = '<iframe' . self::kept_attributes($m[1], self::IFRAME_ATTRIBUTES) . ' sandbox="' . self::IFRAME_SANDBOX . '"></iframe>';
            return $key;
        }, $html);
        // A text the pattern engine gives up on keeps no iframe: kses strips them all.
        return $out === null ? [$html, []] : [$out, $frames];
    }

    /** A random part for the placeholders of one take: letters and digits, then "_". */
    private static function placeholder_mark(): string {
        return bin2hex(random_bytes(8)) . '_';
    }

    /**
     * Whether an iframe may show $src: https, a host of EMBED_HOSTS exactly
     * (no other subdomain, no port, no user), and a plain path under that
     * host's prefix: no "." or ".." segment, no empty segment, no escaped
     * dot, slash or backslash, so a path cannot climb out of the prefix
     * once the browser reads it.
     */
    public static function embed_allowed($src): bool {
        if (!is_string($src) || trim($src) === '') {
            return false;
        }
        $src = html_entity_decode(trim($src), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $src)) {
            return false;
        }
        $parts = wp_parse_url($src);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        $path = (string) ($parts['path'] ?? '/');
        if (!array_key_exists($host, self::EMBED_HOSTS) || !self::plain_path($path)) {
            return false;
        }
        $prefix = self::EMBED_HOSTS[$host];
        return $prefix === '' || $path === $prefix || strpos($path, $prefix . '/') === 0;
    }

    /** A path with no dot segment, no empty segment and no escaped ".", "/" or "\". */
    private static function plain_path(string $path): bool {
        if ($path === '' || $path === '/') {
            return true;
        }
        if ($path[0] !== '/' || preg_match('/%(?:2e|2f|5c)/i', $path)) {
            return false;
        }
        foreach (array_slice(explode('/', $path), 1, -1) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        $last = substr($path, strrpos($path, '/') + 1);
        return $last !== '.' && $last !== '..';
    }

    // ── After kses ─────────────────────────────────────────────────────────

    /**
     * What kses cannot see, taken out of its result: an SVG animation that
     * sets a link (animate or animateTransform on href) is dropped, and an
     * xlink:href is kept only as an in-page reference or a web address.
     * kses writes every tag it keeps without a ">" inside it, so each tag is
     * read whole.
     */
    public static function after_kses(string $html): string {
        $out = preg_replace_callback('/<(animate|animatetransform|animatemotion|set)\b([^>]*)>/i', function ($m) {
            $attrs = self::parse_attributes($m[2]);
            $target = strtolower(trim(html_entity_decode((string) ($attrs['attributename'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            return strpos($target, 'href') !== false ? '' : $m[0];
        }, $html);
        $out = $out === null ? null : preg_replace_callback('/\sxlink:href\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', function ($m) {
            $value = trim(html_entity_decode(trim($m[1], '"\''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return ($value !== '' && ($value[0] === '#' || preg_match('#^https?://#i', $value))) ? $m[0] : '';
        }, $out);
        // A text the pattern engine gives up on loses its SVG links and animations whole.
        return $out === null ? (string) preg_replace('/<(animate|animatetransform|animatemotion|set)\b[^>]*>|\sxlink:href\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) : $out;
    }

    // ── Attributes ─────────────────────────────────────────────────────────

    /** The attributes of a tag's attribute text: lowercase name => decoded value (the first of a name wins, as kses keeps it). */
    public static function parse_attributes(string $text): array {
        $out = [];
        if (preg_match_all('/([^\s"\'>\/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/', $text, $all, PREG_SET_ORDER)) {
            foreach ($all as $a) {
                $name = strtolower($a[1]);
                if (array_key_exists($name, $out)) {
                    continue;
                }
                $raw = isset($a[2]) ? $a[2] : '';
                if ($raw !== '' && ($raw[0] === '"' || $raw[0] === "'")) {
                    $raw = substr($raw, 1, -1);
                }
                $out[$name] = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return $out;
    }

    /** $text's attributes on $keep (data-* too, where listed), written again, escaped. */
    private static function kept_attributes(string $text, array $keep): string {
        $out = '';
        foreach (self::parse_attributes($text) as $name => $value) {
            $listed = in_array($name, $keep, true) || ($name !== 'data-' && strpos($name, 'data-') === 0 && preg_match('/^data-[a-z0-9_.:-]+$/', $name));
            if (!$listed) {
                continue;
            }
            if ($name === 'src') {
                $value = function_exists('esc_url') ? esc_url($value, ['https']) : $value;
            } elseif ($name === 'style') {
                $value = function_exists('safecss_filter_attr') ? safecss_filter_attr($value) : '';
                if ($value === '') {
                    continue;
                }
            } else {
                $value = function_exists('esc_attr') ? esc_attr($value) : htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            }
            $out .= ' ' . $name . '="' . $value . '"';
        }
        return $out;
    }

    // ── Stored blocks ──────────────────────────────────────────────────────

    /**
     * $html with every top-level block that is byte for byte one of $stored's
     * kept as it is (the owner's own, not changed by this call), and
     * everything else cleaned with $clean. Content without blocks is cleaned
     * whole.
     */
    public static function keep_stored_blocks(string $html, string $stored, callable $clean): string {
        if (!class_exists('WebMaven_Block_Tree') || strpos($html, '<!-- wp:') === false) {
            return (string) $clean($html);
        }
        $kept = [];
        foreach (WebMaven_Block_Tree::spans($stored) as $span) {
            $kept[substr($stored, $span['start'], $span['end'] - $span['start'])] = true;
        }
        $out = '';
        $at = 0;
        foreach (WebMaven_Block_Tree::spans($html) as $span) {
            if ($span['start'] > $at) {
                $out .= (string) $clean(substr($html, $at, $span['start'] - $at));
            }
            $block = substr($html, $span['start'], $span['end'] - $span['start']);
            $out .= isset($kept[$block]) ? $block : (string) $clean($block);
            $at = $span['end'];
        }
        if ($at < strlen($html)) {
            $out .= (string) $clean(substr($html, $at));
        }
        return $out;
    }
}
