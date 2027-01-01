# WP Project Manager: Free Plugin

WordPress project management plugin by weDevs (`wedevs-project-manager`). Teams manage projects, task lists, tasks, discussions, milestones, files, activities. Current `PM_VERSION` 4.2.0. Free plugin in this repo. Pro plugin lives at `../pm-pro/` and extends this one via a `window.PM` bridge and Free's PHP base classes.

Branch `refactor/backend-architecture-security` moves the backend to the FlyHR-style architecture (ADR `docs/adr/0001-flyhr-style-backend.md`). The move is done in Free and Pro: no ORM, no Fractal, no Carbon, no vendor patch. Follow the pattern in `.claude/rules/php-backend.md`.

---

## Tech Stack

**Backend (PHP)**
- PHP 7.4 to 8.4 (`Requires PHP: 7.4`), no dynamic properties, GPL-2.0+, WordPress plugin
- PSR-4: `WeDevs\PM\` → `src/`, `WeDevs\PM\Core\` → `core/`
- REST: WordPress REST API, `pm/v2`. Each controller registers its own routes through `RestController::route()` (`src/REST/RestController.php`) onto `core/Router/WP_Router.php`; `src/REST/Manager.php` lists the controllers. Routes fail closed (no permission = 401)
- Auth: `X-WP-Nonce` (`wp_rest`) + meta capabilities in `core/Caps.php` (`map_meta_cap`) + permission classes in `core/Permissions/` that call them
- Data: stores on prepared `$wpdb` (`core/Contracts/Data_Store.php`, `core/Abstracts/Base_Model.php`, `core/Abstracts/Base_Store.php`, `src/<Module>/DataStore/`). `tareq1988/wp-eloquent` and `league/fractal` are removed (v4.2.0); never add an ORM or transformer library back
- Responses: `prepare_*()` + `item_response()` / `collection_response()`; `?with=` includes still work, NOT `?include=`. Bodies must stay byte-identical (Pro, the React app and the mobile app read them)
- Privacy of private items: `src/Common/Privacy.php`
- DB: 20+ tables `wp_pm_*`, schema in `db/Create_Table.php`, version upgrades in `core/Upgrades/`
- Other libs: `simshaun/recurr`, `enshrined/svg-sanitize`, `appsero/client`
- Linting: PHPCS (`phpcs.xml.dist`, Plugin Check rulesets)

**Frontend (React)**
- React from WordPress (18.3), Redux Toolkit 2, React Router 7 (hash-based for WP admin)
- Tailwind 4 with the JS config (preflight OFF, `important: true`), shadcn/ui (Radix primitives)
- Tiptap 3 (rich text), @dnd-kit, Hugeicons via lib/lucide-shim, sonner 2, recharts 3
- Build: `@wordpress/scripts` (Webpack 5 + PostCSS)
- Node 22, pnpm 12 (settings, overrides for patched build tools and the 7-day wait for new versions are in `pnpm-workspace.yaml`). Single-chunk bundle (`splitChunks: false`, `LimitChunkCountPlugin({maxChunks: 1})`)
- Entry: `views/assets/src/index.jsx` → mounts `#wedevs-pm`
- Output: `views/assets/dist/pm.js`, `views/assets/dist/pm.css`
- Aliases: `@` → `src/`, `@components`, `@store`, `@hooks`, `@lib`
- i18n: `@wordpress/i18n` fed from `PM_Vars.language.pm.locale_data['wedevs-project-manager']`

---

## Critical Commands

```bash
# Frontend
pnpm install                                       # install deps
pnpm dev                                           # wp-scripts start (watch)
pnpm build                                         # production build → views/assets/dist/
pnpm lint                                          # eslint views/assets/src --ext .ts,.tsx
pnpm makepot                                       # generate languages/wedevs-project-manager.pot
pnpm release                                       # grunt release --force (build + zip)

# Backend
composer install                                   # PHP deps
vendor/bin/phpcs                                   # lint PHP per phpcs.xml.dist
vendor/bin/phpcs --report-file=phpcs-report.txt    # write report

# API contract harness (local WP with the plugin active)
node tests/contract/run.mjs seed                   # create users and fixtures
node tests/contract/run.mjs record                 # snapshot every GET route per role
node tests/contract/run.mjs compare                # diff vs snapshots + access checks (must be 0 / 0)

# Lints (run in CI)
python3 tests/contract/tools/class-case-lint.py .  # class name case matches the file
wp eval 'require dirname( PM_FILE ) . "/tests/contract/tools/route-lint.php";'   # every route has a permission

# E2E (Playwright)
cd tests/e2e-playwright && npx playwright test
```

