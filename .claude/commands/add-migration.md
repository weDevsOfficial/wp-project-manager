---
description: "Add a database schema change: Create_Table.php for fresh installs, a core/Upgrades class for existing sites."
---

# /add-migration: Add a DB schema change

## Goal
Evolve a `wp_pm_*` table. There is no `db/migrations/` folder any more (`Migrater` still globs it and finds nothing). Schema lives in two places:
- `db/Create_Table.php`: the full schema for fresh installs (`CREATE TABLE IF NOT EXISTS`). It runs on install and again when `pm_db_version` is below `config/app.php` `db_version` (`Upgrade::create_tables()`).
- `core/Upgrades/Upgrade_X_Y.php`: versioned changes for existing sites, listed in `Upgrade::$updates`. Never edit a shipped upgrade class.

## Inputs
- $ARGUMENTS: description, e.g. `add priority column to wp_pm_tasks`

## Procedure

1. **New table:** add a `create_<name>_table()` method to `db/Create_Table.php` and call it from the constructor. Use `$this->charset_collate` and `CREATE TABLE IF NOT EXISTS`. Bump `db_version` in `config/app.php` so existing sites run `Create_Table` again.

2. **New column on an existing table:** `CREATE TABLE IF NOT EXISTS` does not add it on existing sites.
   - Add the column to the table's `create_*` method in `db/Create_Table.php` (fresh installs).
   - Add `core/Upgrades/Upgrade_<X_Y>.php` with an `upgrade_init()` that adds it idempotently, and register it in `Upgrade::$updates` under the new `db_version`:
   ```php
   global $wpdb;

   $table = esc_sql( $wpdb->prefix . 'pm_tasks' );

   $col_exists = $wpdb->get_var( $wpdb->prepare(
       "SHOW COLUMNS FROM {$table} LIKE %s", 'priority'
   ) );

   if ( ! $col_exists ) {
       $wpdb->query( "ALTER TABLE {$table}
           ADD COLUMN `priority` VARCHAR(20) NOT NULL DEFAULT 'normal' AFTER `status`" );
   }
   ```
   - Always check existence first; upgrades may re-run.
   - Schema additions are forward-only; never `DROP COLUMN` without explicit user approval.

3. **Update the model.** Store-based modules: add the column to the `Base_Model` subclass's `FIELDS` (`src/<Module>/Models/`), otherwise writes drop it. Modules still on Eloquent (Project, User, Pro modules): `$fillable` / `$casts`.

4. **Update the response.** Add the field in the module's `prepare_*()` method (or, while the module still has one, its transformer). Adding a key changes the contract: say so in the PR and re-record the contract snapshots.

5. **Run.**
   - Fresh site: activate the plugin and check the column.
   - Existing site: bump `db_version`, open wp-admin, run the update from the notice, check the column and the default on old rows.
   - `node tests/contract/run.mjs compare`, then `record` for the intended new key.

## Verification
- [ ] Column/table present on a fresh install and after upgrading an existing site
- [ ] Existing rows have the default value
- [ ] Re-running the upgrade is a no-op
- [ ] `db/Create_Table.php` includes the change
- [ ] `FIELDS` (or `$fillable`) updated
- [ ] `prepare_*()` exposes the field; contract snapshots re-recorded on purpose

## Anti-patterns
- ❌ Editing a shipped upgrade class
- ❌ Renaming a column (add new + copy + drop old in separate releases)
- ❌ Touching `wp_pm_*` schema outside `Create_Table.php` / `core/Upgrades/`
