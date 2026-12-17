<?php

/**
 * Running the migrations: applying them, reverting them, marking them as done
 * without running them, and writing a new one. What the screen and `wp
 * migrations` share. Loaded by ../migrations.php in the admin and under
 * WP-CLI.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * How many database errors wpdb has listed so far. wpdb returns false on a
 * failed query and goes on, where Craft's throws; it lists every error in
 * $EZSQL_ERROR, the suppressed ones too, so the count tells whether a query
 * failed in between.
 */
function wp_go_migrations_errors(): int
{
    return count((array) ($GLOBALS['EZSQL_ERROR'] ?? []));
}

/**
 * Throws the first database error listed after the $since there were
 * (a count from wp_go_migrations_errors()). The queries that only ask (DESCRIBE, SHOW)
 * don't count: dbDelta() asks about a table that isn't there that way.
 */
function wp_go_migrations_check_errors(int $since): void
{
    foreach (array_slice(array_values((array) ($GLOBALS['EZSQL_ERROR'] ?? [])), $since) as $error) {
        $query = trim((string) ($error['query'] ?? ''));

        if (preg_match('/^(DESCRIBE|SHOW)\b/i', $query)) {
            continue;
        }

        throw new RuntimeException(sprintf(
            'Database error: %s (query: %s)',
            (string) ($error['error_str'] ?? ''),
            mb_substr($query, 0, 300)
        ));
    }
}

/**
 * A migration, made from its file. It has to be named as a migration is, be
 * in the folder, and hold the class of its name in WpGo\ContentMigrations.
 */
function wp_go_migrations_instance(string $name): WpGo\Migration
{
    if (!preg_match(WP_GO_MIGRATIONS_PATTERN, $name) || strlen($name) > WP_GO_MIGRATIONS_NAME_MAX) {
        throw new RuntimeException(sprintf('"%s" isn\'t a migration\'s name.', $name));
    }

    $file = wp_go_migrations_path() . '/' . $name . '.php';

    if (!is_file($file)) {
        throw new RuntimeException(sprintf('%s isn\'t there.', $file));
    }

    require_once $file;

    $class = 'WpGo\\ContentMigrations\\' . $name;

    if (!class_exists($class, false) || !is_subclass_of($class, 'WpGo\\Migration')) {
        throw new RuntimeException(sprintf('%s should hold the class %s, extending WpGo\\Migration.', $file, $class));
    }

    return new $class();
}

/**
 * Applies a migration, or reverts it, and writes the history: the name added,
 * or taken out. A migration that throws, or refuses, is rolled back (what
 * its transaction covers) and isn't written.
 *
 * With $live its output is printed as it comes (the CLI's); without, it is
 * kept in the result.
 *
 * @return array{name:string, up:bool, done:bool, seconds:float, output:string, error:string}
 *   done is whether it went through; error is what stopped it, '' when it only refused
 */
function wp_go_migrations_run(string $name, bool $up, bool $live = false): array
{
    global $wpdb;

    $result = ['name' => $name, 'up' => $up, 'done' => false, 'seconds' => 0.0, 'output' => '', 'error' => ''];
    $start = microtime(true);

    if (!$live) {
        ob_start();
    }

    try {
        $errors = wp_go_migrations_errors();
        $migration = wp_go_migrations_instance($name);
        $done = ($up ? $migration->up() : $migration->down()) !== false;

        // an up() or down() that overrides the transaction's
        wp_go_migrations_check_errors($errors);

        if ($done) {
            $table = wp_go_migrations_table();
            $written = $up
                ? $wpdb->insert($table, ['name' => $name, 'applied' => gmdate('Y-m-d H:i:s')], ['%s', '%s'])
                : $wpdb->delete($table, ['name' => $name], ['%s']);

            if ($written === false) {
                $result['error'] = sprintf('%s went through but could not be recorded, so it would run again: %s', $name, $wpdb->last_error);
            } else {
                $result['done'] = true;
            }
        }
    } catch (Throwable $e) {
        $result['error'] = $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    } finally {
        if (!$live) {
            $result['output'] = (string) ob_get_clean();
        }
    }

    $result['seconds'] = microtime(true) - $start;

    // After a rollback the object cache (Redis, or this request's) holds
    // values the database never kept; after a success, what another request
    // cached meanwhile is old.
    wp_cache_flush();

    return $result;
}

/**
 * Takes the lock that keeps two runs from overlapping: a MySQL named lock,
 * dropped with the connection, so a crash leaves none behind.
 */
function wp_go_migrations_lock(): void
{
    global $wpdb;

    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', wp_go_migrations_lock_name())) === '0') {
        throw new RuntimeException('Migrations are already running.');
    }
}

function wp_go_migrations_unlock(): void
{
    global $wpdb;

    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', wp_go_migrations_lock_name()));
}

/** The lock's name: this site's database and tables. */
function wp_go_migrations_lock_name(): string
{
    global $wpdb;

    return 'wp_go_migrations_' . md5(DB_NAME . $wpdb->prefix);
}

/**
 * Applies, or reverts, the migrations named, in the order given, under the
 * lock, and stops at the first that isn't done: the rest are cancelled, as
 * Craft's.
 *
 * Names another process has applied (up) or reverted (down) while this
 * waited are dropped. $before($name) is called before each, $after($result)
 * after each.
 *
 * What it does around them:
 *
 *  - no time limit, and it goes on if the browser goes away;
 *  - WordPress's filter on the content of what a migration saves is off:
 *    with no user logged in (WP-CLI) it would strip iframes and scripts from
 *    every post a migration saves, and one migration has to do the same from
 *    the CLI and from the screen;
 *  - once any was done, `wp_go_migrations/ran` ($names done, $up), and the
 *    static copy purged: a migration writing with $wpdb fires no save hook,
 *    so nothing else would.
 *
 * @param string[] $names
 * @return array<int,array{name:string, up:bool, done:bool, seconds:float, output:string, error:string}>
 * @throws RuntimeException When another run holds the lock.
 */
