<?php

namespace WpGo;

/**
 * The class a content migration extends, as Craft's `craft\db\Migration`.
 * Loaded by ../migrations.php in the admin and under WP-CLI.
 */

if (!defined('ABSPATH')) {
    exit;
}

abstract class Migration
{
    /** WordPress's database, for the migration to write with. */
    protected \wpdb $db;

    public function __construct()
    {
        global $wpdb;

        $this->db = $wpdb;
    }

    /**
     * What the migration does. Runs in a transaction: throw, or return
     * false, and nothing it wrote is kept. Anything else returned, nothing
     * included, is a success.
     */
    public function safeUp()
    {
    }

    /**
     * What undoes safeUp(), in a transaction as well, with the same rules.
     * One that can't be undone says so and returns false, as this does.
     */
    public function safeDown()
    {
        echo (new \ReflectionClass($this))->getShortName() . " cannot be reverted.\n";

        return false;
    }

    /**
     * Applies the migration. Override this, rather than safeUp(), for what
     * MySQL can't roll back (a table created or altered, which commits the
     * transaction it is in): then nothing is rolled back for it, and it is
     * on the migration to leave the database as it found it when it fails.
     * Returns false when it refuses.
     */
    public function up(): bool
    {
        return $this->transaction(fn () => $this->safeUp());
    }

    /** Reverts the migration; to be overridden for what safeDown() can't do. */
    public function down(): bool
    {
        return $this->transaction(fn () => $this->safeDown());
    }

    /**
     * Runs $change in a transaction, committed unless it throws or returns
     * false. False means it refused: it is rolled back and false is
     * returned; a throw is rolled back and thrown again.
     *
     * While it runs, a query is looked at before it is sent:
     *
     *  - a START TRANSACTION inside becomes a savepoint, and its COMMIT and
     *    ROLLBACK release it or go back to it, as Yii's nested transactions:
     *    MySQL's own would commit the migration's;
     *  - a COMMIT or ROLLBACK with none of its own open is refused: it would
     *    end the migration's;
     *  - CREATE, ALTER, DROP, TRUNCATE and RENAME (but of a temporary
     *    table) are refused: MySQL commits before them, so what was written
     *    until then could no longer be rolled back.
     *
     * A failed query isn't an exception in wpdb; one made while $change ran
     * is thrown once it returns (wp_go_migrations_check_errors()).
     */
    private function transaction(callable $change): bool
    {
        $connection = $this->db->dbh;
        $depth = 0;
        $errors = wp_go_migrations_errors();

        // Nested transactions become savepoints, as Yii's do: START TRANSACTION inside one commits it.
        $guard = function ($query) use (&$depth) {
            $statement = ltrim((string) $query);

            if (preg_match('/^(START\s+TRANSACTION|BEGIN)\b/i', $statement)) {
                return 'SAVEPOINT wp_go_migration_' . ++$depth;
            }

            if (preg_match('/^(COMMIT|ROLLBACK)(\s+WORK)?\s*;?\s*$/i', $statement, $match)) {
                // with none open it would end the migration's own
                if (!$depth) {
                    throw new \RuntimeException(sprintf('%s inside safeUp() or safeDown() would end the migration\'s own transaction.', strtoupper($match[1])));
                }

                return (strtoupper($match[1]) === 'COMMIT' ? 'RELEASE SAVEPOINT' : 'ROLLBACK TO SAVEPOINT') . ' wp_go_migration_' . $depth--;
            }

            if (preg_match('/^(CREATE|ALTER|DROP|TRUNCATE|RENAME)\b(?!\s+TEMPORARY\b)/i', $statement, $match)) {
                throw new \RuntimeException(sprintf('%s commits the transaction, so it can\'t be rolled back: write it in up() and down() instead of safeUp() and safeDown().', strtoupper($match[1])));
            }

            return $query;
        };

        if ($this->db->query('START TRANSACTION') === false) {
            throw new \RuntimeException('The transaction could not be started.');
        }

        add_filter('query', $guard);

        // A migration that exits, or dies of a fatal error, reaches neither
        // the catch nor the end. MySQL would roll it back with the connection,
        // but the object cache (Redis) would keep what it wrote, and a bare
        // exit would be a success to the script that ran the command.
        $open = true;
        register_shutdown_function(function () use (&$open, $guard) {
            if (!$open) {
                return;
            }

            remove_filter('query', $guard);
            $this->db->query('ROLLBACK');
            wp_cache_flush();

            if (defined('WP_CLI') && WP_CLI) {
                \WP_CLI::error((new \ReflectionClass($this))->getShortName() . ' ended the process before its end: it was rolled back, and the rest are cancelled.');
            }
        });

        try {
            $done = $change() !== false;

            if ($this->db->dbh !== $connection) {
                throw new \RuntimeException('The database connection was lost and opened again halfway: what was written before was rolled back, what was written after was kept. Check the content.');
            }

            wp_go_migrations_check_errors($errors);
        } catch (\Throwable $e) {
            $open = false;
            remove_filter('query', $guard);
            $this->db->query('ROLLBACK');

            throw $e;
        }

        $open = false;
        remove_filter('query', $guard);

        if ($this->db->query($done ? 'COMMIT' : 'ROLLBACK') === false && $done) {
            throw new \RuntimeException('The transaction could not be committed.');
        }

        return $done;
    }
}
