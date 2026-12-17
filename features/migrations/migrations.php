<?php

/**
 * WP-Go's migrations feature (../../wp-go.php), loaded once turned on in the
 * WP-Go screen: Craft CMS's content migrations, for WordPress.
 *
 * A content migration is a PHP file that changes the site's content (posts,
 * meta, options, terms) and, if it can, changes it back. They are applied in
 * the order of their names, once each, on every environment: what a site has
 * applied is kept in a table of its own (wp_go_migrations_table()).
 *
 * The files are named `m<yymmdd>_<hhmmss>_<name>.php` and hold a class of the
 * same name in the `WpGo\ContentMigrations` namespace, extending
 * `WpGo\Migration` (includes/migration.php): safeUp() and safeDown() are what
 * it writes, run in a database transaction. `wp migrations create <name>`
 * writes one from a template.
 *
 * They live in the migrations folder of the site (wp_go_migrations_path()):
 * on Bedrock, `migrations/` in the project's root, outside the web root, as
 * Craft's; elsewhere, `migrations/` in the active theme. Filter
 * `wp_go_migrations/path` to put them somewhere else.
 *
 * This file is the table, the folder and the history: all a request that
 * reaches here needs. The rest is loaded in the admin and under WP-CLI only,
 * never on a front-end request:
 *
 *   includes/migration.php   the base class a migration extends (admin, WP-CLI)
 *   includes/run.php         running, reverting, marking and creating them (admin, WP-CLI)
 *   includes/backup.php      the database backed up before they run (admin, WP-CLI)
 *   includes/screen.php      the Tools > Content Migrations screen (admin)
 *   includes/cli.php         `wp migrations` (WP-CLI)
 */

if (!defined('ABSPATH')) {
    exit;
}

/** The screen's page, under Tools. */
const WP_GO_MIGRATIONS_PAGE = 'wg-migrations';

/** The table's schema version: a change of it runs dbDelta() again. */
const WP_GO_MIGRATIONS_DB_VERSION = 1;

/** The longest migration name the table holds, in characters: its column's. */
const WP_GO_MIGRATIONS_NAME_MAX = 180;

/** What a migration's name looks like: `m230415_101500_replace_hero_block`. */
const WP_GO_MIGRATIONS_PATTERN = '/^m\d{6}_\d{6}_\w+$/';

if (is_admin() || (defined('WP_CLI') && WP_CLI)) {
    require __DIR__ . '/includes/migration.php';
    require __DIR__ . '/includes/run.php';
    require __DIR__ . '/includes/backup.php';
}

if (is_admin()) {
    require __DIR__ . '/includes/screen.php';
}

if (defined('WP_CLI') && WP_CLI) {
    require __DIR__ . '/includes/cli.php';
}

function wp_go_migrations_table(): string
{
    global $wpdb;

    return $wpdb->prefix . 'wp_go_migrations';
}

/**
 * The table, created or brought to WP_GO_MIGRATIONS_DB_VERSION. One row a
 * migration applied:
 *
 *   name     the migration's name; unique, compared byte for byte
 *   applied  when it was applied, in UTC
 */
function wp_go_migrations_install(): void
{
    global $wpdb;

    $version = (int) get_option('wp_go_migrations_db');

    if ($version === WP_GO_MIGRATIONS_DB_VERSION) {
        return;
    }

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table = wp_go_migrations_table();
    // the binary collation of the table's character set: the default one
    // takes two names that differ in their case for the same
    $binary = $wpdb->charset ? 'COLLATE ' . $wpdb->charset . '_bin ' : '';

    dbDelta("CREATE TABLE $table (
  name varchar(" . WP_GO_MIGRATIONS_NAME_MAX . ") {$binary}NOT NULL,
  applied datetime NOT NULL,
  PRIMARY KEY  (name)
) {$wpdb->get_charset_collate()};");

    update_option('wp_go_migrations_db', WP_GO_MIGRATIONS_DB_VERSION, true);
}

wp_go_migrations_install();

/**
 * The folder the migrations are in, without a trailing slash. On Bedrock (a
 * config/application.php in the project's root) the root's `migrations`,
 * outside the web root; elsewhere the active theme's.
 */
function wp_go_migrations_path(): string
{
    $root = dirname(WP_CONTENT_DIR, 2);
    $path = is_file($root . '/config/application.php') ? $root . '/migrations' : get_stylesheet_directory() . '/migrations';

    return untrailingslashit((string) apply_filters('wp_go_migrations/path', $path));
}

/**
 * What the site has applied, [name => when, 'Y-m-d H:i:s' in UTC], the last
 * name first. Read from the table every time, never cached: a dump imported
 * under a persistent object cache would otherwise answer with the old site's.
 *
 * @return array<string,string>
 */
function wp_go_migrations_history(): array
{
    global $wpdb;

    $table = wp_go_migrations_table();
    $rows = $wpdb->get_results("SELECT name, applied FROM $table ORDER BY name DESC", ARRAY_A);
    $history = [];

    foreach ((array) $rows as $row) {
        $history[ (string) $row['name'] ] = (string) $row['applied'];
    }

    return $history;
}

/**
 * The migrations in the folder that haven't been applied, by name, the
 * oldest first. Files whose name isn't a migration's (WP_GO_MIGRATIONS_PATTERN,
 * up to WP_GO_MIGRATIONS_NAME_MAX characters) are left out; none if the
 * folder isn't there.
 *
 * @return string[]
 */
function wp_go_migrations_new(): array
{
    $path = wp_go_migrations_path();

    if (!is_dir($path)) {
        return [];
    }

    $applied = wp_go_migrations_history();
    $new = [];

    foreach ((array) scandir($path) as $file) {
        if (!str_ends_with((string) $file, '.php')) {
            continue;
        }

        $name = substr((string) $file, 0, -4);

        if (strlen($name) <= WP_GO_MIGRATIONS_NAME_MAX && preg_match(WP_GO_MIGRATIONS_PATTERN, $name) && !isset($applied[ $name ])) {
            $new[] = $name;
        }
    }

    sort($new, SORT_STRING);

    return $new;
}
