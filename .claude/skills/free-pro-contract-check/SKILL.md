---
name: "free-pro-contract-check"
description: "Verify a change to the Free plugin does not break the window.PM contract that Pro depends on. Diffs window.PM exports, slot/filter/route registrations, externalized libs, and the shape of Free thunks/actions Pro consumes. TRIGGER when the diff touches views/assets/src/index.jsx, views/assets/src/hooks/useSlot.js, store/index.js, router/routeRegistry.js, any file under @components/common, @lib or @hooks that is re-exported via window.PM, or the PHP classes Pro builds on (src/REST/RestController.php, core/Caps.php, core/Permissions/, core/Abstracts/, src/*/DataStore/). Also TRIGGER when the user mentions Pro, asks 'will this break Pro', or invokes /free-pro-contract-check."
---

# Free → Pro Contract Check

The Free plugin is the host; Pro (`../pm-pro/`) attaches at runtime via `window.PM`. Any change to that surface can break Pro.

## Workflow

1. **Identify touched contract surfaces.** Read these files in the diff:
   - `views/assets/src/index.jsx`: `window.PM` object literal
   - `views/assets/src/hooks/useSlot.js`: `registerSlot/registerFilter/applyFilters/doAction/addAction/Slot/useFilter/useSlotFills`
   - `views/assets/src/store/index.js`: `store`, `injectReducer`, `resetProjectState`
   - `views/assets/src/router/routeRegistry.js`: `registerRoute`, `useRegisteredRoutes`
   - `views/assets/src/hooks/useNavRegistry.js`: `registerNavItem`, `useRegisteredNavItems`
   - Any file in `views/assets/src/components/common/` listed under `window.PM.components`
   - Any file in `views/assets/src/components/ui/` listed under `window.PM.ui`
   - Any file in `views/assets/src/lib/` listed under `window.PM.utils`
   - `views/assets/src/hooks/useApi.js`, `useProApi.js`, `usePermissions.js`, `useCurrentProject.js`, `useConfirm.jsx`: exposed whole on `window.PM.hooks`, so every export (`useApi`, `api`, `createApi`, `useProApi`, `proApi`, …) is a contract

2. **Diff the `window.PM` shape.**
   ```
   git diff HEAD~1..HEAD -- views/assets/src/index.jsx | sed -n '/window\.PM/,/^}$/p'
   ```
   Classify each delta:
   - **Add** a new key: safe (additive).
   - **Remove** a key: BREAKING; flag and require Pro coordination.
   - **Rename** a key: BREAKING.
   - **Change a function signature**: BREAKING unless backward-compatible (new optional arg only).
   - **Change a re-export source** (e.g., shadcn primitive moved/renamed): verify the same component is still exported under the same key.

3. **Verify the Pro webpack externals still resolve.** Read `../pm-pro/webpack.config.js`:
   - `react`, `react-dom`, `react/jsx-runtime` → `React`/`ReactDOM`/`['PM', 'libs', 'ReactJsxRuntime']`
   - `react-redux`, `react-router-dom`, `@reduxjs/toolkit`, `sonner` → `['PM', 'libs', '*']`
   - Every `@radix-ui/react-*` Pro uses → `['PM', 'radix', '*']`
   - The function external maps import specifiers as written (`@components/common/*`, `@components/ui/*`, `@lib/*`, `@hooks/*`) to `['PM', '...', '...']`. It runs before alias resolution. If Free adds a new common/ui/lib/hook re-export that Pro needs, Pro's map needs the specifier.
   - Pro keeps no copies or shim files of Free modules. A Pro file that imports a Free specifier missing from the map gets bundled from Pro's own folder (or fails to build): flag it.

4. **Check slot/filter names.**
   ```
   grep -rn "registerSlot\|registerFilter\|Slot name" views/assets/src/
   ```
   - Slot names that Pro fills (search Pro repo): if Free removes a `<Slot name="X" />`, Pro's `registerSlot('X', ...)` becomes dead code.
   - Filter names: same logic for `useFilter('Y', ...)` vs Pro's `registerFilter('Y', ...)`.
   - Both sides must agree on the string literal: typos break silently.

5. **Check route registry shape.** `registerRoute({ path, element, noSidebar?, noSubNav? })`:
   - If signature changes, Pro breaks.
   - If a previously-registered route is now declared statically in Free (the `dynamicRoutes.some(r => r.path === ...)` guards in `index.jsx`), confirm Pro's still-installed Pro-specific route doesn't clash.

6. **Check Redux contract.**
   - `injectReducer(key, reducer)` shape unchanged.
   - `store.dispatch({ type: 'global/resetProjectState' })`: if the action type changes, Pro's listeners break.
   - Any new Free thunk/action exposed under `window.PM.thunks` / `.actions`: additive only.

7. **Check the PHP contract** (when PHP changed). Pro builds on:
   - `WeDevs\PM\REST\RestController` (`route()`, `url_param()`, `item_response()`, `collection_response()`, `pagination()`, `includes()`, `legacy_permission_error()`, `can()`), extended by `WeDevs\PM_Pro\REST\RestController`.
   - `core/Caps.php`, `core/Permissions/*` (Pro routes pass Free classes such as `Manager_Anywhere`, `Access_Project`), `Abstract_Permission`.
   - `core/Abstracts/Base_Model.php`, `Base_Store.php` and the shared stores (`Meta_Store`, `Board_Store`, `Boardable_Store`, `Assignee_Store`, `Comment_Store`, `File_Store`, `Role_Store`, `Settings_Store`, `Task_Type_Store`, …).
   - Hooks and filters: `wedevs_pm_rest_namespaces`, `wedevs_pm_rest_controllers`, `wedevs_pm_created/updated/deleting/deleted`, the `*_transform` and `*_transformer_default_includes` filters.
   - Pro's boot check: `class_exists` on `WeDevs\PM\REST\RestController` and `WeDevs\PM\Core\Caps` (Pro `bootstrap/start.php`, `PM_PRO_MIN_FREE`).
   Grep Pro for every renamed or removed method, class or hook:
   ```
   grep -rn "<name>" ../pm-pro --include=*.php | grep -v vendor
   ```

8. **Output.**

```
## Free → Pro contract diff

### Additive (safe)
- window.PM.foo: new field, no Pro impact.

### Breaking (requires Pro coordination)
- window.PM.bar: REMOVED. Pro repo `pm-pro/views/assets/src/.../X.jsx:Y` consumes it.

### Inspect manually
- Slot "task.detail.subtasks" body changed: Pro fill component may need to update props.

### Pro webpack externals
- All current externals still resolve.
```

## Hard rules

- **Never** rename or remove a `window.PM.*` key without coordinating with Pro.
- **Never** change a slot/filter/route NAME: add a new one if shape changes.
- **Never** stop externalizing a shared lib (React, Redux, Sonner, Radix): duplicate instances break contexts.
- **Never** rename or remove a Free PHP base class, store method, permission class or hook that Pro calls without updating Pro in the same release.
- **Always** add to `.claude/rules/free-pro-bridge.md` when introducing a new public surface.
