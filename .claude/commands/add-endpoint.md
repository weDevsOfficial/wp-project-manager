---
description: "Add a new REST endpoint: controller route, permission class, args or validator/sanitizer, store, prepare_* response."
---

# /add-endpoint: Scaffold a new REST endpoint

## Goal
Create a new endpoint end-to-end, matching the target architecture (see `.claude/rules/php-backend.md`): controller `register_routes()` → permission class on a `core/Caps.php` capability → args or validator + sanitizer → store method → `prepare_*()` response. No route file, no Fractal transformer, no Eloquent.

## Inputs
- $ARGUMENTS: free-form spec, e.g. `POST projects/{project_id}/tasks/bulk-update: bulk update task priorities`

## Procedure

1. **Parse the spec.**
   - Method (GET/POST/PUT/DELETE), path, purpose.
   - Find the module: `src/<Module>/` and its controller (`Controllers/` or `REST/`). Pro: `modules/<Module>/Src/Controllers/` or Pro `src/<Feature>/Controllers/`.

2. **Choose or create the permission.**
   - Look in `core/Permissions/` first (`Authentic`, `Access_Project`, `Create_Task`, `Edit_Task`, `Complete_Task`, `Delete_Task`, `Edit_Milestone`, `Manager_Anywhere`, `Administrator`, …). Reuse if one fits.
   - If the object needs a new rule, add a meta capability to `core/Caps.php` (`MAP` + a method that loads the object and checks it is in the project), then a thin class with `/add-permission`.
   - Public (webhook, OAuth callback) only with `Public_Access` plus an entry in `tests/contract/tools/route-lint.php` and the harness `PUBLIC_WRITE_ALLOW`.

3. **Register the route** in the controller's `register_routes()`:
   ```php
   $this->route( 'POST', 'projects/{project_id}/tasks/bulk-update', 'bulk_update', [ \WeDevs\PM\Core\Permissions\Edit_Task::class ], \WeDevs\PM\Task\Validators\<Name>::class, \WeDevs\PM\Task\Sanitizers\<Name>::class );
   ```
   - An empty permission list answers 401 (fail closed).
   - Or use `register_rest_route()` with typed `args` (`$this->id_arg()`, `$this->required_text_arg()`, `type`, `sanitize_callback`, `validate_callback`) and a `*_permissions_check` method, as `src/Category/REST/Categories_Controller.php` does.
   - A new controller class extends `WeDevs\PM\REST\RestController` (Pro: `WeDevs\PM_Pro\REST\RestController`) and is added to `src/REST/Manager.php :: CONTROLLERS` (Pro: Pro `src/REST/Manager.php`, or a module's `wedevs_pm_pro_rest_controllers` filter).

4. **Validator / sanitizer** (if you used `route()` for POST/PUT): `src/<Module>/Validators/<Name>.php`, `src/<Module>/Sanitizers/<Name>.php`, following the existing ones in the module.

5. **Store method.** All SQL goes in the module's store (`src/<Module>/DataStore/<Module>_Store.php`, extending `Core\Abstracts\Base_Store`). Use `create_item()`, `update_item()`, `query()`, `paginate()`, `in_project()` before writing new SQL; new SQL uses `$wpdb->prepare()`, allow-listed columns and `absint`-ed id lists. Writes through the store fire `wedevs_pm_created/updated/deleting/deleted` and log activity.
   - Module still on Eloquent (Project, User, Pro modules)? Add a store method rather than a new Eloquent query.

6. **Handler.**
   - Read route ids with `$this->url_param( $request, 'project_id' )`; scope every object to that project (`$store->in_project( $id, $project_id )`).
   - Sanitize every other param at entry (`sanitize_text_field`, `absint`, `wp_kses_post`, …).
   - Apply privacy with `src/Common/Privacy.php` when the endpoint lists tasks, lists, milestones, discussions, files, comments or activities.
   - Fire the module's `do_action( 'wedevs_pm_...' )` after the write.
   - Return `$this->item_response( self::prepare_<thing>( $item ), [ 'message' => ... ] )` or `$this->collection_response( $items, $total, $per_page, $page )`. Reuse the module's existing `prepare_*()`; nested users via `User_Response::item()` / `collection()`; `?with=` includes via `self::includes()`.
   - Errors: `WP_Error` with a `status`.

7. **Frontend integration.**
   - Thunk in `views/assets/src/store/<feature>Slice.js` with `createAsyncThunk` and the `api` singleton from `@hooks/useApi` (Pro: `proApi` from `@hooks/useProApi`).
   - `api.get|post|put|del('<path>', body)`; never raw fetch. `?with=` for includes.
   - The button that calls it uses `<Button busy={...}>`.

8. **Test.**
   - `node tests/contract/run.mjs record` before the change, `compare` after: existing routes 0 differences, `access: 0 failures`. Then `record` to add the new route, and commit the snapshots.
   - Route lint and class-case lint pass (see `.claude/rules/testing.md`).
   - Playwright spec if the UI uses it.

## Verification checklist
- [ ] Route registered in a controller; permission class (or `*_permissions_check`) present; no `__return_true`
- [ ] Permission resolves through a `core/Caps.php` capability and binds the object to the route's project
- [ ] POST/PUT: typed args or validator + sanitizer
- [ ] SQL only in a store, prepared; no new Eloquent query, no new transformer
- [ ] Response built with `prepare_*()` + `item_response()` / `collection_response()`
- [ ] Action hook fired on mutation (`wedevs_pm_...`)
- [ ] Frontend uses `useApi` / `useProApi`, `?with=` not `?include=`, busy button
- [ ] Contract harness and both lints green
