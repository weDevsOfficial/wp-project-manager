# React Frontend Rules

## Component conventions

- **Functional + hooks only.** No class components. The one exception is `components/common/ErrorBoundary.jsx` (React needs a class for error boundaries).
- **File:** `.jsx` under `views/assets/src/components/<area>/<Name>.jsx`.
- **shadcn/ui first.** Compose from `@components/ui/*` before building custom UI.
- **Lazy-load pages.** Top-level route components use `React.lazy(() => import('...'))`. See `views/assets/src/index.jsx`.
- **Errors:** every route element in `index.jsx :: AppRoutes()` is wrapped in `<RouteBoundary>`, an `<ErrorBoundary resetKey={pathname}>` that resets when the route changes. Wrap every new route the same way.
- **i18n:** every user-visible string uses `@wordpress/i18n`:
  ```jsx
  import { __, sprintf, _n } from '@wordpress/i18n'
  __('Save', 'wedevs-project-manager')
  ```

## State

- **Redux Toolkit** for cross-component, async, persisted state. Slices in `views/assets/src/store/`.
- **`useState` / `useReducer`** for component-local UI state.
- **Selectors** via `useAppSelector(s => s.<slice>.<field>)`.
- **Dispatch** via `useAppDispatch()`.
- **Thunks** with `createAsyncThunk`. Name: `<feature>/<verb>` (e.g., `tasks/fetch`).
- **Pro slices** are injected at runtime via `window.PM.injectReducer('<key>', reducer)`: do NOT statically import Pro slice files from Free.
- **Reset on project change:** `dispatch({ type: 'global/resetProjectState' })`.

## API access: non-negotiable

- **Always** use `@hooks/useApi` (in components) or its `api` singleton (in slices and utils). Never call raw `fetch` for a PM endpoint.
- `hooks/useApi.js` exports `createApi(getBase)`. `api` is `createApi(() => PM_Vars.rest_url)`; `@hooks/useProApi` is `createApi(() => PM_Vars.rest_url_pro)`, so Free and Pro share one client.
- Methods: `get(ep, params, opts)`, `post(ep, body, opts)`, `put`, `del(ep, opts)`, `upload(ep, formData, opts)`.
- The client injects:
  - `X-WP-Nonce: PM_Vars.permission` header
  - `is_admin: PM_Vars.is_admin` query/body param
  - `cache: 'no-store'`
