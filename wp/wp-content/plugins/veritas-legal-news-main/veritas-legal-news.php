<?php

/**
 * Plugin Name: Veritas Legal News
 * Description: Shows the latest IRS rules from the Federal Register with the [vln_legal_news] shortcode. Provides a newsletter subscription with [vln_newsletter] shortcode.
 * Version: 1.5.0
 * Requires at least: 5.4
 * Requires PHP: 7.4
 * Author: Dhouglas Bandeira
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
    exit; // Prevents users from running this file directly via its URL.
}

require_once __DIR__ . '/newsletter.php';
require_once __DIR__ . '/admin-page.php';
require_once __DIR__ . '/sender.php';

function vln_legal_news_shortcode($atts = [])
{
    $news = vln_get_news();
    if (empty($news)) {
        return '<p>News is unavailable right now.</p>';
    }

    wp_enqueue_style('vln-style');
    $html = '<ul class="vln-news">';

    $atts = shortcode_atts(['count' => 5], $atts);
    $abs_count = absint($atts['count']);
    $limit = $abs_count > 0 ? $abs_count : 5;
    // capping the news list
    $filtered_news = array_slice($news['items'], 0, $limit);
    foreach ($filtered_news as $item) {
        $published = 'Published on ' . vln_format_date($item['publication_date'] ?? '');
        $html .= '<li>'
            . '<a href="' . esc_url($item['html_url']) . '"'
            . ' target="_blank" rel="noreferrer">'
            . esc_html($item['title']) . '</a>';
        if (!empty($item['abstract'])) {
            $html .= '<p>'
                . esc_html(wp_trim_words($item['abstract'], 25))
                . '</p>';
        }
        $html .= '<p><strong>' . esc_html($published) . '</strong></p>'
            . '</li>';
    }
    $html .= '</ul>';
    $updated = 'Updated on ' . wp_date('F j, Y, g:i a T', $news['fetched_at']);

    return $html . '<p class="vln-updated">' . esc_html($updated) . '</p>';
}

function vln_get_news()
{
    $cached = get_transient('vln_news');

    if ($cached !== false) {
        return $cached;
    }
    $url = 'https://www.federalregister.gov/api/v1/documents.json'
        . '?per_page=5&order=newest'
        . '&conditions[agencies][]=internal-revenue-service'
        . '&fields[]=title&fields[]=html_url&fields[]=publication_date'
        . '&fields[]=abstract&conditions[type][]=RULE'
        . '&conditions[type][]=PRORULE';

    $response = wp_remote_get($url, ['timeout' => 10]);

    if (is_wp_error($response)) {
        error_log('Veritas Legal News: ' . $response->get_error_message());
        return vln_get_backup_news();
    }

    $status = wp_remote_retrieve_response_code($response);

    if ($status !== 200) {
        error_log('Veritas Legal News: the API returned status ' . $status);
        return vln_get_backup_news();
    }

    $data = json_decode(wp_remote_retrieve_body($response), true);

    if (empty($data['results'])) {
        error_log('Veritas Legal News: the API returned no results');
        return vln_get_backup_news();
    }

    $news = [
        'items' => $data['results'],
        'fetched_at' => time(),
    ];

    set_transient('vln_news', $news, 6 * HOUR_IN_SECONDS);

    // create a backup with no expiration.
    // $autoload false tells WP not to load it on every page.
    update_option('vln_news_backup', $news, false);

    return $news;
}

function vln_get_backup_news()
{
    $old_news = get_option('vln_news_backup', []);
    set_transient('vln_news', $old_news, 10 * MINUTE_IN_SECONDS);
    return $old_news;
}

function vln_format_date(string $date): string
{
    return wp_date('F j, Y', strtotime($date), new DateTimeZone('UTC'));
}

function vln_register_styles()
{
    wp_register_style('vln-style', plugins_url('style.css', __FILE__), [], '1.5.0');
}

add_action('wp_enqueue_scripts', 'vln_register_styles'); // when the header is built
add_shortcode('vln_legal_news', 'vln_legal_news_shortcode');
register_activation_hook(__FILE__, 'vln_create_table'); // when we activate this plugin
register_deactivation_hook(__FILE__, 'vln_unschedule_newsletter'); // when we deactivate this plugin
