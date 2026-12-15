---
name: "security-review"
description: "Scan PHP + React changes in WP Project Manager for the security issues common to WordPress plugins: nonce/permission bypass, unsanitized input flowing to wp_send_json or echo, SQL injection in raw $wpdb queries, XSS via dangerouslySetInnerHTML, SVG upload bypass, missing capability checks on AJAX/REST routes, leaked secrets in JS bundle, broken CSRF protection. TRIGGER when the user says 'security review', 'audit for vulns', 'scan the diff', invokes /security-review, or asks 'is this safe'. Also trigger automatically when reviewing any change that touches a controller's register_routes(), core/Caps.php, core/Permissions/, core/Router/, src/Common/Privacy.php, a DataStore, db/, or files that handle uploads."
---

# WP Project Manager Security Review

## Scope
PHP backend, React frontend, and the bridge between them. Stack-specific threat model: WordPress plugin distributed via wp.org SVN. Untrusted input = anything from `$_REQUEST`, `WP_REST_Request`, browser, or third-party APIs (GitHub/Loom/Notion previews).

## Workflow

1. **Determine diff scope.**
   - If a PR is named, `gh pr diff <N>`.
   - Else `git --no-pager diff HEAD`.
   - List changed files; for any in the high-risk paths below, read the FULL file (not just hunks).

2. **High-risk paths** (always read in full when changed):
   - `register_routes()` in `src/*/Controllers/*.php`, `src/*/REST/*.php` (Pro: `modules/*/Src/Controllers/`, Pro `src/`): endpoint surface
   - `core/Caps.php`, `core/Permissions/*.php`, `core/Router/WP_Router.php`, `src/REST/RestController.php`: authz
   - `src/Common/Privacy.php`: private items
   - `src/*/DataStore/*.php`, `core/Abstracts/Base_Store.php`: SQL
   - `db/Create_Table.php`, `core/Upgrades/*`: schema
   - `bootstrap/loaders.php`: SVG sanitization, plugin boot
   - `views/assets/src/hooks/useApi.js`: auth wiring
   - `views/assets/src/index.jsx`: `window.PM` exposure
   - Anything mentioning `wp_send_json`, `dangerouslySetInnerHTML`, `$wpdb->query`, `eval`, `unserialize`, `file_get_contents`, `wp_remote_*`

3. **Check each issue. For every finding:** `file:line: [SEVERITY] threat: remediation`.

### Authz / permission
- Every route passes at least one permission class to `route()` (empty = 401, fail closed) or has a real `*_permissions_check`. Never `__return_true`. `Public_Access` only for webhooks/OAuth callbacks on the route lint allow-list.
- For mutation routes (POST/PUT/DELETE): the permission must check the object and project membership (`Edit_Task`, `Edit_Milestone`, …), not just `Authentic`.
- The decision is a `pm_*` meta capability in `core/Caps.php` that loads the object and refuses it when it is not in the route's project (cross-project IDOR). Permission classes only call `Abstract_Permission::allow()`.
- Ids come from the URL first: permission classes use `id_param()` / `route_project_id()`, handlers use `url_param()`. Flag a handler that loads an object by `get_param()` alone or without binding it to the project.
- Routes without a project in the URL derive it from the object (`Edit_Task`), never from a client-supplied `project_id`.
- No `current_user_can` inlined in a handler as the only gate.
- Lists of tasks, lists, milestones, discussions, files, comments and activities filter through `src/Common/Privacy.php`. A new write path that changes visibility must go through a store or fire `wedevs_pm_created/updated/deleted` so the per-request privacy cache is flushed.
- `is_admin` request param is a hint, NOT a trust boundary: never make decisions based solely on it.

### Input sanitization
- All `$request->get_param(...)` results sanitized before SQL/output:
  - `sanitize_text_field` for plain text
  - `intval` / `absint` for IDs and integers
  - `wp_kses_post` for rich text (comments, task descriptions)
  - `esc_url_raw` for URLs
  - `sanitize_email` for emails
- `wp_unslash` before sanitizing `$_POST` / `$_REQUEST`.
- Id lists: `array_map( 'absint', ... )` with zeros dropped; a scalar expected but an array sent must become 0, not pass through.
- Rich text is kses-filtered on save, not only on output.

### SQL injection
- SQL belongs in stores (`Base_Store` subclasses). `$wpdb->query` / `get_var` / `get_results` / `get_row`: MUST use `$wpdb->prepare` with placeholders for any variable.
- `orderby`, `order` and column names only from an allow-list (`Base_Store::query()` checks `FIELDS`). Table names from `wedevs_pm_tb_prefix()` / `$wpdb->prefix` + a literal, `esc_sql`-ed.
- Remaining Eloquent code (Project, User, Pro modules): flag `whereRaw` / `orderByRaw` with input, and array ids reaching bindings. Flag any NEW Eloquent query.
- Migration ALTER statements may be raw: verify the schema string is a literal, not interpolated user data.

