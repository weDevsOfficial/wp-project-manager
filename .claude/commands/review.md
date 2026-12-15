---
description: "Review staged changes or a PR against WP Project Manager standards."
---

# /review: Review changes against WP-PM standards

## Goal
Audit the current diff (staged + unstaged, or a specified PR) for compliance with this plugin's conventions. Report blockers, suggestions, and nits. Do NOT make edits.

## Inputs
- $ARGUMENTS: optional PR number (`gh pr view <num>`) or commit range. Default: `git diff HEAD`.

## Procedure

1. Determine the diff source:
   - If $ARGUMENTS looks like a PR number → `gh pr diff $ARGUMENTS`
   - Else → `git --no-pager diff HEAD` and also `git status --short`
2. List changed files. For each significant file, read it in full (not just the diff hunks).
3. Check each item below. For every issue, output: `file:line: [SEVERITY] description: fix.`

### Backend (PHP) checks
- New or changed route (in a controller's `register_routes()`):
  - Has at least one permission class (or a `*_permissions_check`); never `__return_true`, never an empty list
  - For POST/PUT: typed `args`, or validator AND sanitizer passed to `route()`
  - New controller listed in `src/REST/Manager.php` (Pro: Pro `REST\Manager` or `wedevs_pm_pro_rest_controllers`)
- Permission:
  - The decision is a `pm_*` meta capability in `core/Caps.php`; the class extends `Abstract_Permission` and returns `allow()`
  - Ids via `id_param()` / `route_project_id()`; the object is bound to the route's project
  - No `current_user_can` inlined in a handler as the only gate
- Handler:
  - Route ids read with `url_param()`; objects loaded with `in_project()` or an equivalent project check
  - Sanitizes every other param (`sanitize_text_field`, `absint`, `wp_kses_post`, …); id lists `absint`-ed
  - Lists of private-capable items use `src/Common/Privacy.php`
  - Returns `item_response()` / `collection_response()` built by `prepare_*()`
  - Keeps existing action/filter names and arguments; fires `wedevs_pm_*` after a write
- Data layer:
  - SQL only in a store (`Base_Store` subclass), through `$wpdb->prepare()`; `orderby`/columns allow-listed
  - No ORM query or model, no transformer class (Eloquent and Fractal are removed)
  - New columns in the model's `FIELDS`
  - `wedevs_pm_safe_unserialize()`, never `unserialize()`
- Response bodies unchanged unless intended: `node tests/contract/run.mjs compare` (0 differences, 0 access failures)
- PHP 7.4 to 8.4: no dynamic properties, no PHP 8-only syntax
- Class names match their file's letter case (class-case lint)
- Schema changes: `db/Create_Table.php` plus a new `core/Upgrades/` class; never edit a shipped one
- i18n: text domain literal `'wedevs-project-manager'` (never a variable)

### Frontend (React) checks
- All API calls via `hooks/useApi.js`: no raw `fetch(`
- Uses `X-WP-Nonce: PM_Vars.permission` (auto-handled by useApi: flag if bypassed)
- Sends `is_admin` on every request
- Includes via `?with=`, not `?include=`
- Task status sent as INTEGER (0/1), project status as STRING
- User attach/detach as comma-separated STRING
- Task assignees on update: full array (partial replaces: flag if partial)
- CSS isolation:
  - New classes prefixed `pm-`
  - No banned WP names: `.button .active .modal .form .card .table .spinner .notice .header`
  - Z-index ≤ 700
- shadcn/ui primitives used where applicable (Button/Sheet/Dialog/…)
- Owner UI rules: API buttons use `<Button busy>`; Cancel is outline and before the primary action; small buttons in popovers and inline forms; toasts via `useToast()` (Sonner default); `EmptyState` with the right `bordered`; Filter/Apply disabled until the draft changes; no transitions or animations except loading and drag-and-drop
- New route elements wrapped in `<RouteBoundary>`
- Icons: every `lucide-react` name exists in `lib/lucide-shim.jsx`
- Redux: async work via `createAsyncThunk`, UI state via `useState`
- Pro gating: `PM_Vars.is_pro` check or `<ProGate />`
- `.jsx` (not `.tsx`): match existing tree
- New components export typed-shape via JSDoc when public

### Free ↔ Pro bridge
- Anything added to `window.PM` in `views/assets/src/index.jsx` is a contract: flag breakage
- Pro should NEVER import Free's internals directly: must go through window.PM
- Shared libs (React, react-redux, react-router-dom, sonner, Radix) and Free's `@components/*`, `@lib/*`, `@hooks/*` MUST be webpack-externalized in Pro; no shim copies
- Changes to Free's PHP base classes, stores, permission classes or hooks that Pro calls are contract changes

### General
- No `console.log` left over (allow `console.error` for handled paths)
- No commented-out code blocks
- New PHP files: copyright header + namespace + `if ( ! defined('ABSPATH') ) exit;` when top-level
- Tests added/updated for non-trivial changes
- `phpcs.xml.dist` would still pass: call out new violations
- ESLint would still pass

## Output format

```
## Review of <branch | PR #N>

### Blockers
- file:line: [BLOCK] …
### Issues
- file:line: [ISSUE] …
### Nits
- file:line: [NIT] …
### Good
- …
```

## Verification
- Run `vendor/bin/phpcs <changed-files>` if any PHP changed (read-only check)
- Run `python3 tests/contract/tools/class-case-lint.py .` if any PHP changed
- Run `pnpm lint` if any JS changed (read-only check)
