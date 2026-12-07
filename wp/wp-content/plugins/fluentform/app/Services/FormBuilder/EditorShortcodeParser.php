<?php

namespace FluentForm\App\Services\FormBuilder;

use FluentForm\App\Helpers\Helper;
use FluentForm\App\Services\Browser\Browser;

class EditorShortcodeParser
{
    /**
     * Available dynamic short codes
     *
     * @var null
     */
    private static $dynamicShortcodes = null;

    /**
     * Mappings of methods to parse the shortcode
     *
     * @var array
     */
    private static $handlers = [
        'ip'         => 'parseIp',
        'date.m/d/Y' => 'parseDate',
        'date.d/m/Y' => 'parseDate',

        'embed_post.ID'         => 'parsePostProperties',
        'embed_post.post_title' => 'parsePostProperties',
        'embed_post.permalink'  => 'parsePostProperties',
        'http_referer'          => 'parseWPProperties',

        'wp.admin_email' => 'parseWPProperties',
        'wp.site_url'    => 'parseWPProperties',
        'wp.site_title'  => 'parseWPProperties',

        'user.ID'           => 'parseUserProperties',
        'user.display_name' => 'parseUserProperties',
        'user.first_name'   => 'parseUserProperties',
        'user.last_name'    => 'parseUserProperties',
        'user.user_email'   => 'parseUserProperties',
        'user.user_login'   => 'parseUserProperties',

        'browser.name'     => 'parseBrowserProperties',
        'browser.platform' => 'parseBrowserProperties',

        'get.param_name'           => 'parseRequestParam',
        'random_string.param_name' => 'parseRandomString',
    ];

    /**
     * Filter dynamic shortcodes in input value
     *
     * @param string $value
     *
     * @return string
     */
    public static function filter($value, $form)
    {
        if (0 === strpos($value, '{ ')) {
            // it's the css
            return $value;
        }

        if (is_null(static::$dynamicShortcodes)) {
            static::$dynamicShortcodes = fluentFormEditorShortCodes();
        }

        $filteredValue = '';

        foreach (static::parseValue($value) as $handler) {
            if (isset(static::$handlers[$handler])) {
                return call_user_func_array(
                    [__CLASS__, static::$handlers[$handler]],
                    ['{' . $handler . '}', $form]
                );
            }

            // Match prefixes at the start only: JS such as {e.target.value} must not read ?value=.
            if (0 === strpos($handler, 'get.')) {
                return static::parseRequestParam($handler);
            }
            if (0 === strpos($handler, 'random_string.')) {
                return static::parseRandomString($handler);
            }

            if (0 === strpos($handler, 'user.')) {
                $parsedValue = self::parseUserProperties($handler);
                if (is_array($parsedValue) || is_object($parsedValue)) {
                    return '';
                }
                return esc_html($parsedValue);
            }

            if (0 === strpos($handler, 'date.')) {
                return esc_html(self::parseDate($handler));
            }

            if (0 === strpos($handler, 'embed_post.meta.')) {
                $key = substr(str_replace(['{', '}'], '', $value), 16);
                global $post;
                if ($post) {
                    $metaValue = self::readPostMeta($post, $key);
                    if (!is_array($metaValue) && !is_object($metaValue)) {
                        return esc_html($metaValue);
                    }
                }
                return '';
            }

            if (0 === strpos($handler, 'embed_post.')) {
                return self::parsePostProperties($handler, $form);
            }

            if (0 === strpos($handler, 'cookie.')) {
                $scookieProperty = substr($handler, strlen('cookie.'));
                $cookieValue = (!ShortCodeParser::isBlockedCookie($scookieProperty) && array_key_exists($scookieProperty, $_COOKIE))
                    ? sanitize_text_field(wp_unslash($_COOKIE[$scookieProperty]))
                    : '';

                return static::escapeReflectedValue($cookieValue);
            }

            if (0 === strpos($handler, 'dynamic.')) {
                $dynamicKey = substr($handler, strlen('dynamic.'));
                // maybe has fallback value
                $dynamicKey = explode('|', $dynamicKey);
                $fallBack = '';
                $ref = '';
                if (count($dynamicKey) > 1) {
                    $fallBack = $dynamicKey[1];
                }
                if (isset($dynamicKey[0])) {
                    $ref = $dynamicKey[0];
                }

                if ('payment_summary' == $ref) {
                    return fluentform_sanitize_html('<div class="ff_dynamic_value ff_dynamic_payment_summary" data-ref="payment_summary"><div class="ff_payment_summary"></div><div class="ff_payment_summary_fallback">' . $fallBack . '</div></div>');
                }

                return fluentform_sanitize_html('<span class="ff_dynamic_value" data-ref="' . $ref . '" data-fallback="' . $fallBack . '">' . $fallBack . '</span>');
            }

            // if it's multi line then just return
            if (false !== strpos($handler, PHP_EOL)) { // most probably it's a css
                return '{' . $handler . '}';
            }

            $handlerArray = explode('.', $handler);

            if (count($handlerArray) > 1) {
                // it's a grouped handler
                $group = array_shift($handlerArray);
                $parsedValue = apply_filters('fluentform_editor_shortcode_callback_group_' . $group, '{' . $handler . '}', $form, $handlerArray);
                return apply_filters('fluentform/editor_shortcode_callback_group_' . $group, $parsedValue, $form, $handlerArray);
            }

            $parsedValue = apply_filters('fluentform_editor_shortcode_callback_' . $handler, '{' . $handler . '}', $form);
            return apply_filters('fluentform/editor_shortcode_callback_' . $handler, $parsedValue, $form);
        }

        return $filteredValue;
    }

