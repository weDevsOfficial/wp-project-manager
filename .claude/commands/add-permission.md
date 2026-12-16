---
description: "Add a permission: a meta capability in core/Caps.php and a thin permission class for controller routes."
---

# /add-permission: Add a permission class

## Goal
Object access is decided in one place: the `pm_*` meta capabilities in `core/Caps.php` (`map_meta_cap`). A permission class in `core/Permissions/` is a thin wrapper that a controller passes to `$this->route()`. It extends `Abstract_Permission` and implements `check()`.

## Inputs
- $ARGUMENTS: name + condition, e.g. `Delete_Milestone: only project managers can delete milestones`

## Procedure

1. **Audit what exists** to avoid duplicates:
   ```
   ls core/Permissions/
   grep -n "'pm_" core/Caps.php
   ```
   Classes: `Authentic`, `Access_Project`, `Administrator`, `Manager`, `Manager_Anywhere`, `Create_Task`, `Edit_Task`, `Complete_Task`, `Delete_Task`, `Create_Task_List`, `Edit_Task_List`, `Create_Milestone`, `Edit_Milestone`, `Create_Discuss`, `Edit_Discuss`, `Edit_Comment`, `Create_File`, `Edit_File`, `Project_Create_Capability`, `Project_Manage_Capability`, `Public_Access`, … Caps: `pm_view_project`, `pm_manage_project`, `pm_create_*`, `pm_edit_*`, `pm_complete_task`, `pm_delete_task`, `pm_view_user`, `pm_list_users`. Reuse when possible.

2. **Add the meta capability** (if no existing cap fits) in `core/Caps.php`:
   - Add `'pm_<verb>_<object>' => '<method>'` to `MAP`.
   - Write the method. Arguments are `$user_id`, then object id, then project id. For an object cap, load the object and require it to be in the project (`self::in_project()` / `self::edit_object()`), so an id from another project is refused.
   - Pro caps go in Pro `core/Caps.php` the same way.

3. **Write the class.**
   ```php
   <?php

   namespace WeDevs\PM\Core\Permissions;

   use WeDevs\PM\Core\Permissions\Abstract_Permission;

   class Delete_Milestone extends Abstract_Permission {
       public function check() {
           return $this->allow(
               'pm_edit_milestone',
               [ $this->id_param( 'milestone_id' ), $this->route_project_id() ],
               'milestone',
               __( 'You have no permission.', 'wedevs-project-manager' )
           );
       }
   }
   ```
   - `id_param()` turns arrays and objects into 0 and the rest into `absint`.
   - `route_project_id()` reads the URL's `project_id`, then the URL's `id`, then the request. The router has already copied URL params over query and body params, so the URL id wins.
   - A route with no project in the URL derives it from the object (see `Edit_Task`, used by `tasks/{task_id}/duplicate`).
   - `allow()` returns `true` or a `WP_Error`; the router merges errors into a 401/403 with the old `{ code: "errors", message: [...] }` body. Keep the `$code` and message the old class used, since API clients read them.

4. **Attach to routes** in the controller's `register_routes()`:
   ```php
   $this->route( 'POST', 'projects/{project_id}/milestones/{milestone_id}/delete', 'destroy', [ \WeDevs\PM\Core\Permissions\Delete_Milestone::class ] );
   ```
   With `register_rest_route()`, call `$this->can( 'pm_<cap>', $id, $project_id )` from a `*_permissions_check` method instead, and `legacy_permission_error()` when an old denial body must be kept.

5. **Test.**
   - `node tests/contract/run.mjs compare`: 0 differences and `access: 0 failures` for every role.
   - Route lint passes.

## Verification
- [ ] No duplicate of an existing class or cap
- [ ] The decision lives in `core/Caps.php`; the class only calls `allow()`
- [ ] Ids read with `id_param()` / `route_project_id()`, never raw `$_REQUEST`
- [ ] The object is bound to the route's project
- [ ] Attached to every route that should be gated
- [ ] Contract harness access checks and route lint green
