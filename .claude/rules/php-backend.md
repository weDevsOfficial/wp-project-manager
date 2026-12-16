# PHP Backend Rules

The backend follows the FlyHR-style architecture (ADR `docs/adr/0001-flyhr-style-backend.md`, done on branch `refactor/backend-architecture-security`). The custom route table, Fractal (`league/fractal`), Eloquent (`tareq1988/wp-eloquent`, Illuminate), Carbon and the vendor patch script are removed from Free and Pro. Every module follows the pattern below. Never add an ORM or a transformer library back.

**Response bodies must stay byte-identical.** The React apps, Pro and the mobile app (through the AppBridge plugin) read them. A change is done only when `tests/contract/run.mjs compare` shows no diff.

## Routes (controllers register their own)

- There is no `routes/` folder and no `$wedevs_pm_router`. Every `pm/v2` route is registered by its controller on the WordPress REST API.
- `src/REST/Manager.php` lists the controllers (`CONTROLLERS`, filter `wedevs_pm_rest_controllers`) and calls `register_routes()` on `rest_api_init`.
- Controllers extend `WeDevs\PM\REST\RestController` (`src/REST/RestController.php`, a `WP_REST_Controller`). Register routes with `$this->route()`:
  ```php
  public function register_routes() {
      $this->route( 'GET', 'projects/{project_id}/milestones', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
      $this->route( 'POST', 'projects/{project_id}/milestones', 'store', [ \WeDevs\PM\Core\Permissions\Create_Milestone::class ], \WeDevs\PM\Milestone\Validators\Create_Milestone::class, \WeDevs\PM\Milestone\Sanitizers\Milestone_Sanitizer::class );
      $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/update', 'update', [ \WeDevs\PM\Core\Permissions\Edit_Milestone::class ], \WeDevs\PM\Milestone\Validators\Create_Milestone::class, \WeDevs\PM\Milestone\Sanitizers\Milestone_Sanitizer::class );
  }
  ```
  (from `src/Milestone/Controllers/Milestone_Controller.php`)
- `route( $verb, $uri, $method, $permissions, $validator = null, $sanitizer = null )`. `$method` is a method name of the controller or a callable. `{name}` placeholders become digit-only route params.
- `route()` goes through `core/Router/WP_Router.php::register_route()`. Routes **fail closed**: an empty permission list answers 401 (`wedevs_pm_no_permission`). A public endpoint (webhook, OAuth callback) must list `WeDevs\PM\Core\Permissions\Public_Access` and be allow-listed in `tests/contract/tools/route-lint.php`.
- Some controllers call `register_rest_route()` directly with typed `args` (`id_arg()`, `required_text_arg()`) and a `*_permissions_check` method (see `src/Category/REST/Categories_Controller.php`). Both styles are fine; never use `__return_true`.
- Pro controllers extend `WeDevs\PM_Pro\REST\RestController` (namespace `pm-pro/v2`), listed in Pro `src/REST/Manager.php` or added by a module through `wedevs_pm_pro_rest_controllers`.
- Path placeholders are snake_case: `{project_id}`, `{task_id}`.

## Permissions

- Object access is decided in one place: meta capabilities mapped through `map_meta_cap` in `core/Caps.php` (`pm_view_project`, `pm_manage_project`, `pm_create_task`, `pm_edit_task`, `pm_complete_task`, `pm_delete_task`, `pm_edit_list`, `pm_edit_milestone`, `pm_edit_discussion`, `pm_edit_comment`, `pm_edit_file`, `pm_view_user`, `pm_list_users`, …). Pro adds its own in Pro `core/Caps.php` (`pm_create_sub_task`, `pm_edit_sub_task`).
- Arguments are object id, then project id: `current_user_can( 'pm_edit_task', $task_id, $project_id )`. Object caps load the object and refuse it when it is not in that project (cross-project IDOR).
- Permission classes live in `core/Permissions/` (Pro: `core/Permissions/` and `modules/*/Src/Permissions/`). They extend `Abstract_Permission` and implement `check()`, which returns `$this->allow( $cap, [ $object_id, $project_id ], $code, $message )`:
  ```php
  class Create_Task extends Abstract_Permission {
      public function check() {
          return $this->allow( 'pm_create_task', [ $this->route_project_id() ], 'project', __( "You have no permission.", "wedevs-project-manager" ) );
      }
  }
  ```
