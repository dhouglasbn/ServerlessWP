<?php

if (!defined('ABSPATH')) {
    exit;
}

function vln_send_newsletter(): int
{
    $news = vln_get_news();

    if (empty($news['items'])) {
        return 0;
    }

    $last_sent = get_option('vln_last_sent_date', '');
    $new_items = [];

    // Do not show last week news
    foreach ($news['items'] as $item) {
        if ($item['publication_date'] > $last_sent) {
            $new_items[] = $item;
        }
    }

    if (empty($new_items)) {
        return 0;
    }

    $news_text = '';

    foreach ($new_items as $item) {
        $news_text .= $item['title'] . "\n"
            . 'Published on ' . vln_format_date($item['publication_date']) . "\n"
            . $item['html_url'] . "\n\n";
    }

    global $wpdb;
    $table = $wpdb->prefix . 'vln_subscribers';
    $subscribers = $wpdb->get_results(
        "SELECT email, token, page_id FROM $table WHERE confirmed_at IS NOT NULL"
    );

    if ($wpdb->last_error) {
        error_log('Veritas Legal News: could not read the subscribers');
        return 0;
    }

    $subject = 'New IRS rules from Veritas Legal News';
    $sent = 0;

    foreach ($subscribers as $subscriber) {
        // we use the same unsubscribe link from confirm form
        $unsubscribe_link = add_query_arg(
            'vln_unsubscribe',
            $subscriber->token,
            vln_page_url((int) $subscriber->page_id)
        );

        $message = "Here are the latest IRS rules from the Federal Register:\n\n"
            . $news_text
            . "To unsubscribe:\n"
            . $unsubscribe_link;

        if (wp_mail($subscriber->email, $subject, $message)) {
            $sent++;
        } else {
            error_log('Veritas Legal News: could not send the newsletter to a subscriber');
        }
    }

    update_option(
        'vln_last_sent_date',
        max(array_column($new_items, 'publication_date')),
        false
    );

    return $sent;
}

function vln_schedule_newsletter()
{
    if (!wp_next_scheduled('vln_weekly_newsletter')) {
        $first_run = new DateTime('next monday 9:00', wp_timezone());
        wp_schedule_event($first_run->getTimestamp(), 'weekly', 'vln_weekly_newsletter');
    }
}

function vln_unschedule_newsletter()
{
    wp_clear_scheduled_hook('vln_weekly_newsletter');
}

// when anyone visits the site
add_action('init', 'vln_schedule_newsletter');

// when WP-Cron runs our weekly job.
add_action('vln_weekly_newsletter', 'vln_send_newsletter');