### XSS
- Backend: PHP-rendered templates (`views/emails/`, `views/project-switch/`) must escape every echo: `esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`.
- Frontend:
  - `dangerouslySetInnerHTML` ONLY when wrapped in `sanitizeHtml` from `@lib/sanitize` (DOMPurify-based).
  - Pusher notification handler (`index.jsx`) strips inline `style="…"` and sanitizes: match that pattern.
  - No `eval`, no `new Function`, no `document.write`.

### CSRF / nonce
- Frontend: `useApi.js` injects `X-WP-Nonce: PM_Vars.permission`. Custom fetch callers must also include it.
- Backend: WordPress REST cookie auth checks `X-WP-Nonce` (`wp_rest`); without it the request runs as logged out. A path outside REST (`wp_ajax_*`, `admin_post_*`) MUST verify a nonce and a capability explicitly.

### File uploads / SVG
- SVG sanitization wired via `bootstrap/loaders.php :: wedevs_pm_clean_svg()`. Any new upload path must funnel through `wp_check_filetype_and_ext` or call the sanitizer directly.
- File path handling: never concatenate user input into a filesystem path; use `wp_unique_filename`, `wp_check_filetype`, `path_join` with `WP_CONTENT_DIR`.

### Secrets in client
- The React bundle is public. Anything in `PM_Vars` is public.
- Flag any API keys / tokens that look like they're being injected into `PM_Vars`. AI/integration tokens (OpenAI, GitHub, Notion, Loom) must stay server-side and be referenced by ID, not value.

### Third-party preview APIs
- `src/GitHub/`, `src/Loom/`, `src/Notion/`, `src/Trello/` make outbound calls.
- Always `wp_remote_get`/`wp_remote_post` with `sslverify => true`, sane timeout.
- Validate the response shape before rendering: never pipe a third-party URL into `<a href>` or `<img src>` without `esc_url`/`sanitize_url`.

### Window.PM exposure
- `window.PM` is intentionally public: Pro needs it. But avoid exposing:
  - Direct DB connection refs
  - Internal helpers that mutate state without the same authz as the API path
  - Anything that lets callers bypass `useApi.js`'s nonce/is_admin injection

### Mass assignment / overposting
- A model's `FIELDS` (or Eloquent `$fillable`) must not include privileged fields (capability flags, internal status) that a request can set. `created_by`/`updated_by` are stamped by `Base_Store`, not taken from input.
- `$store->update( $id, $request->get_params() )` is a smell: pass an explicit field list.

### Output of error details
- Don't return stack traces / SQL or ORM error messages to clients. Wrap in `WP_Error` with a generic message; log details server-side.

### Object injection / callables
- `unserialize()` / `maybe_unserialize()` on stored or request data: use `wedevs_pm_safe_unserialize()` (`allowed_classes => false`).
- No class names, callables or hook names taken from request input.

### Open redirects
- Any `wp_safe_redirect` target derived from `$_REQUEST` must be validated against `wp_validate_redirect`.

## Severity guide
- **CRITICAL**: authz bypass, unauthed RCE/SQLi/XSS, secret leak in bundle.
- **HIGH**: XSS requiring auth, CSRF on mutation, missing nonce, mass assignment.
- **MEDIUM**: missing sanitization without confirmed sink, weak validation, missing rate limit.
- **LOW**: defense-in-depth, hardening suggestions, missing helmet-equivalent headers.

## Output format

```
## Security review of <branch | PR #N>

### Critical
- file:line: [CRITICAL] ...: fix: ...

### High
- file:line: [HIGH] ...: fix: ...

### Medium / Low
- ...

### Clean areas
- ...
```

## Gotchas specific to this codebase
- `PM_Vars.permission` (not `.nonce`) is the nonce. Don't "fix" it.
- `is_admin` is a request param, NOT a permission boundary.
- Routes are WordPress REST routes registered by controllers through `core/Router/WP_Router.php`, which fails closed and copies URL params over query/body params before checks. A route registered with plain `register_rest_route()` gets neither: it needs its own `permission_callback` and must read ids from the URL.
- Gates: `tests/contract/tools/route-lint.php` (CI) and `node tests/contract/run.mjs access` (leak oracle, id fuzzing, outsider writes) must both pass.
- `compatibility-checker.php` is legacy admin-notice code; don't add new public surface there.