function wp_go_migrations_batch(array $names, bool $up, bool $live = false, ?callable $before = null, ?callable $after = null): array
{
    wp_go_migrations_lock();


    $results = [];
    $filtered = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;

    try {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        ignore_user_abort(true);
        wp_raise_memory_limit('admin');

        if ($filtered) {
            kses_remove_filters();
        }

        $history = wp_go_migrations_history();
        $names = array_values(array_filter($names, fn ($name) => $up ? !isset($history[ $name ]) : isset($history[ $name ])));

        foreach ($names as $name) {
            if ($before) {
                $before($name);
            }

            $result = wp_go_migrations_run($name, $up, $live);
            $results[] = $result;

            if ($after) {
                $after($result);
            }

            if (!$result['done']) {
                break;
            }
        }
    } finally {
        if ($filtered) {
            kses_init_filters();
        }

        wp_go_migrations_unlock();
    }

    $done = array_column(array_filter($results, fn ($result) => $result['done']), 'name');

    if ($done) {
        do_action('wp_go_migrations/ran', $done, $up);

        if (function_exists('wp_go_cache_tags_purge_all')) {
            wp_go_cache_tags_purge_all();
        }
    }

    return $results;
}

/**
 * What `to` and `mark` have to do to reach a migration: [$up, the names].
 * $target is a full name or its `yymmdd_hhmmss`, with or without the `m`.
 *
 * Among the new ones: up, all the new ones up to and including it. In the
 * history: down, those applied after it, the last first (not itself).
 *
 * @return array{0:bool, 1:string[]}
 * @throws RuntimeException When none matches, or several do.
 */
function wp_go_migrations_between(string $target): array
{
    $new = wp_go_migrations_new();
    $history = array_keys(wp_go_migrations_history());

    if (preg_match('/^m?(\d{6}_\d{6})$/', $target, $match)) {
        $matches = array_values(array_filter(array_merge($new, $history), fn ($name) => str_starts_with($name, 'm' . $match[1] . '_')));
    } else {
        $matches = array_values(array_filter(array_merge($new, $history), fn ($name) => $name === $target));
    }

    if (count($matches) !== 1) {
        throw new RuntimeException(sprintf(
            $matches ? 'More than one migration matches "%s": give its whole name.' : 'No migration matches "%s".',
            $target
        ));
    }

    $name = $matches[0];

    if (in_array($name, $new, true)) {
        return [true, array_values(array_filter($new, fn ($candidate) => strcmp($candidate, $name) <= 0))];
    }

    return [false, array_values(array_filter($history, fn ($candidate) => strcmp($candidate, $name) > 0))];
}

/**
 * Writes the history without running anything: the names added (up) or taken
 * out. For a site built with what the migrations do already in it. Under the
 * lock; a write that fails throws.
 *
 * @param string[] $names
 * @throws RuntimeException
 */
function wp_go_migrations_mark(array $names, bool $up): void
{
    global $wpdb;

    wp_go_migrations_lock();

    try {
        $table = wp_go_migrations_table();
        $history = wp_go_migrations_history();

        foreach ($names as $name) {
            if ($up === isset($history[ $name ])) {
                continue;
            }

            $written = $up
                ? $wpdb->insert($table, ['name' => $name, 'applied' => gmdate('Y-m-d H:i:s')], ['%s', '%s'])
                : $wpdb->delete($table, ['name' => $name], ['%s']);

            if ($written === false) {
                throw new RuntimeException(sprintf('The history could not be written for %s: %s', $name, $wpdb->last_error));
            }
        }
    } finally {
        wp_go_migrations_unlock();
    }
}

/**
 * Writes a new migration, named for now, from the template, and returns its
 * path.
 *
 * @throws RuntimeException When the name isn't letters, digits and underscores,
 *   it makes the name too long, the file is there, or it can't be written.
 */
function wp_go_migrations_create(string $name): string
{
    if (!preg_match('/^\w+$/', $name)) {
        throw new RuntimeException('The migration name should contain letters, digits and/or underscore characters only.');
    }

    $full = 'm' . gmdate('ymd_His') . '_' . $name;

    if (strlen($full) > WP_GO_MIGRATIONS_NAME_MAX) {
        throw new RuntimeException(sprintf('The migration name is too long: %d characters at most, with its date.', WP_GO_MIGRATIONS_NAME_MAX));
    }

    $path = wp_go_migrations_path();
    $file = $path . '/' . $full . '.php';

    if (file_exists($file)) {
        throw new RuntimeException(sprintf('%s is there already.', $file));
    }

    if (!wp_mkdir_p($path) || file_put_contents($file, wp_go_migrations_template($full)) === false) {
        throw new RuntimeException(sprintf('%s could not be written.', $file));
    }

    return $file;
}

/** The file of a new migration, as Craft's template. */
function wp_go_migrations_template(string $name): string
{
    return str_replace('<name>', $name, <<<'PHP'
<?php

namespace WpGo\ContentMigrations;

use WpGo\Migration;

/**
 * <name> migration.
 *
 * Runs in a transaction: throw, or return false, and nothing is kept. A failed query throws
 * on its own; a WP_Error doesn't, so check for it. wp_update_post() and update_post_meta() take
 * slashed values: wp_slash() what you read from the database.
 */
class <name> extends Migration
{
    public function safeUp()
    {
        // Place migration code here...
    }

    public function safeDown()
    {
        echo "<name> cannot be reverted.\n";

        return false;
    }
}

PHP);
}
