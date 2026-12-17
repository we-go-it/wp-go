# Updating Migrations

What Migrations relies on that its dependencies don't promise to keep, and the versions it was last
checked against. After upgrading any of them, go through the list: most of these fail silently.

## Last checked against

Checked on 2026-12-17.

| | Version |
|---|---|
| WordPress | 7.2 |
| PHP | 8.6.0 (requires 8.1) |
| MariaDB | 13.0.2 |

## What it relies on

- **`$EZSQL_ERROR`**, where `wpdb` lists every database error, the suppressed ones too. A run
  counts them before and after: if `wpdb` stops listing, a failed query no longer fails a migration.
- **`wpdb::$dbh` readable, and replaced on reconnect.** A migration whose connection was lost
  halfway is told so; if `$dbh` is no longer readable the check fails.
- **The `query` filter running before each query**, including `START TRANSACTION` and `COMMIT`. It
  turns a nested transaction into a savepoint and refuses what commits. A `wpdb` that sends
  queries another way skips it.
- **InnoDB tables.** MyISAM has no transactions: nothing is rolled back.
- **`GET_LOCK()` and `RELEASE_LOCK()`**, held by the connection. A proxy that shares connections
  between requests would share the lock too.
- **kses's functions**, `kses_remove_filters()`, `kses_init_filters()` and the
  `wp_filter_post_kses` callback on `content_save_pre`, which a run takes off and puts back.
- **`wp_go_cache_tags_purge_all()`** of cache-tags, when it's on: called after a run, as a
  migration writing with `$wpdb` fires no save hook.
- **`mysqldump` or `mariadb-dump`, through `proc_open()`**, for the backup: `--no-defaults` first,
  the password in `MYSQL_PWD`. MySQL calls that variable deprecated: gone, every backup fails with
  "Access denied", and nothing is run. `--single-transaction` is left out from MySQL 8.0.32, where
  it asks for a privilege sites don't have.
- **MariaDB's dumps start with a "sandbox mode" line** that MySQL's client refuses: left out of the
  file, by those words.
