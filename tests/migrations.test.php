<?php

/**
 * Migrations: the folder and the history (new ones, their order, files that
 * aren't migrations), applying and reverting (recorded in order, once; a
 * throw, a refusal, a failed query rolled back and the object cache with
 * them; DDL, a lone COMMIT and nested transactions in a migration; an
 * overridden up()), what a broken file does (missing, wrong class, a parse
 * error), the output kept, kses off while they run, `to` and `mark`, writing a
 * new migration, and the screen.
 *
 * The feature is loaded by hand (it may be off): its table made temporary, as
 * CREATE TABLE would commit the test's transaction. The migrations' own
 * transactions are savepoints in the test's: see $savepoints below.
 */

global $wpdb;

// The feature, if the site hasn't it on: its table is a temporary one while
// it loads, as a real CREATE TABLE would commit the test's transaction.
$GLOBALS['wgt_temporary'] = true;
add_filter('query', fn ($query) => $GLOBALS['wgt_temporary'] ? preg_replace('/^\s*CREATE TABLE/i', 'CREATE TEMPORARY TABLE', (string) $query) : $query, 5);

if (!function_exists('wp_go_migrations_table')) {
    require dirname(__DIR__) . '/features/migrations/migrations.php';
}

require_once dirname(__DIR__) . '/features/migrations/includes/migration.php';
require_once dirname(__DIR__) . '/features/migrations/includes/run.php';
require_once dirname(__DIR__) . '/features/migrations/includes/backup.php';
require_once dirname(__DIR__) . '/features/migrations/includes/screen.php';
$GLOBALS['wgt_temporary'] = false;

$table = wp_go_migrations_table();
$wpdb->query("DELETE FROM $table");

// The migration's own transaction, as a savepoint in the test's: START TRANSACTION would commit it.
// After the migration's guard (10), which is there only while it runs. Only while a helper
// runs one: bootstrap's own ROLLBACK at the end goes through $wpdb too.
$GLOBALS['wgt_running'] = false;
add_filter('query', function ($query) {
    if (!$GLOBALS['wgt_running']) {
        return $query;
    }

    return match ($query) {
        'START TRANSACTION' => 'SAVEPOINT wgt_migration',
        'COMMIT'            => 'RELEASE SAVEPOINT wgt_migration',
        'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT wgt_migration',
        default             => $query,
    };
}, 20);

/** Runs $fn with the savepoints on. */
function wgt_while(callable $fn): mixed
{
    $GLOBALS['wgt_running'] = true;

    try {
        return $fn();
    } finally {
        $GLOBALS['wgt_running'] = false;
    }
}

$run = fn (string $name, bool $up = true) => wgt_while(fn () => wp_go_migrations_run($name, $up));
$batch = fn (array $names, bool $up = true) => wgt_while(fn () => wp_go_migrations_batch($names, $up));

// The folder: the test's own, removed at its end.
$dir = sys_get_temp_dir() . '/wg-test-migrations-' . getmypid();
mkdir($dir);
$GLOBALS['wgt_dir'] = $dir;
$path_filter = fn () => $dir;
add_filter('wp_go_migrations/path', $path_filter);
register_shutdown_function(function () use ($dir) {
    foreach (glob($dir . '/*') ?: [] as $file) {
        unlink($file);
    }

    @rmdir($dir);
});

$GLOBALS['wgt_n'] = 0;
$GLOBALS['wgt_log'] = [];

/**
 * Writes a migration with $methods in its class and returns its name: unique,
 * as a class can be declared once a process, and ordered as written.
 */
function wgt_file(string $label, string $methods): string
{
    $dir = $GLOBALS['wgt_dir'];
    $name = sprintf('m261217_%06d_wgt_%s', ++$GLOBALS['wgt_n'], $label);
    file_put_contents("$dir/$name.php", "<?php\nnamespace WpGo\\ContentMigrations;\nclass $name extends \\WpGo\\Migration\n{\n$methods\n}\n");

    return $name;
}