**Run a single test:**
- Playwright: `cd tests/e2e-playwright && npx playwright test path/to/spec.ts -g "test name"`

---

## Project Structure

```
.
├── cpm.php                      : plugin entry, defines PM_VERSION
├── bootstrap/
│   ├── loaders.php              : config/lib loaders, SVG sanitizer
│   └── start.php                : boot sequence (Caps::register, REST\Manager::register), fires `wedevs_pm_loaded`
├── core/                        : framework layer (WeDevs\PM\Core)
│   ├── Caps.php                 : pm_* meta capabilities (map_meta_cap)
│   ├── Contracts/, Abstracts/   : Data_Store, Base_Model, Base_Store
│   ├── Router/                  : WP_Router (registers routes on WP REST, fail-closed checks) + Uri_Parser
│   ├── Database/                : Model_Observer (activity log observers)
│   ├── Permissions/             : permission classes, check() via Abstract_Permission::allow()
│   ├── Upgrades/                : versioned DB upgrades (Upgrade::$updates)
│   ├── WP/                      : WordPress integration (Frontend, hooks)
│   ├── Sanitizer/, Validator/   : request sanitization/validation
│   ├── Notifications/, Upgrades/, Cli/, Installer/, File_System/, …
├── src/                         : domain code (WeDevs\PM)
│   ├── REST/                    : RestController base + Manager (controller list)
│   ├── Project/, Task/, Task_List/, Milestone/, Comment/, My_Task/
│   ├── Discussion_Board/, Activity/, Category/, File/, Role/, User/
│   ├── Search/, Dashboard/, Kanban/, Settings/, Tools/, Imports/ (Trello)
│   ├── GitHub/, Loom/, Notion/, Pusher/, Calendar/, Google_Workspace/
│   │   each module: Controllers/ or REST/, DataStore/, Models/, Validators/, Sanitizers/
│   └── Common/                  : Privacy, shared stores (Meta, Board, Boardable, Assignee), traits
├── db/
│   ├── Create_Table.php         : full schema (20+ tables)
│   └── seeds/                   : role table seeder
├── config/                      : auto-loaded config files
├── libs/                        : auto-loaded helper PHP libs (configurations.php etc.)
├── views/
│   ├── emails/, project-switch/ : server-rendered templates
│   └── assets/
│       ├── src/                 : React app source
│       │   ├── index.jsx        : root: Provider, Router, window.PM API
│       │   ├── components/{ui,layout,projects,tasks,my-tasks,
│       │   │              admin-settings,common,upgrade,reports,
│       │   │              welcome,categories,settings,project-*,…}
│       │   ├── store/           : Redux slices (projects, tasks, taskLists,
│       │   │                       milestones, settings)
│       │   ├── hooks/           : useApi (createApi), useSlot, useProApi, usePermissions,
│       │   │                       useNavRegistry, useConfirm, useToast, …
│       │   ├── router/          : routeRegistry
│       │   ├── lib/             : sanitize, pm-utils, url-strippers, lucide-shim,
│       │   │                       download, colorPresets, activity-links, …
│       │   └── tailwind.css
│       ├── dist/                : BUILD OUTPUT (do not edit)
│       ├── vendor/              : the few legacy scripts PHP still registers (config/scripts.php)
│       └── images/
├── tests/                       : contract/ (API harness + lints), e2e-playwright/, Codeception acceptance
├── phpcs-xml/                   : PHPCS rulesets (plugin-check-*.xml)
├── languages/                   : .pot, .po, .mo, .json (i18n)
├── .wordpress-org/              : wp.org plugin page assets
├── tailwind.config.js, webpack.config.js, postcss.config.js, jsconfig.json
├── composer.json, package.json, pnpm-lock.yaml, pnpm-workspace.yaml
├── phpcs.xml.dist, codeception.yml, Gruntfile.js
└── readme.txt                   : wp.org readme (NOT readme.md)
```

