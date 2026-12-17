<?php

/**
 * `wp migrations`: create, list, up, down, redo, to, mark. Loaded by
 * ../migrations.php under WP-CLI only. Not `wp migrate`: the WP Migrate
 * plugin has that one.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Content migrations: files that change the site's content, applied once
 * each, in order, on every environment.
 */
WP_CLI::add_command('migrations', new class {
    /**
     * Write a new migration, from the template, in the migrations folder.
     *
     * ## OPTIONS
     *
     * <name>
     * : What it does, in letters, digits and underscores: replace_hero_block
     *
     * ## EXAMPLES
     *
     *     wp migrations create replace_hero_block
     *
     * @when after_wp_load
     */
    public function create(array $args): void
    {
        try {
            $file = wp_go_migrations_create((string) $args[0]);
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }

        WP_CLI::success('Created ' . $file);
    }

    /**
     * List the migrations: the new ones first, the oldest first, then those
     * applied, the last first.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only the new ones, or only the applied ones.
     * ---
     * options:
     *   - new
     *   - applied
     * ---
     *
     * [--format=<format>]
     * : The output's format.
     * ---
     * default: table
     * options:
     *   - table
     *   - csv
     *   - json
     *   - yaml
     *   - count
     * ---
     *
     * ## EXAMPLES
     *
     *     wp migrations list
     *     wp migrations list --status=new --format=count
     *
     * @subcommand list
     * @when after_wp_load
     */
    public function list_(array $args, array $assoc): void
    {
        $status = (string) ($assoc['status'] ?? '');
        $items = [];

        if ($status !== 'applied') {
            foreach (wp_go_migrations_new() as $name) {
                $items[] = ['name' => $name, 'status' => 'New', 'applied' => ''];
            }
        }

        if ($status !== 'new') {
            foreach (wp_go_migrations_history() as $name => $applied) {
                $items[] = ['name' => $name, 'status' => 'Applied', 'applied' => $applied];
            }
        }

        WP_CLI\Utils\format_items((string) ($assoc['format'] ?? 'table'), $items, ['name', 'status', 'applied']);
    }

    /**
     * Apply the new migrations, the oldest first. The first one that fails
     * stops it: the rest are cancelled.
     *
     * ## OPTIONS
     *
     * [<limit>]
     * : How many to apply: the first <limit> new ones. All by default.
     *
     * [--[no-]backup]
     * : Back up the database first, to storage/backups. On by default.
     *
     * [--yes]
     * : Don't ask first. Without it a script with no input stops at the
     * question, and exits with 0.
     *
     * ## EXAMPLES
     *
     *     wp migrations up
     *     wp migrations up 2 --yes
     *
     * @when after_wp_load
     */
    public function up(array $args, array $assoc): void
    {
        $limit = $this->limit($args[0] ?? null, null);
        $names = wp_go_migrations_new();

        if ($limit !== null) {
            $names = array_slice($names, 0, $limit);
        }

        if (!$names) {
            WP_CLI::success('No new migrations found. Your system is up to date.');

            return;
        }

        $this->confirm($names, 'Apply the above migration(s)?', $assoc);
        $this->backup($assoc);
        $this->batch($names, true);
    }

    /**
     * Revert the migrations applied, the last first. The first one that
     * fails (one that can't be reverted does) stops it.
     *
     * ## OPTIONS
     *
     * [<limit>]
     * : How many to revert, the last applied first: a number, or `all`. 1 by default.
     *
     * [--[no-]backup]
     * : Back up the database first, to storage/backups. On by default.
     *
     * [--yes]
     * : Don't ask first.
     *
     * ## EXAMPLES
     *
     *     wp migrations down
     *     wp migrations down 3
     *     wp migrations down all --yes
     *
     * @when after_wp_load
     */
    public function down(array $args, array $assoc): void
    {
        $names = $this->applied($args[0] ?? null);

        if (!$names) {
            WP_CLI::success('No migration has been done before.');

            return;
        }

        $this->confirm($names, 'Revert the above migration(s)?', $assoc);
        $this->backup($assoc);
        $this->batch($names, false);
    }

    /**
     * Revert the last applied migrations and apply them again, in their
     * original order. Not applied again if reverting stopped.
     *
     * ## OPTIONS
     *
     * [<limit>]
     * : How many, the last applied first: a number, or `all`. 1 by default.
     *
     * [--[no-]backup]
     * : Back up the database first, to storage/backups. On by default.
     *
     * [--yes]
     * : Don't ask first.
     *
     * ## EXAMPLES
     *
     *     wp migrations redo
     *     wp migrations redo 2 --yes
     *
     * @when after_wp_load
     */
    public function redo(array $args, array $assoc): void
    {
        $names = $this->applied($args[0] ?? null);

        if (!$names) {
            WP_CLI::success('No migration has been done before.');

            return;
        }

        $this->confirm($names, 'Revert and apply again the above migration(s)?', $assoc);
        $this->backup($assoc);
        $this->batch($names, false);
        $this->batch(array_reverse($names), true);
    }

    /**
     * Apply or revert migrations until the site is at one: the new ones up
     * to and including it, or the applied ones after it.
     *
     * ## OPTIONS
     *
     * <target>
     * : A migration's name, or its date and time, `yymmdd_hhmmss`.
     *
     * [--[no-]backup]
     * : Back up the database first, to storage/backups. On by default.
     *
     * [--yes]
     * : Don't ask first.
     *
     * ## EXAMPLES
     *
     *     wp migrations to m230415_101500_replace_hero_block
     *     wp migrations to 230415_101500 --yes
     *
     * @when after_wp_load
     */
    public function to(array $args, array $assoc): void
    {
        [$up, $names] = $this->between((string) $args[0]);

        if (!$names) {
            WP_CLI::success(sprintf('Already at %s. Nothing needs to be done.', $args[0]));

            return;
        }

        $this->confirm($names, $up ? 'Apply the above migration(s)?' : 'Revert the above migration(s)?', $assoc);
        $this->backup($assoc);
        $this->batch($names, $up);
    }

    /**
     * Change the history to say the site is at a migration, running nothing:
     * the new ones up to it are marked as applied, the applied ones after it
     * as new. For a new site built with what the migrations do already in
     * it.
     *
     * ## OPTIONS
     *
     * <target>
     * : A migration's name, or its date and time, `yymmdd_hhmmss`.
     *
     * [--yes]
     * : Don't ask first.
     *
     * ## EXAMPLES
     *
     *     wp migrations mark m230415_101500_replace_hero_block
     *
     * @when after_wp_load
     */
    public function mark(array $args, array $assoc): void
    {
        [$up, $names] = $this->between((string) $args[0]);

        if (!$names) {
            WP_CLI::success(sprintf('Already at %s. Nothing needs to be done.', $args[0]));

            return;
        }

        WP_CLI::log('Nothing is run: only the history is changed.');
        $this->confirm($names, $up ? 'Mark the above migration(s) as applied?' : 'Mark the above migration(s) as new?', $assoc);

        try {
            wp_go_migrations_mark($names, $up);
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }

        WP_CLI::success(sprintf('%s marked as %s.', $this->count($names), $up ? 'applied' : 'new'));
    }

    /** A limit: a positive integer, or `all` where it is allowed, or the default (null: all). */
    private function limit(mixed $value, ?int $default, bool $all = false): ?int
    {
        if ($value === null) {
            return $default;
        }

        if ($all && $value === 'all') {
            return null;
        }

        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            WP_CLI::error(sprintf('The limit should be a positive integer%s.', $all ? ' or "all"' : ''));
        }

        return (int) $value;
    }

    /** The applied migrations a `down` or `redo` is about, the last first. */
    private function applied(mixed $limit): array
    {
        $names = array_keys(wp_go_migrations_history());
        $limit = $this->limit($limit, 1, true);

        return $limit === null ? $names : array_slice($names, 0, $limit);
    }

    /** [$up, $names] of wp_go_migrations_between(), its error told. */
    private function between(string $target): array
    {
        try {
            return wp_go_migrations_between($target);
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /** Lists the names and asks, unless --yes. */
    private function confirm(array $names, string $question, array $assoc): void
    {
        WP_CLI::log($this->count($names) . ':');

        foreach ($names as $name) {
            WP_CLI::log('    ' . $name);
        }

        WP_CLI::confirm($question, $assoc);
    }

    /** Backs up the database, unless --no-backup. One that fails stops the command: nothing has run yet. */
    private function backup(array $assoc): void
    {
        if (!WP_CLI\Utils\get_flag_value($assoc, 'backup', true)) {
            return;
        }

        WP_CLI::log('Backing up the database...');

        try {
            WP_CLI::log('Backed up to ' . wp_go_migrations_backup());
        } catch (RuntimeException $e) {
            WP_CLI::error(rtrim($e->getMessage(), '.') . '. Nothing was run. To go on without a backup: --no-backup.');
        }
    }

    private function count(array $names): string
    {
        return count($names) . ' ' . (count($names) === 1 ? 'migration' : 'migrations');
    }

    /**
     * Runs the batch, telling each migration as it goes, its own output
     * printed live. Ends with a success, or an error (exit 1) naming the one
     * that failed.
     */
    private function batch(array $names, bool $up): void
    {
        $verb = $up ? 'apply' : 'revert';
        $past = $up ? 'applied' : 'reverted';

        try {
            $results = wp_go_migrations_batch(
                $names,
                $up,
                true,
                fn ($name) => WP_CLI::log("*** {$verb}ing $name"),
                function ($result) use ($verb, $past) {
                    if ($result['done']) {
                        WP_CLI::log(sprintf('%s %s (%.3fs)', $past, $result['name'], $result['seconds']));

                        return;
                    }

                    WP_CLI::log(sprintf('failed to %s %s (%.3fs)', $verb, $result['name'], $result['seconds']));

                    if ($result['error'] !== '') {
                        WP_CLI::log($result['error']);
                    }
                }
            );
        } catch (RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }

        $done = count(array_filter($results, fn ($result) => $result['done']));
        $last = $results ? end($results) : null;

        if ($last && !$last['done']) {
            WP_CLI::error(sprintf(
                '%d of %s %s. %s failed, the rest are cancelled.',
                $done,
                $this->count($names),
                $past,
                $last['name']
            ));
        }

        // fewer than asked for: the others were done by another process meanwhile
        WP_CLI::success(sprintf('%s %s %s.', $this->count($results), count($results) === 1 ? 'was' : 'were', $past));
    }
});
