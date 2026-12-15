# Free ↔ Pro Bridge

The Free plugin (this repo) is the host. The Pro plugin (`../pm-pro/`) attaches at runtime through `window.PM`. Every public surface here is a contract.

## The `window.PM` object

Defined in `views/assets/src/index.jsx`. Anything added is a public API; anything removed is a breaking change for Pro.

```js
window.PM = {
  // Extension primitives
  registerSlot, registerFilter, applyFilters, doAction, addAction,
  Slot, useFilter, useSlotFills,
  injectReducer, registerRoute, useRegisteredRoutes,
  registerNavItem, useRegisteredNavItems,
  store, setDarkMode,

  // Free thunks/actions Pro may dispatch
  thunks:  { fetchTask, fetchTaskLists, fetchProjectAssignees },
  actions: { resetProjectState, openTaskSheet, closeTaskSheet, markTaskModified, focusTaskSheet },

  // Google Workspace: Free owns OAuth and the token; Pro (Calendar, Meet) dispatches these
  googleWorkspace: { fetchStatus, getAuthUrl, disconnect },

  // Free hooks Pro may call (same Redux store context)
  hooks:   {
    useProjectAssignees,
    // Whole modules, mapped by Pro's webpack externals ('@hooks/useApi' -> PM.hooks.useApi),
    // so Pro imports `{ useApi, api }`, `{ useProApi, proApi }`, `{ usePermissions, pm* }`,
    // `{ useCurrentProject }`, `{ useConfirm }` from Free: one API client, one project cache.
    useApi, useProApi, usePermissions, useCurrentProject, useConfirm,
  },

  // Free components Pro composes with
  components: {
    UserAvatar, CommentCountButton, TaskLabelBadges, ErrorBoundary, TaskStatusCircle,
    AdminRoute, ProjectRoute, LicenseRoute, ManagerRoute,
    BackButton, FileUploadArea, CommentAttachment, ProBadge, ProUpgradeModal, LicenseGuard,
    GoogleDriveAttach, GoogleDriveCommentButton, CommentLinkActions, GoogleDriveStage, DrivePickerModal,
    NewTaskSheet, TaskDetailSheet,
    AttributePicker,   // task-sheet single-value picker (Type, Priority, Milestone, Pro Sprint);
                       // the module also exports attributeChipClass / attributePillClass,
                       // used by Pro's estimate field, so ship Free and Pro together
    LoadFailed,        // failed-request state with retry (Pro Sprints, Archive)
    EmptyState,        // icon + title + hint (+ action); `compact` for tabs and panels
  },

  // Re-exported libs: Pro externalizes via webpack to use THESE instances
  libs:    { React, ReactDOM, ReactJsxRuntime, ReactRedux, ReactRouterDom, ReduxToolkit, Sonner },

  // Re-exported shadcn primitives + a few common helpers
  ui:      { /* Avatar, Badge, Button, Card, Checkbox, Dialog, … */ },

  // Re-exported Radix primitives: same context instances
  radix:   { Dialog, Popover, DropdownMenu, Select, Checkbox, … },

  // Download with progress (Pro CSV/PDF exports)
  download: { file, blob, saveBlob },

  // Shared utilities
  utils:   { urlStrippers, sanitize, pmUtils, googleLinks, download },
}
```

## Webpack externals (Pro side)

Pro's `webpack.config.js` MUST externalize:
- `react`, `react-dom`, `react/jsx-runtime`
- `react-redux`, `react-router-dom`, `@reduxjs/toolkit`
- `sonner`
- All `@radix-ui/react-*` it uses
- A function external that maps import specifiers as written (`@components/common/*`, `@components/ui/*`, `@lib/*`, `@hooks/*`) to `window.PM`; it runs before alias resolution, so only the `@…` specifiers match

**Why:** if Pro bundles its own React/Radix, contexts (DismissableLayer, FocusScope, Redux Provider) duplicate and break interaction: clicks get eaten, store reads fail.

