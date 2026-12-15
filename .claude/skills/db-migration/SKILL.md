---
name: "db-migration"
description: "Add a database schema change for WP Project Manager. Updates db/Create_Table.php, adds a core/Upgrades class for existing sites, the model FIELDS (or Eloquent fillable/casts where a module is not on stores yet), and the prepare_* response. TRIGGER when the user says 'add a column', 'new table', 'schema change', 'migration', 'alter wp_pm_*', invokes /db-migration, or describes a feature that requires a DB change."
---

# DB Migration

## When to use this skill

Any schema change to a `wp_pm_*` table OR a new `wp_pm_*` table. NEVER edit a shipped upgrade class or rewrite history.

There is no `db/migrations/` folder any more. Schema lives in:
- `db/Create_Table.php`: fresh-install schema (`CREATE TABLE IF NOT EXISTS`). Runs on install and when `pm_db_version` is below `config/app.php` `db_version` (`Upgrade::create_tables()`).
- `core/Upgrades/Upgrade_X_Y.php`: versioned changes for existing sites, registered in `Upgrade::$updates`.

## Procedure

1. **Audit the current schema.**
   ```
   grep -n "function create_\|function crate_" db/Create_Table.php
   ls core/Upgrades/
   grep -n "db_version" config/app.php
   ```

2. **Confirm the change is forward-only.**
   - Adding a column: OK.
   - Adding a table: OK.
   - Adding an index: OK.
   - Renaming a column: forbidden in one step. Multi-step: add new + dual-write + backfill + drop old (separate releases).
   - Dropping a column: requires explicit user approval.

3. **New table:** add a `create_<name>_table()` method to `db/Create_Table.php`, call it from the constructor, use `$this->charset_collate`. Bump `db_version`.

4. **New column on an existing table:** add it to the `create_*` method (fresh installs) AND add an upgrade class for existing sites, registered in `Upgrade::$updates` under the new `db_version`:
   ```php
   <?php
   namespace WeDevs\PM\Core\Upgrades;

   class Upgrade_2_6 {
       public function upgrade_init() {
           global $wpdb;

           $table = esc_sql( $wpdb->prefix . 'pm_tasks' );

           // Idempotent: check before ALTER
           $col_exists = $wpdb->get_var( $wpdb->prepare(
               "SHOW COLUMNS FROM {$table} LIKE %s", 'priority'
           ) );

           if ( ! $col_exists ) {
               $wpdb->query( "ALTER TABLE {$table}
                   ADD COLUMN `priority` VARCHAR(20) NOT NULL DEFAULT 'normal'
                   AFTER `status`" );
           }
       }
   }
   ```
   - Always check existence; upgrades may re-run.
   - Table names: `$wpdb->prefix . 'pm_<literal>'`, escaped.

5. **Update the model:**
   - Store-based modules (`Base_Model` in `src/<Module>/Models/`): add the column to `FIELDS`. Writes drop columns that are not listed.
   - Modules still on Eloquent (Project, User, Pro modules): `$fillable`, `$casts`, `$dates`.
   - Store queries that order or filter by it: `Base_Store::query()` allow-lists `orderby` from `FIELDS`.

6. **Update the response** in the module's `prepare_*()` method (or its transformer while the module still has one):
   ```php
   'priority' => (string) $task->priority,
   ```
   A new key changes the API contract: re-record the contract snapshots on purpose.

7. **Update args / validators / sanitizers** if the new field is user-writable:
   - Typed route `args`, or `src/<Module>/Validators/` and `src/<Module>/Sanitizers/`.

8. **Frontend integration:**
   - Slice: extend the thunk payload.
   - Components: surface the new field in the relevant UI.
   - Don't break existing consumers: if the field is optional, default sensibly.

9. **Test.**
   - Fresh install: column present, default applied.
   - Upgrade: bump `db_version`, run the update from the wp-admin notice; existing rows get the default.
   - Re-run: the upgrade is a no-op.
   - `node tests/contract/run.mjs compare`, then `record` for the intended change.

## Data types: table-wide conventions

| Column kind | MySQL type | Notes |
|---|---|---|
| Status (task) | TINYINT(1) | 0/1 only |
| Status (project) | VARCHAR(20) | incomplete/complete/archived/favourite |
| Title / name | VARCHAR(255) | |
| Description / rich text | LONGTEXT | |
| Duration / estimation | INT | seconds |
| Foreign IDs | BIGINT UNSIGNED | matches `wp_users.ID` |
| Timestamps | DATETIME | UTC; `prepare_*()` formats with `wedevs_pm_format_date()` |
| Boolean flags | TINYINT(1) | not BOOLEAN |
| Serialized / JSON blobs | LONGTEXT | read with `wedevs_pm_safe_unserialize()` / `json_decode` |

## Anti-patterns

- ❌ Editing a shipped upgrade class in place.
- ❌ Using `$wpdb->prefix . 'pm_'` concatenation in a query string instead of `prepare`/interpolation of the safely-built table name.
- ❌ `DROP COLUMN` without explicit user approval.
- ❌ Forgetting to update `Create_Table.php` (fresh installs will lack the column).
- ❌ Changing only `Create_Table.php` for a column (existing sites never get it).
- ❌ Adding a column without updating the model's `FIELDS` / `$fillable` (writes silently drop the value).

## Verification

```bash
# After a fresh install or the upgrade:
wp db query "SHOW COLUMNS FROM wp_pm_tasks;"  # via wp-cli

# Re-run the upgrade to confirm it is idempotent (should not error)
```