    /**
     * Parse request query param.
     *
     * @param string $value
     * @param \stdClass $form
     *
     * @return string
     */
    public static function parseRequestParam($value)
    {
        $exploded = explode('.', $value);
        $param = array_pop($exploded);
        $value = wpFluentForm('request')->get($param);

        if (null === $value || '' === $value) {
            return '';
        }

        return static::escapeReflectedValue(Helper::flattenRequestValue($value));
    }

    /**
     * Escape a visitor-supplied value ({get.x}, {cookie.x}) for the assembled form HTML.
     *
     * Smartcodes are substituted after Custom HTML was sanitized, so the value can land in
     * any attribute, including an iframe src or anchor href. esc_attr() leaves a javascript:
     * scheme intact and keeps existing entities (?p=java&#9;script:...), so encode every
     * ampersand and drop values that would resolve to a script-capable URL.
     *
     * @param string $value
     *
     * @return string
     */
    public static function escapeReflectedValue($value)
    {
        $value = wp_check_invalid_utf8((string) $value);

        // Browsers strip control chars and whitespace from URLs before reading the scheme.
        $scheme = strtolower(preg_replace('/[\x00-\x20]+/', '', $value));

        if (preg_match('/^(javascript|vbscript|data):/', $scheme)) {
            return '';
        }

        $escaped = htmlspecialchars($value, ENT_QUOTES, 'UTF-8', true);

        // Braces so the value cannot plant a smartcode for a later replacement pass; brackets as
        // in Helper::encodeShortcodeBrackets(), so it cannot plant a shortcode for do_shortcode().
        return str_replace(['{', '}', '[', ']'], ['&#123;', '&#125;', '&#x5B;', '&#x5D;'], $escaped);
    }

    /**
     * Parse the curly braced shortcode into array
     *
     * @param string $value
     *
     * @return mixed
     */
    public static function parseValue($value)
    {
        if (!is_array($value)) {
            return preg_split(
                '/{(.*?)}/',
                $value,
                -1,
                PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
            );
        }

        return $value;
    }

    /**
     * Declare all parsers and must be [private] static methods
     */

    /**
     * Parse loggedin user properties
     *
     * @param string $value
     *
     * @return string
     */
    private static function parseUserProperties($value, $form = null)
    {
        if ($user = wp_get_current_user()) {
            $prop = substr(str_replace(['{', '}'], '', $value), 5);

            if (false !== strpos($prop, 'meta.')) {
                $metaKey = substr($prop, strlen('meta.'));
                $metaKey = sanitize_text_field($metaKey);
                if (empty($metaKey) || ShortCodeParser::isDeniedUserProperty($metaKey)) {
                    return '';
                }
                $userId = $user->ID;
                $data = get_user_meta($userId, $metaKey, true);
                $data = Helper::safeUnserialize($data);
                if (!is_array($data)) {
                    return esc_html($data);
                }
                return esc_html(implode(',', $data));
            }

            if (ShortCodeParser::isDeniedUserProperty($prop)) {
                return '';
            }

            return esc_html($user->{$prop});
        }

        return '';
    }