/** The same for a safeUp() and a safeDown() of the given bodies (no safeDown(): the inherited one). */
function wgt_migration(string $label, string $up = '', ?string $down = null): string
{
    $methods = "public function safeUp() { $up }";

    if ($down !== null) {
        $methods .= "\npublic function safeDown() { $down }";
    }

    return wgt_file($label, $methods);
}

add_option('wgt_marker', 'original', '', false);
add_option('wgt_marker2', 'original', '', false);

section('The folder and the history');

remove_filter('wp_go_migrations/path', $path_filter);
$root = dirname(WP_CONTENT_DIR, 2);
same(
    is_file($root . '/config/application.php') ? $root . '/migrations' : get_stylesheet_directory() . '/migrations',
    wp_go_migrations_path(),
    'the folder is the project\'s migrations on Bedrock, the theme\'s otherwise'
);
add_filter('wp_go_migrations/path', $path_filter);
add_filter('wp_go_migrations/path', fn ($path) => $path . '/', 20);
same($dir, wp_go_migrations_path(), 'the folder is filtered, and has no trailing slash');
remove_all_filters('wp_go_migrations/path');
add_filter('wp_go_migrations/path', $path_filter);

same([], wp_go_migrations_new(), 'a folder with nothing in it has no new migrations');
$gone = $dir . '-gone';
add_filter('wp_go_migrations/path', fn () => $gone, 20);
same([], wp_go_migrations_new(), 'a folder that isn\'t there has none, and no error');
remove_all_filters('wp_go_migrations/path');
add_filter('wp_go_migrations/path', $path_filter);

file_put_contents("$dir/m261217_000003_c.php", '<?php');
file_put_contents("$dir/m261217_000001_a.php", '<?php');
file_put_contents("$dir/m261217_000002_b.php", '<?php');
file_put_contents("$dir/notes.txt", 'x');
file_put_contents("$dir/m1_2_bad.php", '<?php');
file_put_contents("$dir/m261217_000009_b-c.php", '<?php');
file_put_contents("$dir/m261217_000004_d.txt", 'x');
$too_long = 'm261217_000005_' . str_repeat('a', WP_GO_MIGRATIONS_NAME_MAX);
file_put_contents("$dir/$too_long.php", '<?php');
same(['m261217_000001_a', 'm261217_000002_b', 'm261217_000003_c'], wp_go_migrations_new(), 'the new ones are the files named as migrations, the oldest first');

$wpdb->insert($table, ['name' => 'm261217_000001_a', 'applied' => '2026-12-01 10:00:00']);
$wpdb->insert($table, ['name' => 'm261217_000000_z', 'applied' => '2026-11-01 09:00:00']);
same(['m261217_000002_b', 'm261217_000003_c'], wp_go_migrations_new(), 'an applied one isn\'t new');
same(['m261217_000001_a' => '2026-12-01 10:00:00', 'm261217_000000_z' => '2026-11-01 09:00:00'], wp_go_migrations_history(), 'the history is name => when, the last name first');
$wpdb->insert($table, ['name' => 'm261217_000007_cached', 'applied' => '2026-12-02 10:00:00']);
check('the history is read from the table every time', isset(wp_go_migrations_history()['m261217_000007_cached']));

$wpdb->query("DELETE FROM $table");
foreach (glob("$dir/*") as $file) {
    unlink($file);
}

section('Applying');

$GLOBALS['wgt_log'] = [];
$c = wgt_migration('c', '$GLOBALS["wgt_log"][] = "c";');
$a = wgt_migration('a', '$GLOBALS["wgt_log"][] = "a"; echo "hello";', '$GLOBALS["wgt_log"][] = "a down";');
$b = wgt_migration('b', '$GLOBALS["wgt_log"][] = "b";');
// c was written first, so it is the oldest: the names order them
same([$c, $a, $b], wp_go_migrations_new(), 'the new ones are in the order of their names');

