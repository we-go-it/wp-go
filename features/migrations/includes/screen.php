<?php

/**
 * The Content Migrations screen, under Tools: the migrations new and applied,
 * a button that applies the new ones, and what the last run said. Loaded by
 * ../migrations.php in the admin (admin-post.php included).
 *
 * Applying only: reverting is the CLI's, as Craft's screen leaves it.
 */

if (!defined('ABSPATH')) {
    exit;
}

add_action('admin_menu', function (): void {
    $title = _x('Content Migrations', 'features/migrations/includes/screen.php', 'wp-go');
    $new = current_user_can('manage_options') ? count(wp_go_migrations_new()) : 0;
    $menu = $new > 0
        ? esc_html($title) . ' <span class="update-plugins count-' . $new . '"><span class="plugin-count">' . $new . '</span></span>'
        : esc_html($title);

    add_management_page($title, $menu, 'manage_options', WP_GO_MIGRATIONS_PAGE, 'wp_go_migrations_screen');
});

/** The transient the last run's results are kept in for the user's next view of the screen. */
function wp_go_migrations_result_key(): string
{
    return 'wp_go_migrations_result_' . get_current_user_id();
}

/**
 * The last run's results as notices: those applied, and the one that failed
 * with its error and output. Read once.
 */
function wp_go_migrations_notices(): void
{
    $key = wp_go_migrations_result_key();
    $last = get_transient($key);

    if (!$last) {
        return;
    }

    delete_transient($key);

    if (!empty($last['message'])) {
        echo '<div class="notice notice-error"><p>' . esc_html((string) $last['message']) . '</p></div>';
    }

    if (!empty($last['backup'])) {
        echo '<div class="notice notice-info"><p>' . sprintf(
            /* the backup's file */
            esc_html_x('The database was backed up to %s.', 'features/migrations/includes/screen.php', 'wp-go'),
            '<code>' . esc_html((string) $last['backup']) . '</code>'
        ) . '</p></div>';
    }

    $results = (array) ($last['results'] ?? []);
    $done = array_filter($results, fn ($result) => !empty($result['done']));
    $failed = array_filter($results, fn ($result) => empty($result['done']));

    if ($done) {
        echo '<div class="notice notice-success"><p>' . ($failed
            ? esc_html_x('Applied before the one that failed:', 'features/migrations/includes/screen.php', 'wp-go')
            : esc_html_x('Applied new migrations successfully.', 'features/migrations/includes/screen.php', 'wp-go')) . '</p><ul>';

        foreach ($done as $result) {
            echo '<li><code>' . esc_html((string) $result['name']) . '</code> (' . esc_html(number_format_i18n((float) $result['seconds'], 3)) . ' s)';
            wp_go_migrations_output((string) $result['output']);
            echo '</li>';
        }

        echo '</ul></div>';
    }

    foreach ($failed as $result) {
        echo '<div class="notice notice-error"><p>' . sprintf(
            /* the migration's name */
            esc_html_x('Couldn\'t apply %s. The rest are cancelled.', 'features/migrations/includes/screen.php', 'wp-go'),
            '<code>' . esc_html((string) $result['name']) . '</code>'
        ) . '</p>';

        if ($result['error'] !== '') {
            echo '<p>' . esc_html((string) $result['error']) . '</p>';
        }

        wp_go_migrations_output((string) $result['output']);

        echo '<p>' . esc_html_x('What it wrote was rolled back, unless it overrides up(): then it was left as it got to.', 'features/migrations/includes/screen.php', 'wp-go') . '</p></div>';
    }
}

/** What a migration printed, in a box, when it printed anything. */
function wp_go_migrations_output(string $output): void
{
    if (trim($output) !== '') {
        echo '<pre>' . esc_html($output) . '</pre>';
    }
}

function wp_go_migrations_screen(): void
{
    $new = wp_go_migrations_new();
    $history = wp_go_migrations_history();
    $format = get_option('date_format') . ' ' . get_option('time_format');
    ?>
    <div class="wrap wg-migrations">
        <h1><?php echo esc_html(_x('Content Migrations', 'features/migrations/includes/screen.php', 'wp-go')); ?></h1>
        <p>
            <?php
            echo wp_kses(sprintf(
                /* 1: the folder the migrations are in, 2: the command that writes one */
                _x('Content migrations in %1$s change the site\'s content, once each, in the order of their names, on every environment. Write one with %2$s.', 'features/migrations/includes/screen.php', 'wp-go'),
                '<code>' . esc_html(wp_go_migrations_path()) . '</code>',
                '<code>wp migrations create &lt;name&gt;</code>'
            ), ['code' => []]);
            ?>
        </p>

        <?php wp_go_migrations_notices(); ?>

        <?php if ($new) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="wp_go_migrations_apply">
                <?php wp_nonce_field('wp_go_migrations_apply'); ?>
                <p>
                    <label>
                        <input type="checkbox" name="backup" value="1" checked>
                        <?php echo esc_html(_x('Back up the database first. If the backup fails, nothing is applied.', 'features/migrations/includes/screen.php', 'wp-go')); ?>
                    </label>
                </p>
                <?php submit_button(_x('Apply new migrations', 'features/migrations/includes/screen.php', 'wp-go')); ?>
            </form>
        <?php else : ?>
            <p><?php echo esc_html(_x('No pending content migrations.', 'features/migrations/includes/screen.php', 'wp-go')); ?></p>
        <?php endif; ?>

        <?php if ($new || $history) : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html(_x('Name', 'features/migrations/includes/screen.php', 'wp-go')); ?></th>
                        <th><?php echo esc_html(_x('Status', 'features/migrations/includes/screen.php', 'wp-go')); ?></th>
                        <th><?php echo esc_html(_x('Apply Time', 'features/migrations/includes/screen.php', 'wp-go')); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($new as $name) : ?>
                        <tr>
                            <td><code><?php echo esc_html($name); ?></code></td>
                            <td><?php echo esc_html(_x('New', 'features/migrations/includes/screen.php', 'wp-go')); ?></td>
                            <td></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php foreach ($history as $name => $applied) : ?>
                        <tr>
                            <td><code><?php echo esc_html($name); ?></code></td>
                            <td><?php echo esc_html(_x('Applied', 'features/migrations/includes/screen.php', 'wp-go')); ?></td>
                            <td><?php echo esc_html((string) wp_date($format, (int) strtotime($applied . ' UTC'))); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}

/** Applies every new migration, keeps what it said for the screen, and goes back to it. */
function wp_go_migrations_apply(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html_x('You are not allowed to apply migrations.', 'features/migrations/includes/screen.php', 'wp-go'), '', ['response' => 403]);
    }

    check_admin_referer('wp_go_migrations_apply');

    $last = ['results' => [], 'message' => '', 'backup' => ''];

    try {
        if (!empty($_POST['backup'])) {
            $last['backup'] = wp_go_migrations_backup();
        }

        $last['results'] = wp_go_migrations_batch(wp_go_migrations_new(), true);
    } catch (RuntimeException $e) {
        // a run that could not start: no backup, or the lock is held
        $last['message'] = $e->getMessage();
    }

    set_transient(wp_go_migrations_result_key(), $last, 5 * MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('tools.php?page=' . WP_GO_MIGRATIONS_PAGE));
    exit;
}

add_action('admin_post_wp_go_migrations_apply', 'wp_go_migrations_apply');
