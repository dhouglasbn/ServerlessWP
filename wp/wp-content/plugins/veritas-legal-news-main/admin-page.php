<?php

if (!defined('ABSPATH')) {
    exit;
}

function vln_add_admin_page()
{
    add_menu_page(
        'Newsletter Subscribers', // Browser tab title
        'Subscribers',            // Menu text
        'manage_options',         // Who can open it
        'vln-subscribers',        // Page address
        'vln_render_admin_page',  // Function that shows the page
        'dashicons-email'         // Icon
    );
}

function vln_render_admin_page()
{
    global $wpdb;

    $table = $wpdb->prefix . 'vln_subscribers';
    // get_results returns all the rows in an object
    $subscribers = $wpdb->get_results("SELECT * FROM $table ORDER BY id DESC");
?>
    <div class="wrap">
        <h1>Newsletter Subscribers</h1>

        <?php if (isset($_GET['vln_sent'])) {
            $sent = absint($_GET['vln_sent']); ?>
            <div class="notice notice-success">
                <p>
                    <?php if ($sent > 0) { ?>
                        The newsletter was sent to <?php echo $sent ?>
                        subscriber<?php echo esc_html($sent === 1 ? '' : 's'); ?>.
                    <?php } else { ?>
                        Nothing was sent: there is no new news, or no confirmed subscribers.
                    <?php } ?>
                </p>
            </div>
        <?php } ?>

        <?php if (empty($subscribers)) {
        ?> <p>No subscribers yet</p>
        <?php
        } else {
        ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Email</th>
                        <th>Signed Up</th>
                        <th>Confirmed</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($subscribers as $subscriber) : ?>
                        <tr>
                            <td><?php echo esc_html($subscriber->email); ?></td>
                            <td><?php echo esc_html(
                                    vln_format_datetime($subscriber->created_at)
                                );
                                ?></td>
                            <td>
                                <?php echo empty($subscriber->confirmed_at) ? esc_html('Pending') :
                                    esc_html(vln_format_datetime($subscriber->confirmed_at)) ?>
                            </td>
                            <td>
                                <form
                                    action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                                    method="post">
                                    <input
                                        type="hidden"
                                        name="action"
                                        value="<?php echo esc_attr('vln_delete_subscriber'); ?>">
                                    <input
                                        type="hidden"
                                        name="subscriber_id"
                                        value="<?php echo esc_attr($subscriber->id); ?>">
                                    <?php wp_nonce_field(
                                        'vln_delete_subscriber_action',
                                        'vln_nonce'
                                    ); ?>
                                    <button
                                        type="submit"
                                        class="button"
                                        onclick="return confirm('Delete this subscriber?');">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div>
                <h2>Newsletter schedule</h2>

                <?php echo '<p>' . esc_html('Next newsletter: ' . wp_date(
                    'l, F j, Y, g:i a T',
                    wp_next_scheduled('vln_weekly_newsletter')
                )) . '</p>'
                ?>

                <form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post">
                    <input
                        type="hidden"
                        name="action"
                        value="<?php echo esc_attr('vln_send_now'); ?>">
                    <?php wp_nonce_field(
                        'vln_send_now_action',
                        'vln_nonce'
                    ); ?>
                    <button
                        type="submit"
                        class="button"
                        onclick="return confirm('Send the newsletter now?');">Send Now</button>
                </form>
            </div>
        <?php
        } ?>
    </div>
<?php
}

function vln_handle_delete_subscriber()
{
    if (!current_user_can('manage_options')) {
        wp_die('You are not allowed to do this.', '', ['response' => 403]);
    }

    // the nonce asks: did the request come from my page? and stops
    check_admin_referer('vln_delete_subscriber_action', 'vln_nonce');

    global $wpdb;
    $id = absint($_POST['subscriber_id'] ?? 0);
    $table = $wpdb->prefix . 'vln_subscribers';
    $wpdb->delete($table, ['id' => $id], ['%d']); // %d means id is a number

    wp_safe_redirect(wp_get_referer() ?: home_url('/'));
    exit;
}

function vln_format_datetime(string $date): string
{
    return wp_date('F j, Y, g:i a T', strtotime($date . ' UTC'));
}

function vln_send_newsletter_now()
{
    if (!current_user_can('manage_options')) {
        wp_die('You are not allowed to do this.', '', ['response' => 403]);
    }

    // the nonce asks: did the request come from my page? and stops
    check_admin_referer('vln_send_now_action', 'vln_nonce');

    $sent = vln_send_newsletter();
    $page = admin_url('admin.php?page=vln-subscribers');
    $url = add_query_arg('vln_sent', $sent, $page);
    wp_safe_redirect($url);
    exit;
}

add_action('admin_menu', 'vln_add_admin_page');
add_action('admin_post_vln_delete_subscriber', 'vln_handle_delete_subscriber');
add_action('admin_post_vln_send_now', 'vln_send_newsletter_now');