$done = array_column($batch(wp_go_migrations_new()), 'done', 'name');
same([$c => true, $a => true, $b => true], $done, 'every new migration is applied');
same(['c', 'a', 'b'], $GLOBALS['wgt_log'], 'they ran in the order of their names');
same([$b, $a, $c], array_keys(wp_go_migrations_history()), 'each is in the history');
same([], wp_go_migrations_new(), 'none is new any more');
same(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', wp_go_migrations_history()[ $a ]), 1, 'its time is a UTC datetime');
same([], $batch(wp_go_migrations_new()), 'a second up does nothing');
same(['c', 'a', 'b'], $GLOBALS['wgt_log'], 'and runs nothing');

$ran = [];
add_action('wp_go_migrations/ran', function ($names, $up) use (&$ran) {
    $ran[] = [$names, $up];
}, 10, 2);
$GLOBALS['wgt_log'] = [];
$d = wgt_migration('d', '$GLOBALS["wgt_log"][] = "d";');
$e = wgt_migration('e', '$GLOBALS["wgt_log"][] = "e";');
$results = $batch([$d, $e]);
same([[[$d, $e], true]], $ran, 'the ran action is told which were done');
same(2, count($results), 'a limit is the caller\'s: two names, two run');
$ran = [];
$batch([$d]);
same([], $ran, 'and not when none was');
$wpdb->delete($table, ['name' => $e]);
same([$e], wp_go_migrations_new(), 'one taken out of the history is new again');
$wpdb->delete($table, ['name' => $d]);
$result = $batch([$d, $e]);
same([$d, $e], array_column($result, 'name'), 'names given in an order run in that order');
same([$e, $d], array_slice(array_keys(wp_go_migrations_history()), 0, 2), 'the history is sorted by name whatever the order they ran in');

section('Output');

$wpdb->query("DELETE FROM $table");
$out = $run($a);
same('hello', $out['output'], 'what a migration prints is kept');
same(true, $out['done'], 'and it is done');
same('', $out['error'], 'with no error');
check('and it was timed', $out['seconds'] >= 0.0);
$wpdb->query("DELETE FROM $table");

section('A migration that fails');

update_option('wgt_marker', 'original', false);
$GLOBALS['wgt_log'] = [];
$t1 = wgt_migration('t1', '$GLOBALS["wgt_log"][] = "t1";');
$bad = wgt_migration('bad', 'update_option("wgt_marker", "changed"); throw new \RuntimeException("nope");');
$t2 = wgt_migration('t2', '$GLOBALS["wgt_log"][] = "t2";');
$results = $batch([$t1, $bad, $t2]);
same([$t1, $bad], array_column($results, 'name'), 'a throw stops the rest');
same([true, false], array_column($results, 'done'), 'it isn\'t done');
check('its error is its message, and where', str_contains($results[1]['error'], 'nope') && str_contains($results[1]['error'], $bad . '.php:'));
same('original', $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wgt_marker'"), 'what it wrote was rolled back');
same('original', get_option('wgt_marker'), 'and the object cache has the old value');
same([$t1], array_keys(wp_go_migrations_history()), 'it isn\'t recorded, nor the one after it');
same(['t1'], $GLOBALS['wgt_log'], 'the one after it didn\'t run');

$refuse = wgt_migration('refuse', 'update_option("wgt_marker", "changed"); return false;');
$out = $run($refuse);
same([false, ''], [$out['done'], $out['error']], 'returning false refuses, with no error');
same('original', get_option('wgt_marker'), 'and rolls back');
same(false, isset(wp_go_migrations_history()[ $refuse ]), 'and isn\'t recorded');

$query = wgt_migration('query', 'update_option("wgt_marker", "changed"); $this->db->suppress_errors(true); $this->db->query("SELECT * FROM wgt_no_such_table_x"); $this->db->suppress_errors(false);');
$out = $run($query);
check('a failed query fails it, with its error', !$out['done'] && str_contains($out['error'], 'Database error') && str_contains($out['error'], 'wgt_no_such_table_x'));
same('original', get_option('wgt_marker'), 'and what came before is rolled back');

$ddl = wgt_migration('ddl', 'update_option("wgt_marker", "changed"); $this->db->query("CREATE TABLE wgt_ddl_x (id int)");');
$out = $run($ddl);
check('a CREATE TABLE in safeUp() is refused', !$out['done'] && str_contains($out['error'], 'CREATE'));
same('original', get_option('wgt_marker'), 'and nothing is kept');
same(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'wgt_ddl_x'"), 'the table isn\'t there');

$temporary = wgt_migration('temporary', '$this->db->query("CREATE TEMPORARY TABLE wgt_tmp_x (id int)"); $this->db->query("DROP TEMPORARY TABLE wgt_tmp_x");');
same(true, $run($temporary)['done'], 'a temporary table is fine');

$GLOBALS['wgt_log'] = [];
$override = wgt_file('override', 'public function up(): bool { $GLOBALS["wgt_log"][] = "up"; return true; }');
$out = $run($override);
same([true, ['up']], [$out['done'], $GLOBALS['wgt_log']], 'an overridden up() runs, and is recorded');

$nested = wgt_migration('nested', 'update_option("wgt_marker", "changed"); $this->db->query("START TRANSACTION"); update_option("wgt_marker2", "changed"); $this->db->query("COMMIT"); throw new \RuntimeException("after");');
$out = $run($nested);
same([false, 'original', 'original'], [$out['done'], get_option('wgt_marker'), get_option('wgt_marker2')], 'a nested transaction committed, then a throw: all rolled back');

$inner = wgt_migration('inner', 'update_option("wgt_marker", "changed"); $this->db->query("START TRANSACTION"); update_option("wgt_marker2", "changed"); $this->db->query("ROLLBACK");');
$out = $run($inner);
same([true, 'changed', 'original'], [$out['done'], get_option('wgt_marker'), get_option('wgt_marker2')], 'a nested one rolled back takes only its own');
update_option('wgt_marker', 'original', false);

$lone = wgt_migration('lone', 'update_option("wgt_marker", "changed"); $this->db->query("COMMIT");');
$out = $run($lone);
check('a COMMIT with none open is refused', !$out['done'] && str_contains($out['error'], 'COMMIT'));
same('original', get_option('wgt_marker'), 'and nothing is kept');

section('Broken files');

$out = $run('m261217_999999_wgt_missing');
check('a file that isn\'t there is an error', !$out['done'] && str_contains($out['error'], 'isn\'t there'));
$out = $run('not a migration');
check('a name that isn\'t one is an error', !$out['done'] && str_contains($out['error'], 'isn\'t a migration'));

$wrong = sprintf('m261217_%06d_wgt_wrong', ++$GLOBALS['wgt_n']);
file_put_contents("$dir/$wrong.php", "<?php\nnamespace WpGo\\ContentMigrations;\nclass Other extends \\WpGo\\Migration {}\n");
$out = $run($wrong);
check('a class named otherwise is an error saying which was expected', !$out['done'] && str_contains($out['error'], 'WpGo\\ContentMigrations\\' . $wrong));

$notchild = sprintf('m261217_%06d_wgt_notchild', ++$GLOBALS['wgt_n']);
file_put_contents("$dir/$notchild.php", "<?php\nnamespace WpGo\\ContentMigrations;\nclass $notchild {}\n");
check('a class that isn\'t a migration is an error', !$run($notchild)['done']);

$parse = sprintf('m261217_%06d_wgt_parse', ++$GLOBALS['wgt_n']);
file_put_contents("$dir/$parse.php", "<?php\nclass {{{ \n");
$out = $run($parse);
check('a parse error is an error, not a fatal', !$out['done'] && $out['error'] !== '');

section('Reverting');

$wpdb->query("DELETE FROM $table");
$GLOBALS['wgt_log'] = [];
$stuck = wgt_migration('stuck', '');
$out = $run($stuck);
$out = $run($stuck, false);
same([false, ''], [$out['done'], $out['error']], 'a migration with no safeDown() refuses to be reverted');
check('and says so', str_contains($out['output'], 'cannot be reverted'));
same(true, isset(wp_go_migrations_history()[ $stuck ]), 'it stays in the history');

$down = wgt_migration('down', '$GLOBALS["wgt_log"][] = "down up";', '$GLOBALS["wgt_log"][] = "down down";');
$run($down);
$out = $run($down, false);
same([true, ['down up', 'down down']], [$out['done'], $GLOBALS['wgt_log']], 'a migration with a safeDown() reverts');
same(false, isset(wp_go_migrations_history()[ $down ]), 'and is taken out of the history');
same(true, in_array($down, wp_go_migrations_new(), true), 'so it is new again');

$run($down);
unlink("$dir/$down.php");
$out = $run($down, false);
check('reverting one whose file is gone is an error', !$out['done'] && str_contains($out['error'], 'isn\'t there'));

$results = $batch([$stuck, $down], false);
same([$stuck], array_column($results, 'name'), 'reverting stops at the one that can\'t be');

$only_applied = $batch([$down], false);
same([$down], array_column($only_applied, 'name'), 'a revert of one still in the history is tried');
$wpdb->query("DELETE FROM $table");
same([], $batch([$stuck], false), 'a revert of one not in the history is dropped');

section('Kses');

kses_remove_filters();
kses_init_filters();
check('the filter is on to begin with', has_filter('content_save_pre', 'wp_filter_post_kses') !== false);
$post = wp_insert_post(['post_title' => 'wgt kses', 'post_status' => 'draft', 'post_type' => 'page']);
$iframe = '<iframe src="https://example.com/"></iframe>';
$kses = wgt_migration('kses', 'wp_update_post(["ID" => ' . $post . ', "post_content" => wp_slash(\'' . $iframe . '\')]);');
$batch([$kses]);
same($iframe, get_post_field('post_content', $post, 'raw'), 'an iframe survives a migration\'s save');
check('and the filter is back after', has_filter('content_save_pre', 'wp_filter_post_kses') !== false);
kses_remove_filters();
$other = wgt_migration('kses_off', '');
$batch([$other]);
check('a run with the filter off leaves it off', has_filter('content_save_pre', 'wp_filter_post_kses') === false);

section('To and mark');

$wpdb->query("DELETE FROM $table");
foreach (glob("$dir/*") as $file) {
    unlink($file);
}
foreach (['m261217_100001_one', 'm261217_100002_two', 'm261217_100003_three', 'm261217_100004_four'] as $name) {
    file_put_contents("$dir/$name.php", '<?php');
}

same([true, ['m261217_100001_one', 'm261217_100002_two']], wp_go_migrations_between('m261217_100002_two'), 'a new one by name: up to and including it');
same([true, ['m261217_100001_one', 'm261217_100002_two', 'm261217_100003_three']], wp_go_migrations_between('261217_100003'), 'a new one by its time: the same');
same([true, ['m261217_100001_one']], wp_go_migrations_between('m261217_100001'), 'with its m too');

foreach (['m261217_100001_one', 'm261217_100002_two'] as $i => $name) {
    $wpdb->insert($table, ['name' => $name, 'applied' => '2026-12-0' . ($i + 1) . ' 10:00:00']);
}
same([false, []], wp_go_migrations_between('m261217_100002_two'), 'the last applied: nothing to revert');
same([false, ['m261217_100002_two']], wp_go_migrations_between('261217_100001'), 'an applied one by its time: those after it, not itself');
same([true, ['m261217_100003_three']], wp_go_migrations_between('m261217_100003_three'), 'a new one after the applied: up to it');

foreach (['m261217_999999_nope', '261217_999999', 'garbage'] as $unknown) {
    $error = '';

    try {
        wp_go_migrations_between($unknown);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    check("an unknown target ($unknown) is an error", str_contains($error, 'No migration matches'));
}

file_put_contents("$dir/m261217_100005_one_more.php", '<?php');
$wpdb->insert($table, ['name' => 'm261217_100005_other', 'applied' => '2026-12-05 10:00:00']);
$error = '';

try {
    wp_go_migrations_between('261217_100005');
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}

check('two migrations at one time is an error', str_contains($error, 'More than one'));
$wpdb->delete($table, ['name' => 'm261217_100005_other']);
unlink("$dir/m261217_100005_one_more.php");

wgt_while(fn () => wp_go_migrations_mark(['m261217_100003_three', 'm261217_100004_four'], true));
same(['m261217_100004_four', 'm261217_100003_three', 'm261217_100002_two', 'm261217_100001_one'], array_keys(wp_go_migrations_history()), 'mark writes the history');
same([], wp_go_migrations_new(), 'and nothing is new: nothing was run');
wgt_while(fn () => wp_go_migrations_mark(['m261217_100004_four'], false));
same(['m261217_100003_three', 'm261217_100002_two', 'm261217_100001_one'], array_keys(wp_go_migrations_history()), 'mark down takes it out');
wgt_while(fn () => wp_go_migrations_mark(['m261217_100003_three'], true));
same(3, count(wp_go_migrations_history()), 'marking one already marked is no error and no second row');

section('A new migration');

$wpdb->query("DELETE FROM $table");
foreach (glob("$dir/*") as $file) {
    unlink($file);
}

foreach (['', 'two words', 'dash-ed', 'ünï', str_repeat('a', WP_GO_MIGRATIONS_NAME_MAX)] as $bad_name) {
    $error = '';

    try {
        wp_go_migrations_create($bad_name);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    check('a name of ' . var_export(strlen($bad_name) > 20 ? 'many letters' : $bad_name, true) . ' is refused', $error !== '');
}

$file = wp_go_migrations_create('wgt_made');
check('the file is in the folder', dirname($file) === $dir && is_file($file));
check('named for now and the name given', preg_match('/^m\d{6}_\d{6}_wgt_made\.php$/', basename($file)) === 1);
$code = (string) file_get_contents($file);
$parsed = true;

try {
    token_get_all($code, TOKEN_PARSE);
} catch (ParseError $e) {
    $parsed = false;
}

check('its template is valid PHP', $parsed);
check('with its class named as the file', str_contains($code, 'class ' . basename($file, '.php') . ' extends Migration'));
same([basename($file, '.php')], wp_go_migrations_new(), 'it is listed as new');

// the file it would write, there already: for this second and the next few
foreach (range(0, 3) as $later) {
    file_put_contents($dir . '/m' . gmdate('ymd_His', time() + $later) . '_wgt_taken.php', 'kept');
}

$error = '';

try {
    wp_go_migrations_create('wgt_taken');
} catch (RuntimeException $e) {
    $error = $e->getMessage();
}

check('a file already there isn\'t written over', str_contains($error, 'there already'));

section('The backup');

// a dump's program of the test's own: what is checked is what's made of it
$backups = "$dir-backups";
$fake = "$dir-dump";
$program = function (string $script) use ($fake) {
    file_put_contents($fake, "#!/bin/sh\n$script\n");
    chmod($fake, 0700);
};
register_shutdown_function(function () use ($backups, $fake) {
    foreach (array_diff(@scandir($backups) ?: [], ['.', '..']) as $file) {
        unlink("$backups/$file");
    }

    @rmdir($backups);
    @unlink($fake);
});
$fails = function (): string {
    try {
        wp_go_migrations_backup();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return '';
};

same(is_file($root . '/config/application.php') ? $root . '/storage/backups' : '', wp_go_migrations_backup_path(), 'the backups are in the project\'s storage on Bedrock, nowhere until told otherwise');
add_filter('wp_go_migrations/backup_path', fn () => '');
check('with no folder it fails, and says how to give one', str_contains($fails(), 'wp_go_migrations/backup_path'));
add_filter('wp_go_migrations/backup_path', fn () => $backups, 20);
add_filter('wp_go_migrations/dump_program', fn () => '');
check('with nothing to dump with it fails', str_contains($fails(), 'mysqldump wasn\'t found'));
add_filter('wp_go_migrations/dump_program', fn () => $fake, 20);

$program('echo "/*M!999999\\- enable the sandbox mode */"; echo "-- a dump"; echo "INSERT 1;"');
$backup = wp_go_migrations_backup();
same("-- a dump\nINSERT 1;\n", implode('', gzfile($backup)), 'the dump is kept, without MariaDB\'s sandbox line');
check('in the folder, named for the database and now', dirname($backup) === $backups && preg_match('/^' . preg_quote(DB_NAME, '/') . '-\d{8}-\d{6}-before-migrations\.sql\.gz$/', basename($backup)) === 1);
same("*\n!.gitignore\n", file_get_contents("$backups/.gitignore"), 'the folder ignores itself in git');
same(0600, fileperms($backup) & 0777, 'only its owner can read it');

$command = wp_go_migrations_dump_command('mysqldump');
check('the password isn\'t in the command', DB_PASSWORD === '' || !str_contains(implode(' ', $command), DB_PASSWORD));
same('--no-defaults', $command[1], '--no-defaults is first, or it isn\'t read');

unlink($backup);
$program('echo "-- half a dump"; echo "Access denied" >&2; exit 2');
check('a dump that fails is an error, with what it said', str_contains($fails(), 'Access denied'));
same(['.', '..', '.gitignore'], scandir($backups), 'and leaves no file');

$program('echo "-- a dump"');
foreach (range(1, 4) as $day) {
    file_put_contents("$backups/" . DB_NAME . "-2020010$day-000000-before-migrations.sql.gz", '');
}
file_put_contents("$backups/mine.sql.gz", '');
add_filter('wp_go_migrations/max_backups', fn () => 3);
$backup = wp_go_migrations_backup();
same(
    [DB_NAME . '-20200103-000000-before-migrations.sql.gz', DB_NAME . '-20200104-000000-before-migrations.sql.gz', basename($backup)],
    array_values(preg_grep('/before-migrations/', scandir($backups))),
    'the last ones are kept, the oldest deleted'
);
check('another file in the folder isn\'t touched', is_file("$backups/mine.sql.gz"));

section('The screen');

$wpdb->query("DELETE FROM $table");
foreach (glob("$dir/*") as $leftover) {
    unlink($leftover);
}

$render = function () {
    ob_start();
    wp_go_migrations_screen();

    return (string) ob_get_clean();
};

$html = $render();
check('with nothing, no table and no button', !str_contains($html, '<table') && !str_contains($html, 'wp_go_migrations_apply'));
check('with nothing, it says none is pending', str_contains($html, 'No pending content migrations.'));

file_put_contents("$dir/m261217_200001_screen_new.php", '<?php');
$wpdb->insert($table, ['name' => 'm261217_200000_screen_old', 'applied' => '2026-12-01 10:00:00']);
$html = $render();
check('a new one is listed, as New', str_contains($html, '<code>m261217_200001_screen_new</code>') && str_contains($html, '>New<'));
check('an applied one is listed, as Applied', str_contains($html, '<code>m261217_200000_screen_old</code>') && str_contains($html, '>Applied<'));
check('the button is there with a new one', str_contains($html, 'wp_go_migrations_apply') && str_contains($html, 'Apply new migrations'));
check('the table has its time', str_contains($html, wp_date(get_option('date_format') . ' ' . get_option('time_format'), strtotime('2026-12-01 10:00:00 UTC'))));
check('the folder is named', str_contains($html, '<code>' . esc_html($dir) . '</code>'));

set_transient(wp_go_migrations_result_key(), [
    'results' => [['name' => 'm261217_200001_screen_new', 'up' => true, 'done' => false, 'seconds' => 0.1, 'output' => '<b>out</b>', 'error' => '<script>alert(1)</script>']],
    'message' => '',
], 300);
$html = $render();
check('an error is shown, escaped', str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, '<script>alert(1)'));
check('its output is shown, escaped', str_contains($html, '<pre>&lt;b&gt;out&lt;/b&gt;</pre>'));
check('the notice is shown once', get_transient(wp_go_migrations_result_key()) === false && !str_contains($render(), 'notice-error'));

set_transient(wp_go_migrations_result_key(), ['results' => [], 'message' => 'Migrations are already running.'], 300);
check('a run that couldn\'t start says why', str_contains($render(), 'Migrations are already running.'));