    /**
     * Parse embedded post properties
     *
     * @param string $value
     *
     * @return string
     */
    private static function parsePostProperties($value, $form = null)
    {
        global $post;
        if (!$post) {
            return '';
        }

        $key = $prop = substr(str_replace(['{', '}'], '', $value), 11);

        if (false !== strpos($key, 'author.')) {
            $authorProperty = substr($key, strlen('author.'));
            $authorId = $post->post_author;
            if ($authorId && !ShortCodeParser::isDeniedUserProperty($authorProperty)) {
                $data = get_the_author_meta($authorProperty, $authorId);
                if (!is_array($data)) {
                    return esc_html($data);
                }
            }
            return '';
        } elseif (false !== strpos($key, 'meta.')) {
            $metaKey = substr($key, strlen('meta.'));
            $data = self::readPostMeta($post, $metaKey);
            if (!is_array($data)) {
                return esc_html($data);
            }
            return '';
        } elseif (false !== strpos($key, 'acf.')) {
            $metaKey = substr($key, strlen('acf.'));
            if (function_exists('get_field')) {
                if (ShortCodeParser::isDeniedEmbedPostAcfSelector($metaKey, $post) || post_password_required($post)) {
                    return '';
                }
                $data = get_field($metaKey, $post->ID, true);
                if (!is_array($data)) {
                    return esc_html($data);
                }
                return '';
            }
        }

        if ('permalink' == $prop) {
            return site_url(esc_attr(urldecode(wpFluentForm('request')->server('REQUEST_URI'))));
        }

        if (in_array($prop, ['post_content', 'post_excerpt', 'post_content_filtered'], true) && post_password_required($post)) {
            return '';
        }

        if ('post_password' !== $prop && property_exists($post, $prop)) {
            return esc_html($post->{$prop});
        }
        return '';
    }

    /**
     * Post meta for a render-time {embed_post.*} default; '' when denied or password-locked.
     *
     * @param \WP_Post $post
     * @param string $metaKey
     * @return mixed
     */
    private static function readPostMeta($post, $metaKey)
    {
        // The viewer is the visitor at render time, so their own password cookie decides.
        if (ShortCodeParser::isDeniedEmbedPostMetaKey($metaKey, $post) || post_password_required($post)) {
            return '';
        }

        return get_post_meta($post->ID, $metaKey, true);
    }

    /**
     * Parse WP Properties
     *
     * @param string $value
     *
     * @return string
     */
    private static function parseWPProperties($value, $form = null)
    {
        if ('{wp.admin_email}' == $value) {
            return esc_html(get_option('admin_email'));
        }
        if ('{wp.site_url}' == $value) {
            return esc_url(site_url());
        }
        if ('{wp.site_title}' == $value) {
            return esc_html(get_option('blogname'));
        }
        if ('{http_referer}' == $value) {
            return esc_url(wp_get_referer());
        }

        return '';
    }

    /**
     * Parse browser/user-agent properties
     *
     * @param string $value
     *
     * @return string
     */
    private static function parseBrowserProperties($value, $form = null)
    {
        $browser = new Browser();
        if ('{browser.name}' == $value) {
            return esc_html($browser->getBrowser());
        } elseif ('{browser.platform}' == $value) {
            return esc_html($browser->getPlatform());
        }

        return '';
    }

    /**
     * Parse ip shortcode
     *
     * @param string $value
     *
     * @return string
     */
    private static function parseIp($value, $form = null)
    {
        $rawIp = wpFluentForm('request')->getIp();
        $ip = sanitize_text_field($rawIp);
        return $ip ? esc_html($ip) : $value;
    }

    /**
     * Parse date shortcode
     *
     * @param string $value
     *
     * @return string
     */
    private static function parseDate($value, $form = null)
    {
        $format = substr(str_replace(['}', '{'], '', $value), 5);
        $date = date($format, strtotime(current_time('mysql')));
        return $date ? esc_html($date) : '';
    }

    /**
     * Parse request query param.
     *
     * @param string $value
     * @param \stdClass $form
     *
     * @return string
     */
    public static function parseQueryParam($value)
    {
        $exploded = explode('.', $value);
        $param = array_pop($exploded);
        $value = wpFluentForm('request')->get($param);

        if (!$value) {
            return '';
        }

        if (is_array($value)) {
            return sanitize_textarea_field(implode(', ', $value));
        }

        return sanitize_textarea_field($value);
    }

    /**
     * Generate random a string with prefix
     *
     * @param $value
     *
     * @return string
     */
    public static function parseRandomString($value)
    {
        $exploded = explode('.', $value);
        $prefix = array_pop($exploded);
        $value = $prefix . uniqid();

        return esc_html(apply_filters('fluentform/shortcode_parser_callback_random_string', $value, $prefix, new static()));
    }
}
