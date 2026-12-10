<?php

if (!defined('ABSPATH')) {
    exit; // Prevents users from running this file directly via its URL.
}
const VLN_DB_VERSION = '3';

function vln_newsletter_shortcode()
{
    wp_enqueue_style('vln-style');

    $html = '<form id="vln-newsletter" class="vln-form" method="post" '
        . 'action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="vln_subscribe">'
        . '<input type="hidden" name="vln_page" value="'
        . esc_attr(get_the_ID()) . '">'
        . wp_nonce_field('vln_subscribe', 'vln_nonce', true, false)
        . '<label for="vln-email">Email address</label>'
        . '<input type="email" id="vln-email" name="vln_email" '
        . 'autocomplete="email" required>'
        . '<button type="submit">Subscribe</button>'
        . '</form>
        <p class="vln-note">We only use your email to send you this newsletter. 
        Read our <a href="'
        . esc_url(get_privacy_policy_url()) . '">Privacy Policy</a>.</p>';

    $status = sanitize_key($_GET['vln_status'] ?? '');
    $message = vln_newsletter_message($status);
    if (!empty($message)) {
        $html .= '<p class="vln-message">' . esc_html($message) . '</p>';
    }

    return $html;
}

function vln_handle_subscribe()
{
    $nonce = sanitize_text_field(wp_unslash($_POST['vln_nonce'] ?? ''));

    if (!wp_verify_nonce($nonce, 'vln_subscribe')) {
        vln_newsletter_redirect('expired');
    }

    $email = sanitize_text_field(wp_unslash($_POST['vln_email'] ?? ''));

    if (!is_email($email)) {
        vln_newsletter_redirect('invalid');
    }

    $page_id = absint($_POST['vln_page'] ?? 0);
    $status = vln_save_subscriber($email, $page_id);
    vln_newsletter_redirect($status);
}

function vln_newsletter_message(string $status): string
{
    $messages = array(
        'success' => 'Thank you! Please check your inbox to confirm your subscription.',
        'confirmed' => 'Your subscription is confirmed. Welcome!',
        'unsubscribed' => 'You have been unsubscribed.',
        'invalid_link' => 'This link is no longer valid.',
        'invalid' => 'Please enter a valid email address.',
        'expired' => 'The form expired. Please try again.',
        'error' => 'Something went wrong. Please try again later.'
    );

    return $messages[$status] ?? '';
}

function vln_newsletter_redirect(string $status)
{
    $page = wp_get_referer() ?: home_url('/');
    $url = add_query_arg('vln_status', $status, $page);

    wp_safe_redirect($url . '#vln-newsletter');
    exit;
}

function vln_create_table()
{
    global $wpdb;

    $table = $wpdb->prefix . 'vln_subscribers';
    $charset = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        email varchar(100) NOT NULL,
        token char(32) NOT NULL,
        page_id bigint(20) unsigned NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        confirmed_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY email (email)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
}

function vln_save_subscriber(string $email, int $page_id): string
{
    global $wpdb;

    $table = $wpdb->prefix . 'vln_subscribers';
    $subscriber = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT token, confirmed_at FROM $table WHERE email = %s",
            $email
        )
    );

    if ($subscriber && $subscriber->confirmed_at !== null) {
        return 'success';
    }

    if ($subscriber) {
        $token = $subscriber->token;
    } else {
        $token = bin2hex(random_bytes(16));
        $saved = $wpdb->insert(
            $table,
            [
                'email' => $email,
                'token' => $token,
                'page_id' => $page_id,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
            // means email, token and created_at are texts(%s)
            // page_id is a number(%d)
            ['%s', '%s', '%d', '%s']
        );
        if (!$saved) {
            error_log('Veritas Legal News: could not save a subscriber');
            return 'error';
        }
    }

    if (!vln_send_confirmation($email, $token, vln_page_url($page_id))) {
        error_log('Veritas Legal News: could not send a confirmation email');
        return 'error';
    }
    return 'success';
}

function vln_send_confirmation(string $email, string $token, string $page): bool
{
    $confirm_link = add_query_arg('vln_confirm', $token, $page);
    $unsubscribe_link = add_query_arg('vln_unsubscribe', $token, $page);

    $subject = 'Please confirm your subscription';
    $message = "Thank you for signing up for Veritas Legal News.\n\n"
        . "Click this link to confirm your subscription:\n"
        . $confirm_link . "\n\n"
        . "If you didn't sign up, just ignore this email.\n\n"
        . "To unsubscribe at any time:\n"
        . $unsubscribe_link;

    return wp_mail($email, $subject, $message);
}

/**
 * As I'm creating table during plugin activation
 * People won't be activating every time they change the db
 * So i'm preventing version conflicts
 */
function vln_update_database()
{
    if (get_option('vln_db_version') !== VLN_DB_VERSION) {
        vln_create_table();
        update_option('vln_db_version', VLN_DB_VERSION);
    }
}

function vln_handle_confirm()
{
    $token = sanitize_key($_GET['vln_confirm'] ?? '');

    if ($token === '') {
        return;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'vln_subscribers';
    $subscriber = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT id, confirmed_at FROM $table WHERE token = %s",
            $token
        )
    );

    if (!$subscriber) {
        $status = 'invalid_link';
    } else {
        if ($subscriber->confirmed_at === null) {
            $wpdb->update(
                $table,
                ['confirmed_at' => gmdate('Y-m-d H:i:s')],
                ['id' => $subscriber->id],
                ['%s'],
                ['%d']
            );
        }
        $status = 'confirmed';
    }

    $url = add_query_arg('vln_status', $status, remove_query_arg('vln_confirm'));
    wp_safe_redirect($url . '#vln-newsletter');
    exit;
}

function vln_handle_unsubscribe()
{
    $token = sanitize_key($_GET['vln_unsubscribe'] ?? '');

    if ($token === '') {
        return;
    }

    global $wpdb;
    $table = $wpdb->prefix . 'vln_subscribers';
    $deleted = $wpdb->delete(
        $table,
        array('token' => $token)
    );

    $status = 'unsubscribed';

    if (!$deleted) {
        $status = 'invalid_link';
    }

    $url = add_query_arg('vln_status', $status, remove_query_arg('vln_unsubscribe'));
    wp_safe_redirect($url . '#vln-newsletter');
    exit;
}

function vln_page_url(int $page_id): string
{
    return get_permalink($page_id) ?: home_url('/');
}

add_shortcode('vln_newsletter', 'vln_newsletter_shortcode');

// subscribe form submit
add_action('admin_post_vln_subscribe', 'vln_handle_subscribe');

// subscribe form submit from visitor
add_action('admin_post_nopriv_vln_subscribe', 'vln_handle_subscribe');

// when plugins are loaded
add_action('plugins_loaded', 'vln_update_database');

// when every page that has our token loads
add_action('template_redirect', 'vln_handle_confirm');

// when every page that has our token loads
add_action('template_redirect', 'vln_handle_unsubscribe');
