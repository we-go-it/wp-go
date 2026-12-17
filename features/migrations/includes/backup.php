<?php

/**
 * The database backed up before migrations run, as Craft does: a gzipped
 * mysqldump in the project's storage/backups, the last
 * WP_GO_MIGRATIONS_BACKUPS kept. Loaded by ../migrations.php in the admin and
 * under WP-CLI.
 */

if (!defined('ABSPATH')) {
    exit;
}

/** How many backups are kept, as Craft's maxBackups: `wp_go_migrations/max_backups`. */
const WP_GO_MIGRATIONS_BACKUPS = 20;

/** Where else the dump's program is looked for: a web server's PATH is often shorter than a shell's. */
const WP_GO_MIGRATIONS_DUMP_FOLDERS = ['/usr/bin', '/usr/local/bin', '/usr/local/mysql/bin', '/opt/homebrew/bin'];

/**
 * The folder the backups are in, without a trailing slash: `storage/backups`
 * in a Bedrock project's root. '' elsewhere, as no folder is surely outside
 * the web root, where anyone could download the database: filter
 * `wp_go_migrations/backup_path` to give one.
 */
function wp_go_migrations_backup_path(): string
{
    $root = dirname(WP_CONTENT_DIR, 2);
    $path = is_file($root . '/config/application.php') ? $root . '/storage/backups' : '';

    return untrailingslashit((string) apply_filters('wp_go_migrations/backup_path', $path));
}

/**
 * The program that dumps: the server's own (MariaDB's and MySQL's don't
 * always read each other), or the other. '' when there's none. Filter
 * `wp_go_migrations/dump_program` for one somewhere else.
 */
function wp_go_migrations_dump_program(): string
{
    global $wpdb;

    $names = stripos((string) $wpdb->db_server_info(), 'mariadb') !== false ? ['mariadb-dump', 'mysqldump'] : ['mysqldump', 'mariadb-dump'];
    $folders = array_filter(array_merge(explode(PATH_SEPARATOR, (string) getenv('PATH')), WP_GO_MIGRATIONS_DUMP_FOLDERS));
    $program = '';

    foreach ($names as $name) {
        foreach ($folders as $folder) {
            // silent: a folder outside open_basedir is a warning
            if (@is_executable("$folder/$name")) {
                $program = "$folder/$name";
                break 2;
            }
        }
    }

    return (string) apply_filters('wp_go_migrations/dump_program', $program);
}

/**
 * The dump's command, a list: run without a shell, so nothing needs quoting.
 * The password isn't in it, as any user of the server can list commands.
 *
 * @return string[]
 */
function wp_go_migrations_dump_command(string $program): array
{
    global $wpdb;

    [$host, $port, $socket] = $wpdb->parse_db_host(DB_HOST) ?: [DB_HOST, null, null];
    $maria = stripos((string) $wpdb->db_server_info(), 'mariadb') !== false;

    return array_values(array_filter([
        $program,
        // first, or it isn't read: not the server user's own ~/.my.cnf
        '--no-defaults',
        '--user=' . DB_USER,
        $host ? '--host=' . $host : '',
        $port ? '--port=' . $port : '',
        $socket ? '--socket=' . $socket : '',
        '--default-character-set=' . ($wpdb->charset ?: 'utf8mb4'),
        '--add-drop-table',
        '--no-tablespaces',
        // the tables as they were at one moment, without locking them. From
        // MySQL 8.0.32 it asks for a privilege sites don't have: they're locked
        $maria || version_compare($wpdb->db_version(), '8.0.32', '<') ? '--single-transaction' : '',
        DB_NAME,
    ]));
}

/**
 * Backs up the whole database and returns the file's path. Written under
 * another name until it's whole, so a file there is a backup that finished.
 *
 * @throws RuntimeException When there's nowhere to write it, nothing to dump
 *   with, or the dump fails: what was about to run shouldn't.
 */
function wp_go_migrations_backup(): string
{
    $path = wp_go_migrations_backup_path();

    if ($path === '') {
        throw new RuntimeException('There is no folder for the backups: give one outside the web root with the wp_go_migrations/backup_path filter.');
    }

    if (!function_exists('proc_open')) {
        throw new RuntimeException('The database can\'t be backed up: proc_open() is disabled in PHP.');
    }

    $program = wp_go_migrations_dump_program();

    if ($program === '') {
        throw new RuntimeException('The database can\'t be backed up: mysqldump wasn\'t found. Give its path with the wp_go_migrations/dump_program filter.');
    }

    if (!wp_mkdir_p($path) || !wp_is_writable($path)) {
        throw new RuntimeException(sprintf('The backups\' folder can\'t be written: %s', $path));
    }

    // the whole database, users included: never in git
    if (!is_file("$path/.gitignore")) {
        file_put_contents("$path/.gitignore", "*\n!.gitignore\n");
    }

    if (function_exists('set_time_limit')) {
        @set_time_limit(0);
    }

    $file = $path . '/' . DB_NAME . '-' . gmdate('Ymd-His') . '-before-migrations.sql.gz';
    $part = $file . '.' . getmypid() . '.part';
    $errors = tmpfile();
    $gzip = gzopen($part, 'wb6');

    if (!$errors || !$gzip) {
        throw new RuntimeException(sprintf('The backup can\'t be written: %s', $part));
    }

    chmod($part, 0600);

    $whole = false;

    try {
        $process = proc_open(
            wp_go_migrations_dump_command($program),
            [['file', '/dev/null', 'r'], ['pipe', 'w'], $errors],
            $pipes,
            null,
            ['MYSQL_PWD' => DB_PASSWORD] + getenv()
        );

        if (!$process) {
            throw new RuntimeException(sprintf('%s could not be started.', $program));
        }

        $first = true;
        $written = true;

        while (($chunk = $first ? fgets($pipes[1]) : fread($pipes[1], 1 << 20)) !== false && ($chunk !== '' || !feof($pipes[1]))) {
            // MariaDB's first line, which MySQL's client and older ones refuse
            if (!$first || !str_contains($chunk, 'enable the sandbox mode')) {
                $written = $written && gzwrite($gzip, $chunk) === strlen($chunk);
            }

            $first = false;
        }

        fclose($pipes[1]);
        $code = proc_close($process);
        $written = gzclose($gzip) && $written;
        $gzip = null;

        if ($code !== 0) {
            rewind($errors);
            throw new RuntimeException(sprintf('The database could not be backed up: %s', trim((string) stream_get_contents($errors)) ?: "$program exited with $code"));
        }

        if (!$written || !rename($part, $file)) {
            throw new RuntimeException(sprintf('The backup could not be written whole (is the disk full?): %s', $file));
        }

        $whole = true;
    } finally {
        if ($gzip) {
            gzclose($gzip);
        }

        if (!$whole) {
            @unlink($part);
        }

        fclose($errors);
    }

    wp_go_migrations_prune_backups($path);

    return $file;
}

/** Deletes this database's oldest backups past those kept; 0 keeps them all. Nothing else in the folder is touched. */
function wp_go_migrations_prune_backups(string $path): void
{
    $keep = (int) apply_filters('wp_go_migrations/max_backups', WP_GO_MIGRATIONS_BACKUPS);
    $pattern = '/^' . preg_quote(DB_NAME, '/') . '-\d{8}-\d{6}-before-migrations\.sql\.gz$/';

    // named by their time, so by name is by age
    $files = array_values(preg_grep($pattern, scandir($path, SCANDIR_SORT_DESCENDING) ?: []) ?: []);

    foreach ($keep > 0 ? array_slice($files, $keep) : [] as $old) {
        @unlink("$path/$old");
    }
}
