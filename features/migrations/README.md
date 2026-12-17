# Migrations

A feature of [WP-Go](../../README.md), off until turned on in the WP-Go screen. A port of Craft CMS's
content migrations: for when the site's content has to be updated or moved (a block renamed, a field
split in two, a term merged) and the same change has to happen, once, on every environment.

A migration is a PHP file. The site keeps which ones it has applied in a table of its own, and
applies the new ones in the order of their names, from a **Content Migrations** screen under Tools
or from the command line.

## Where the files live

| Where | Folder |
|---|---|
| Bedrock (a `config/application.php` in the project's root) | `migrations/` in the project's root, outside the web root, as Craft's |
| anywhere else | `migrations/` in the active theme |

`wp_go_migrations/path` filters it. A file is `m<yymmdd>_<hhmmss>_<name>.php`, up to 180 characters
before the `.php`, and holds the class of the same name in the `WpGo\ContentMigrations` namespace.
Other files in the folder are ignored.

## Writing one

`wp migrations create replace_hero_block` writes the file from a template. `safeUp()` is what it does,
`safeDown()` what undoes it. Both run in a transaction: throw, or return `false`, and nothing it wrote
is kept.

```php
namespace WpGo\ContentMigrations;

use WpGo\Migration;

class m261217_101500_replace_hero_block extends Migration
{
    public function safeUp()
    {
        // the block's comment, and the name ACF repeats in its attributes
        $this->db->query("UPDATE {$this->db->posts}
            SET post_content = REPLACE(REPLACE(post_content, 'wp:acf/hero ', 'wp:acf/banner '), '\"acf/hero\"', '\"acf/banner\"')
            WHERE post_content LIKE '%wp:acf/hero %'");
    }

    public function safeDown()
    {
        echo "m261217_101500_replace_hero_block cannot be reverted.\n";

        return false;
    }
}
```

With WordPress's functions, which take slashed values: `wp_slash()` what you read.

```php
public function safeUp()
{
    foreach (get_posts(['post_type' => 'page', 'numberposts' => -1, 'post_status' => 'any']) as $page) {
        $result = wp_update_post(['ID' => $page->ID, 'post_content' => wp_slash(str_replace('hero', 'banner', $page->post_content))], true);

        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
    }
}
```

`$this->db` is `$wpdb`. What a migration prints is shown on the screen and in the terminal.

## The screen

**Tools > Content Migrations** (administrators): the new migrations, the applied ones with when,
and **Apply new migrations**, which applies all the new ones and says how it went: a notice per run,
with the error and the output of the one that failed. The menu carries the number of new ones.
Reverting isn't on it, as in Craft: that is the CLI's.

## The commands

`wp migrations`, not `wp migrate`: the WP Migrate plugin has that one.

| | |
|---|---|
| `wp migrations create <name>` | writes a new migration from the template |
| `wp migrations list [--status=new\|applied] [--format=…]` | the new ones, then the applied ones |
| `wp migrations up [<limit>] [--no-backup] [--yes]` | applies the new ones, all by default |
| `wp migrations down [<limit>\|all] [--no-backup] [--yes]` | reverts the last applied, 1 by default |
| `wp migrations redo [<limit>\|all] [--no-backup] [--yes]` | reverts and applies again |
| `wp migrations to <target> [--no-backup] [--yes]` | applies, or reverts, until the site is at it |
| `wp migrations mark <target> [--yes]` | the same in the history only, running nothing |

`<target>` is a name, or its `yymmdd_hhmmss`. The first that fails stops the rest, which are
cancelled.

## The transaction

`up()` and `down()` call `safeUp()` and `safeDown()` in a database transaction (InnoDB), committed
when they return, rolled back when they throw or return `false`. Then:

- **A failed query throws.** `$wpdb` returns false and goes on; the migration is failed when it
  returns. A `WP_Error` is not a query: check for it.
- **Rolled back is the database.** Not files written, mail sent or HTTP requests made. The object
  cache is emptied after every run, so it holds nothing the rollback took back.
- **`exit` in a migration is a failure**, as a fatal error: rolled back, and the command exits with 1.
- **A nested transaction is a savepoint**, as in Yii: `START TRANSACTION` inside, and its `COMMIT`
  and `ROLLBACK`. A `COMMIT` or `ROLLBACK` with none of its own is refused.
- **`CREATE`, `ALTER`, `DROP`, `TRUNCATE` and `RENAME` are refused in `safeUp()`**: MySQL commits
  before them, and what came before could no longer be rolled back. A migration that needs them
  overrides `up()` and `down()` in place of `safeUp()` and `safeDown()`, with no transaction, and
  puts the database back itself when it fails. A temporary table is fine.
- WordPress's filter on post content (`kses`) is off while they run, from the CLI as from the
  screen, so a migration saves what it is given.

## The backup

Before `up`, `down`, `redo` and `to`, and from the screen while its box is ticked, the whole database
is dumped with `mysqldump` (or `mariadb-dump`) to the project's `storage/backups/`, as Craft does:
`<database>-<yyyymmdd>-<hhmmss>-before-migrations.sql.gz`, in UTC. If it fails, nothing is run.
`--no-backup` goes without.

- The last 20 are kept (`wp_go_migrations/max_backups`; 0 keeps them all).
- The folder ignores itself in git: it holds the whole database, users included.
- Not on Bedrock there's no folder until `wp_go_migrations/backup_path` gives one, outside the web
  root: inside it, anyone could download the database.
- Nothing is restored on its own, as a migration that fails is rolled back. To go back to a backup,
  losing what was written since: `gunzip -c storage/backups/<file> | wp db import -`.
- A deploy that puts each release in a folder of its own needs `storage/` shared between them, or
  the backups go with the old releases.

## On a deploy

```sh
wp migrations up --yes
```

Without `--yes` a script with no input stops at the question and exits with 0.

## A new site

A site built from scratch with what the migrations do already in it applies none of them:
`wp migrations mark <the last one>` writes them to the history.

## What differs from Craft

- Only the content track: no plugin or core migrations, so no `migrate/all`.
- A backup is made, but not restored on its own after a failure: the transaction already took it back.
- `list` in place of `history` and `new`; no `fresh`.
- The error and the output of a run are shown on the screen.
- A lock: two runs at once are refused (`Migrations are already running.`).
- The caches are emptied after a run: the object cache, and the static copy of the site (cache-tags).

## API

| | |
|---|---|
| `wp_go_migrations_path(): string` | the folder, no trailing slash |
| `wp_go_migrations_history(): array` | `[name => applied (UTC)]`, the last first, read from the table every time |
| `wp_go_migrations_new(): string[]` | the new migrations, the oldest first |
| `wp_go_migrations_run($name, $up, $live)` | one migration, applied or reverted, and recorded |
| `wp_go_migrations_batch($names, $up, …)` | several, under the lock, stopping at the first that fails |
| `wp_go_migrations_between($target)` | `[$up, $names]` to reach a migration |
| `wp_go_migrations_mark($names, $up)` | the history written, nothing run |
| `wp_go_migrations_create($name)` | writes a new file, returns its path |
| `wp_go_migrations_backup(): string` | backs up the database, returns the file's path |
| `wp_go_migrations/path` | filter: the folder |
| `wp_go_migrations/backup_path` | filter: the backups' folder |
| `wp_go_migrations/max_backups` | filter: how many are kept, 20 |
| `wp_go_migrations/dump_program` | filter: the path of `mysqldump` |
| `wp_go_migrations/ran` | action: after a run, `$names` done and `$up` |

## Files

| | |
|---|---|
| `migrations.php` | the feature: the table, the folder, the history |
| `includes/migration.php` | `WpGo\Migration`, the class a migration extends |
| `includes/run.php` | running, marking and creating them |
| `includes/backup.php` | the database backed up before they run |
| `includes/screen.php` | the Tools screen |
| `includes/cli.php` | `wp migrations` |

## Upgrading

What it relies on, and the versions it was last checked against, are in `UPDATING.md`.