Pro uses Free's UI, hooks and libs **only through these externals**. Pro keeps no copies or shim files of Free modules: when Pro needs another Free component, hook or helper, expose it on `window.PM` in Free and add the specifier to Pro's map. A Free module exposed whole (the hooks above, `@lib/pm-utils`) makes every one of its exports part of the contract.

## Slots (composition points)

Free declares a slot:
```jsx
<Slot name="task.detail.subtasks" />
```

Pro fills it at runtime:
```js
window.PM.registerSlot('task.detail.subtasks', SubtasksComponent)
// fires the JS hook (wp.hooks) action 'pm_slot_registered'
```

## Filters (replacement points)

Free declares a filter:
```jsx
<FilteredPage filterName="route.files.element" fallback={FilesPage} />
// or inside a component:
const Override = useFilter('route.files.element', null)
```

Pro replaces:
```js
window.PM.registerFilter('route.files.element', () => <ProFilesPage />)
```

## Dynamic Redux

Pro injects reducers:
```js
window.PM.injectReducer('sprint', sprintSlice.reducer)
```
Naming: top-level slice key matches the feature.

## Dynamic routes

```js
window.PM.registerRoute({ path: 'projects/:projectId/gantt', element: <ProjectRoute><GanttChart /></ProjectRoute> })
// optional: noSidebar, noSubNav
```

## Dynamic nav

```js
window.PM.registerNavItem({ label, path: 'gantt', icon: 'GanttChart', section: 'project', position: 26 })
```

## When Free adds/changes a contract

1. Bump expectations in `views/assets/src/index.jsx` `window.PM` export.
2. Decide: is this a **new** field (additive, safe) or a **change** (breaking)?
3. Document the contract in this file.
4. Coordinate with Pro maintainer if breaking.

## When Pro is not installed

Free must still work. Guard with:
```jsx
{typeof PM_Pro_Vars !== 'undefined' ? <ProThing /> : <FreeFallback />}
```
The `_proReady` flag on `window.PM` tells Free when Pro has finished registering slots/filters/routes: used to avoid a flash of free placeholder when Pro is installed but slow to boot.

## Backend contract (PHP)

Pro builds on Free's backend classes, so they are a contract too:

- Pro controllers extend `WeDevs\PM_Pro\REST\RestController`, which extends Free's `WeDevs\PM\REST\RestController` on the `pm-pro/v2` namespace (same `route()`, fail-closed permissions, `url_param()`, `item_response()` / `collection_response()`, `legacy_permission_error()`). Pro's `REST\Manager` adds `pm-pro/v2` to `wedevs_pm_rest_namespaces`; modules add controllers through `wedevs_pm_pro_rest_controllers`.
- Pro meta capabilities live in Pro `core/Caps.php` on the same `map_meta_cap` pattern. Pro routes also use Free permission classes (`Manager_Anywhere`, `Access_Project`, …).
- Pro reads and writes shared tables through Free's stores (`Meta_Store`, `Board_Store`, `Boardable_Store`, `Assignee_Store`, `Comment_Store`, `File_Store`, `Role_Store`, `Settings_Store`, `Task_Type_Store`, …). Pro module models extend Free's `Base_Model` and their stores `Base_Store`; Pro has no ORM or transformer code either, and none may come back.
- Pro boots only when Free has `WeDevs\PM\REST\RestController` and `WeDevs\PM\Core\Caps` (`bootstrap/start.php`); otherwise it shows an admin notice naming `PM_PRO_MIN_FREE` (`cpm-pro.php`). Renaming or removing a Free base class, store method or hook Pro calls is a breaking change.

## Anti-patterns

- ❌ Free importing from `../pm-pro/`.
- ❌ Pro importing from `wp-project-manager/views/assets/src/` (must go through window.PM).
- ❌ Bundling React/Redux/Radix in Pro (must be externals).
- ❌ A Pro copy or shim of a Free component, hook or lib (map it through the externals instead).
- ❌ Touching `window.PM` shape without coordinating with Pro repo.