---

## Non-Obvious Conventions

### REST API (every endpoint)
- Base URL: `PM_Vars.rest_url` (e.g., `/wp-json/pm/v2/`)
- Auth header: `X-WP-Nonce: PM_Vars.permission` **(NOT `PM_Vars.nonce`)**
- Param required on every request: `is_admin: PM_Vars.is_admin`
- Includes: `?with=assignees,comments` **(NOT `?include=`)**
- Frontend goes through `views/assets/src/hooks/useApi.js` (`createApi()`, 30 s default timeout, errors carry `.status` and `.code`). Raw `fetch` only for non-PM endpoints (WordPress core media, downloads).

### Data type gotchas
- Task `status`: INTEGER `0`/`1` (NOT boolean)
- Project `status`: STRING `'incomplete' | 'complete' | 'archived' | 'favourite'`
- Task `estimation`: SECONDS in DB → divide by 60 for minutes in UI
- User attach/detach payload: comma-separated STRING `'1,5,12'` (NOT array)
- Task `assignees` on update: omit to keep them; if sent, the array replaces the whole list

### Route definition pattern
Routes live in the controller (`src/Milestone/Controllers/Milestone_Controller.php`):
```php
class Milestone_Controller extends RestController {
    public function register_routes() {
        $this->route( 'GET', 'projects/{project_id}/milestones', 'index', [ \WeDevs\PM\Core\Permissions\Access_Project::class ] );
        $this->route( 'POST', 'projects/{project_id}/milestones', 'store', [ \WeDevs\PM\Core\Permissions\Create_Milestone::class ], \WeDevs\PM\Milestone\Validators\Create_Milestone::class, \WeDevs\PM\Milestone\Sanitizers\Milestone_Sanitizer::class );
    }
}
```
A new controller goes into `src/REST/Manager.php :: CONTROLLERS`. Always pass permission classes (an empty list answers 401). Read route ids with `$this->url_param()`. Build the body in `prepare_*()` and return `item_response()` / `collection_response()`. Don't inline `current_user_can()` in the handler as the only gate.

### CSS isolation (non-negotiable)
- All app styles scoped under `#wedevs-project-manager`
- CSS vars on `:root` so Radix portals get them
- Tailwind preflight DISABLED, `important: true` (boolean)
- All custom classes prefixed `pm-` (`pm-sidebar`, `pm-status-todo`, …)
- Banned class names (conflict with WP core): `.button .active .modal .form .card .table .spinner .notice .header`
- Max z-index: **700** (WP admin bar is 99999, media modal 160000)
- Radix portals use Radix's default container (`document.body`); theme vars on `:root` reach them
- UI rules from the owner (Sonner toasts, `<Button busy>`, outline Cancel first, small quick-action buttons, no animations except loading and drag-and-drop, `EmptyState`, Filter/Apply disabled until changed, `lucide-react` → `lib/lucide-shim.jsx`): see `.claude/rules/react-frontend.md`

### Free ↔ Pro bridge
- Free exposes `window.PM` (see `views/assets/src/index.jsx`: slots, hooks, libs, ui, radix, components)
- Pro (in `../pm-pro/`) externalizes React, Redux, Sonner, Radix, and Free's `@components/*`, `@lib/*` and `@hooks/*` (useApi, useProApi, usePermissions, useCurrentProject, useConfirm) via webpack to use Free's instances. No shim copies in Pro
- Pro PHP extends Free's `RestController` (`pm-pro/v2`), uses Free's stores and permission classes, and stays off without them (`PM_PRO_MIN_FREE`)
- Pro injects reducers (`window.PM.injectReducer`), routes (`window.PM.registerRoute`), nav items (`window.PM.registerNavItem`), slots/filters (`registerSlot/registerFilter`)
- WP action fires when Pro registers: `pm_slot_registered`

