# WordPress Integration Rules

## Hooks

### Action names

Plugin actions are named `wedevs_pm_<event>` (older `wedevs_cpm_*` ones still fire too):

```
wedevs_pm_loaded               : fires once all plugin bootstrapping is done
wedevs_pm_created / _updated   : Base_Store after every insert / update, with the model
wedevs_pm_deleting / _deleted  : Base_Store around every delete, with the model
wedevs_pm_after_create_task    : after a task is created
wedevs_pm_after_update_task    : after a task is updated
wedevs_pm_after_new_project    : after a project is created
wedevs_pm_after_save_settings  : after settings are saved
```

`pm_slot_registered` is a JS hook (`wp.hooks`), fired by `hooks/useSlot.js` when Pro registers a slot; it is not a PHP action.

Fire actions in handlers AFTER the mutation succeeds and BEFORE the response is built. Keep every existing hook name and argument list.

### Filter names

Response filters keep their old names (`wedevs_pm_milestone_transform`, `wedevs_pm_*_transformer_default_includes`) so add-ons still work after a module leaves Fractal. REST wiring: `wedevs_pm_rest_controllers`, `wedevs_pm_rest_namespaces`, Pro `wedevs_pm_pro_rest_controllers`.

Prefer dedicated, well-named filters over a single mega-filter.

## Capabilities

- Pure WP admin paths (settings UI): `current_user_can('manage_options')`.
- Object access: the `pm_*` meta capabilities in `core/Caps.php` (`map_meta_cap`), e.g. `current_user_can( 'pm_edit_task', $task_id, $project_id )`.
- Routes: a permission class in `core/Permissions/` that calls those caps through `Abstract_Permission::allow()`.
- The custom Role/Capability tables (`wp_pm_roles`, `wp_pm_capabilities`, `wp_pm_role_users`, `wp_pm_role_projects`) supplement WP roles: managed by `src/Role/`.

## Nonces

- REST endpoints: WordPress REST cookie auth checks `X-WP-Nonce: PM_Vars.permission` (the `wp_rest` nonce); without it the request runs as logged out.
- AJAX-style legacy callbacks (if any): `check_ajax_referer( '<action>', '_wpnonce' )`.

## SVG safety

`bootstrap/loaders.php :: wedevs_pm_clean_svg()` hooks `wp_check_filetype_and_ext` and runs the SVG through `enshrined/svg-sanitize`. Don't add a second SVG path that bypasses it.

## Assets

- Frontend bundle enqueued via `WeDevs\PM\Core\WP\Frontend` (in `core/WP/`).
- Custom mount point: `<div id="wedevs-pm"></div>` (or `<div id="<PM_Vars.id>"></div>` if customized).
- jQuery is still loaded by WP: used for some legacy paths. Don't depend on it for new code, but don't try to dequeue it either.

## Database

- Tables prefixed by `wp_pm_*` (after `$wpdb->prefix`). Read and write them through the module's store (`Base_Store`), not new Eloquent code.
- `wp_pm_meta` is a generic meta table used by multiple resources.
- Multisite: Pro plugin handles per-blog activation (`wp_initialize_site` hook). Free plugin assumes single site; migrations should still be idempotent.

## Compatibility

- `compatibility-checker.php` is a legacy admin notice / guard. Don't edit without intent.
- Minimum PHP: `7.4` (`Requires PHP` in `cpm.php` and `readme.txt`; `composer.json` still says `>=7.2`). Code must also run on PHP 8.x up to 8.4 with no dynamic properties.

## Plugin entry sequence

`cpm.php` → defines constants → `bootstrap/loaders.php` → `libs/configurations.php` → `compatibility-checker.php` → `bootstrap/start.php` → fires `wedevs_pm_loaded`. Order matters: don't reshuffle.

## Output

- Server-rendered templates in `views/emails/`, `views/project-switch/`.
- Always escape: `esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`.

## Updates / tracking

- `appsero/client` (insights) wired in `wedevs_pm_init_tracker()`: opt-in.
- Don't add new outbound calls without a user opt-in surface.