- **Timeout:** 30 s by default. Pass `{ timeout }` (ms, `0` = none) or `{ signal }` as the last argument. Uploads have no timeout unless you pass one.
- **Errors:** every failure throws an `Error` with `.status` (HTTP status, `0` with no response) and `.code` (`'timeout'`, `'aborted'`, `'network_error'`, `'invalid_json'`, the body's `code`, or `'http_error'`). Use `.status` to tell 403/404 from a failed request.
- Endpoints are checked: `?`, `#`, `&`, `..` and encoded dots in the endpoint throw. Pass query values as `params`, not in the path.
- Raw `fetch` is allowed only for non-PM endpoints (WordPress core such as `/wp/v2/media`, the promo feed, file downloads in `lib/download.js`).
- Fractal-style includes via `?with=relation1,relation2`. Never `?include=`.

## Data-type gotchas

| Field | Type sent to API | Reason |
|---|---|---|
| Task `status` | INTEGER `0`/`1` | Backend column is INT |
| Project `status` | STRING `'incomplete'/'complete'/'archived'/'favourite'` | Backend column is VARCHAR |
| User attach/detach | comma-separated STRING `'1,5,12'` | Backend trait expects string |
| Task `assignees` on update | omit to keep; if sent, the full array | A sent list replaces the rest |
| Task `estimation` | API returns SECONDS → ÷60 for minutes UI | Stored in seconds |

## UI rules (owner decisions)

- **Toasts:** Sonner's own toast. Call `useToast()` (`hooks/useToast.js`): `toast.success|error|warning|info(message, description, opts)`. `opts.user` shows that user's avatar in Sonner's icon slot (`pm-toast-avatar`). The app `<Toaster>` in `index.jsx` uses `expand` and `richColors`. No custom toast cards.
- **Busy buttons:** every button that calls the API uses `<Button busy={saving}>` (`components/ui/button.jsx`). `busy` disables it, sets `aria-busy` and shows the spinner without a width jump. Menu items and instant-save toggles are disabled while the request runs.
- **Cancel:** `variant="outline"` (bordered), placed **before** the primary action.
- **Quick-action size:** buttons in popovers and inline create/edit forms are small (`h-8 px-3 text-[13px]`, with matching inputs). Page actions, toolbars and dialog footers keep the 44px size.
- **No animations or transitions.** Only loading indicators (`animate-spin`, `animate-pulse`, the indeterminate bar) and drag-and-drop motion (dnd-kit sorting transitions) move. Tailwind's transition utilities are off and `tailwindcss-animate` is removed.
- **Empty states:** `components/common/EmptyState.jsx`. Default is a dashed frame. `bordered` makes it a card (page level). `bordered={false}` drops the frame inside framed parents and popovers. `compact` for tabs and panels.
- **Current choice in a menu:** a single-choice menu (sort, priority, status) uses `DropdownMenuRadioGroup` + `DropdownMenuRadioItem`, which marks the current value with a check. Do not grey out or disable the current option.
- **Filters:** Filter/Apply buttons are disabled until the draft differs from the applied filters (see `KanbanBoard/parts/FilterPanel.jsx`, My Tasks).
- **Task quick actions:** shared in `components/tasks/TaskQuickActions.jsx` (`useTaskQuickActions`, `TaskQuickActionItems`), used by `TaskRow` and My Tasks rows. Edits send only the changed field.
- **Task list sort:** `?sort=` in the URL (`due`, `priority`, `title`, `newest`); `sortTaskList()` and `TASK_SORTS` in `lib/pm-utils.js`. Sorting changes the display only; drag-and-drop reorder is off while a sort is active.
- **Icons:** `lucide-react` is aliased to `lib/lucide-shim.jsx` (Hugeicons underneath). Only the names listed there exist; an unlisted name crashes. Add new icons to the shim, and check first whether a Hugeicons import for it is already there.

## CSS

- All custom classes prefixed `pm-`.
- Tailwind: utilities ARE `!important` (config): no need for `!important` in handwritten CSS.
- Preflight is OFF. Don't rely on browser default-reset behavior.
- Banned class names: `.button .active .modal .form .card .table .spinner .notice .header`.
- z-index ≤ **700** inside the app.
- Radix portals use Radix's default container (`document.body`). Theme variables live on `:root`, so portal content still gets them.
- The Toaster also portals to `document.body` with an explicit z-index in `index.jsx`.

## Hooks

- Custom hooks live in `views/assets/src/hooks/`.
- One concept per hook. Compose, don't expand.
- Key existing hooks:
  - `useApi`: REST client (`createApi`, `api`)
  - `useSlot`: Slot/Fill bridge + filters
  - `useProApi`: same client on `pm-pro/v2`
  - `usePermissions`: `isAdmin`, `isPro`, project role
  - `useNavRegistry`: Pro nav registration
  - `useConfirm`: promise-based confirm dialog
  - `useToast`: Sonner wrapper
  - `useProjectAssignees`, `useCurrentProject`: shared queries
  - `useActiveProModules`
- `useApi`, `useProApi`, `usePermissions`, `useCurrentProject` and `useConfirm` are exposed whole on `window.PM.hooks` for Pro. Their exports are a Pro contract (see `free-pro-bridge.md`).

## Routing

- React Router v6, **HashRouter** (`/#/projects`): required for WP admin compatibility.
- Free routes in `index.jsx :: AppRoutes()`, each inside `<RouteBoundary>`.
- Pro routes registered at runtime via `window.PM.registerRoute({ path, element })`.
- Project routes wrapped in `<ProjectRoute>`, admin in `<AdminRoute>`, manager in `<ManagerRoute>`, license in `<LicenseRoute>`.
- "Replaceable" pages: `<FilteredPage filterName="route.<name>.element" fallback={Default} />`: Pro overrides via `registerFilter`.

## Pro gating

- Check `PM_Vars.is_pro` for capability gates, or use:
  - `<ProGate featureName="X" />` for inline placeholders.
  - `<ProFeaturePlaceholder ... />` for full-page placeholders shown when Pro hasn't registered a route.
- Pro components: `React.lazy()` and wrapped behind the gate.

## Build constraints

- Single chunk: `splitChunks: false`, `LimitChunkCountPlugin({ maxChunks: 1 })`.
- Bundle output: `views/assets/dist/pm.js`, `pm.css`. **Never** edit these by hand.
- jQuery is an external (still used by legacy parts): don't bundle it.

## Testing

- Playwright specs in `tests/e2e-playwright/`.
- Cover golden path + the gotchas above (status as int, comma-separated users, `?with=`).
- `PM_SLOW_API_MS` delays every `pm/v2` and `pm-pro/v2` response in e2e runs, to prove loading states and no double submits.

## Anti-patterns

- ❌ Raw `fetch` to a PM endpoint (use `useApi`).
- ❌ `window.pmBus`, `window.pmChart*`, `window.PM_*` ad-hoc globals (deleted: use module-scoped event bus or Redux).
- ❌ Importing Pro internals from Free.
- ❌ Class components (except `ErrorBoundary`).
- ❌ Direct shadcn copy without using `@components/ui/`.
- ❌ New transitions or animations outside loading and drag-and-drop.
- ❌ A route element without `<RouteBoundary>`.