### Backend modification policy
- Backend is **not frozen**. Rebuild work merges only into `refactor/backend-architecture-security` until release work starts.
- Every new endpoint needs: a route in its controller's `register_routes()`, a permission class (or a `*_permissions_check`) on a `core/Caps.php` capability, typed args or a validator + sanitizer, a store for its SQL, and a `prepare_*()` response. No new Fractal transformer, no new Eloquent query.
- Refactors keep response bodies byte-identical: `node tests/contract/run.mjs compare` must show 0 differences and 0 access failures.

### i18n
- React: `@wordpress/i18n` → `__()`, `sprintf()`. Locale data fed from `PM_Vars.language.pm.locale_data['wedevs-project-manager']` at boot.
- PHP: `__('text', 'wedevs-project-manager')`. Text domain MUST be the literal `'wedevs-project-manager'`.
- Build pot: `pnpm makepot`. Excludes node_modules, build, tests, vendor.

### Files / extensions
- React source uses `.jsx`, NOT `.tsx` (lint config mentions `.ts,.tsx` but there is no TS in tree)
- New components: `.jsx` to match existing.

---

## Do Not Touch

| Path | Reason |
|---|---|
| `vendor/` | Composer-managed |
| `node_modules/` | pnpm-managed |
| `views/assets/dist/` | Build output (regenerated by `pnpm build`) |
| `build/` | Release artifact dir |
| `composer.lock`, `pnpm-lock.yaml` | Update only via package managers |
| `db/Create_Table.php` schema for existing tables | It uses `CREATE TABLE IF NOT EXISTS`, so a changed column never reaches existing sites: add an upgrade class in `core/Upgrades/` (see `.claude/commands/add-migration.md`) |
| `cpm.php` PM_VERSION constant | Bumped only via `pnpm release` (Gruntfile) |
| `languages/*.pot`, `*.po`, `*.mo` | Generated; edit source strings, then `pnpm makepot` |
| `compatibility-checker.php` | Legacy bootstrap guard: touch only with intent |

---

## Critical Paths (must not regress)

- `/projects` list + `/projects/:projectId/task-lists` (core navigation)
- Task create/update via `Task_Controller@store|update` + `useApi`
- Permission checks: `core/Caps.php` and `Access_Project`, `Authentic`, `Create_Task`, `Edit_Task`, `Complete_Task`, `Delete_Task`, `Administrator`
- Private items stay hidden from roles without the view_private caps (`src/Common/Privacy.php`)
- Response bodies of `pm/v2` and `pm-pro/v2` (contract snapshots in `tests/contract/`)
- Free→Pro window.PM contract (`views/assets/src/index.jsx`): breaking it breaks Pro
- React i18n boot in `index.jsx` lines 5–10 (recent fix; do not regress)
- SVG sanitization filter in `bootstrap/loaders.php :: wedevs_pm_clean_svg()`

---

## Sensitive Paths

| Path | Treatment |
|---|---|
| `.env`, `.env.example` | Test DB credentials; never commit real values |
| `vendor/`, `node_modules/` | Never edit directly |
| `core/Upgrades/` | Shipped upgrade classes are append-only; never edit one |
| `register_routes()` in controllers | Public REST surface: changing a path or body is breaking |
| `core/Caps.php`, `core/Permissions/*`, `core/Router/WP_Router.php` | Permission logic: changes affect auth everywhere |
| `src/Common/Privacy.php` | Who sees private items |
| `src/REST/RestController.php`, `core/Abstracts/*`, shared stores | Pro extends and calls these |

---

## Detailed Rules

See `.claude/rules/`:
- `code-style.md`: PHP/JS naming, formatting, imports
- `php-backend.md`: controller routes, Caps and permissions, Privacy, stores, `prepare_*()` responses, security, dates without Carbon
- `react-frontend.md`: components, Redux, hooks, useApi, owner UI rules, CSS isolation
- `free-pro-bridge.md`: window.PM contract, Slots, injectReducer, externals
- `api-conventions.md`: REST endpoint design, nonce, params, response shape
- `testing.md`: contract harness, CI lints, Playwright
- `i18n.md`: text domain, JED pipeline, makepot
- `wordpress.md`: WP hooks, sanitization, capabilities

---

## Personal Overrides

Copy `CLAUDE.local.md.example` → `CLAUDE.local.md` for per-developer notes. The local file is gitignored.