- Read ids with `$this->id_param( 'task_id' )` (scalar to `absint`, arrays to 0) and `$this->route_project_id()` (URL `project_id`, then URL `id`, then the request). The router copies URL params over query and body params before checks run, so the URL id wins.
- Routes with no project in the URL derive it from the object (see `Edit_Task`: `tasks/{task_id}/duplicate` reads the task's own `project_id`).
- In handlers, read route ids with `$this->url_param( $request, 'project_id' )`, never only `get_param()`.
- A `*_permissions_check` that must keep an old denial body returns `$this->legacy_permission_error( $code, $message )` (the `{ code: "errors", message: [...] }` shape API clients read).
- Reuse an existing class before writing a new one. Do not inline `current_user_can()` in a handler as the only gate.

## Privacy

- `src/Common/Privacy.php` is the only rule for private tasks, lists, milestones, discussions and files (column `is_private` or the older `pm_meta` `privacy` flag), and for their comments and activities.
- It looks up hidden ids once per request (`hidden_ids()`, `hidden_projects()`, `hidden_comment_ids()`); list queries add `Privacy::where_visible()` / `where_comment_visible()` / `where_activity_visible()`.
- The per-request caches are flushed on `wedevs_pm_created/updated/deleted`, settings saves, `profile_update` and `set_user_role` (`REST\Manager::flush_caches()`). A new write path that changes visibility must go through a store or fire one of these hooks.

## Data layer (stores, no ORM)

- `core/Contracts/Data_Store.php`: `create`, `read`, `update`, `delete`, `query`, `count`.
- `core/Abstracts/Base_Model.php`: a row as plain data. Constants `TABLE` (no prefix), `FIELDS` (writable columns), `TIMESTAMPS`. Columns read as properties (`$model->title`), plus `get_id()`, `get_prop()`, `set_prop()`, `to_array()`.
- `core/Abstracts/Base_Store.php`: prepared `$wpdb` CRUD for one table. Writes stamp `created_by`/`updated_by` and timestamps, fire `wedevs_pm_created`, `wedevs_pm_updated`, `wedevs_pm_deleting`, `wedevs_pm_deleted` with the model, and write the activity log (`Activity_Log::entry`). `query()` allow-lists `orderby` against `id`, `created_at`, `updated_at` and `FIELDS`. `$scope` fixes a column for every row (e.g. `[ 'type' => 'milestone' ]` on `pm_boards`). Helpers: `create_item`, `update_item`, `in_project`, `paginate`, `find_first`, `find_or_create`, `update_where`, `delete_where`, `insert_rows`, `meta_values`.
- Stores live per module in `src/<Module>/DataStore/` (`Category_Store`, `Comment_Store`, `File_Store`, `Milestone_Store`, `Discussion_Board_Store`, `Activity_Store`, `Kanboard_Store`, `Role_Store`, `Settings_Store`, `Task_Type_Store`, `Import_Store`, …) and shared ones in `src/Common/DataStore/` (`Meta_Store`, `Board_Store`, `Boardable_Store`, `Assignee_Store`). Pro uses Free's stores.
- Every Free and Pro module is on stores, `Project`, `User` and the Google Workspace models included. Pro module models extend Free's `Base_Model`, their stores `Base_Store`. Never add an ORM (Eloquent or another) back; a new query is a store method.
- New table access = a `Base_Model` subclass + a `Base_Store` subclass. All SQL lives in the store.

## Controllers and responses

- Path: `src/<Module>/Controllers/<Module>_Controller.php` (newer ones in `src/<Module>/REST/`). Handlers take `WP_REST_Request $request`.
- Sequence: **route args / sanitizer → permission → read ids with `url_param()` → store call → fire action → `prepare_*()` → return**.
- Build JSON in a static `prepare_<thing>()` method, then wrap it:
  - `$this->item_response( $data, [ 'message' => ... ] )` gives `{ message, data: {...} }`.
  - `$this->collection_response( $items, $total, $per_page, $page )` gives `{ data: [...], meta: { pagination } }`.
  - `self::pagination()` builds the pagination meta on its own.
- `?with=` includes still work: `self::requested_includes()` for top-level names, `self::includes( $filter, $defaults, $available, $scope )` for a nested resource (it keeps the old `*_transformer_default_includes` filter names).
- Nested users (creator, updater, assignees) come from `src/User/Helper/User_Response.php` (`item()`, `collection()`), cached per request.
- There are no transformers and no `Transformer_Manager`: every body comes from a `prepare_*()` method. Never add a transformer library back.
- Dates are native `DateTimeImmutable` (no Carbon). `wedevs_pm_make_carbon_date()` keeps its old name and returns a `DateTimeImmutable`; format output with `wedevs_pm_format_date()`.
- Keep every existing `do_action` / `apply_filters` name and argument (`wedevs_pm_after_new_milestone`, `wedevs_pm_milestone_transform`, …); add-ons hook into them.

## Validators and sanitizers

- POST/PUT routes still pass a validator and a sanitizer class to `route()` where the module has them (`src/<Module>/Validators/`, `src/<Module>/Sanitizers/`). `WP_Router` turns them into WP REST `args` callbacks.
- With `register_rest_route()`, declare typed `args` instead (`type`, `sanitize_callback`, `validate_callback`).

## Schema changes

- There is no `db/migrations/` folder any more. Fresh-install tables are in `db/Create_Table.php` (`CREATE TABLE IF NOT EXISTS`).
- Pro creates its tables on `$wpdb` with `dbDelta()` (Pro `db/Create_Table.php`, module installers); there is no schema builder.
- See `.claude/commands/add-migration.md` for the full steps (new table, new column, `db_version`).

## Sanitization and security

- `wp_unslash` first, then `sanitize_text_field`, `absint`/`intval`, `wp_kses_post` (rich text, also on save), `esc_url_raw`, `sanitize_email`.
- Id lists: `array_map( 'absint', ... )` and drop zeros; never pass a raw array into SQL.
- SQL only in stores, always through `$wpdb->prepare()`. Table names from `wedevs_pm_tb_prefix()` + a literal, escaped with `esc_sql()`. `orderby`/column names only from an allow-list.
- `unserialize()`: never. Use `wedevs_pm_safe_unserialize()` (`libs/functions.php`).
- No callables, class names or hook names from request input.
- Uploads keep going through `wp_check_filetype_and_ext`, where `wedevs_pm_clean_svg()` (`bootstrap/loaders.php`) sanitizes SVGs.

## PHP versions

- Minimum PHP 7.4 (`Requires PHP: 7.4` in `cpm.php`; release builds run on 7.4). Code must also run on current PHP 8.x up to 8.4.
- No dynamic properties: declare every property (deprecated since 8.2). No PHP 8-only syntax (named args, `match`, nullsafe `?->`, union types).

## Hooks

- Actions are named `wedevs_pm_<event>` (e.g. `wedevs_pm_after_create_task`, `wedevs_pm_after_update_task`, `wedevs_pm_after_new_milestone`). Older `wedevs_cpm_*` actions still fire; keep them.
- `wp_send_json_*` only in legacy AJAX handlers; REST handlers return arrays or `WP_Error`.
