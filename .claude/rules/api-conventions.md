# REST API Conventions

## Base

- WordPress REST API. Each controller registers its own routes (`RestController::route()` or `register_rest_route()`); see `php-backend.md`. There is no route table.
- Base URL: `PM_Vars.rest_url` (e.g., `https://site.tld/wp-json/pm/v2/`). Pro: `PM_Vars.rest_url_pro` (`pm-pro/v2`).
- Controller list: `src/REST/Manager.php` (Free), Pro `src/REST/Manager.php`.

## Auth

| Layer | Value |
|---|---|
| Nonce header | `X-WP-Nonce: PM_Vars.permission` |
| Required param | `is_admin: PM_Vars.is_admin` on EVERY request |
| Permission gate | One+ permission class passed to `route()`, or a `*_permissions_check` callback |

`PM_Vars.permission` (NOT `PM_Vars.nonce`): this is intentional and historical. Don't "fix" it.

- Routes fail closed: no permission class means 401. Public routes use `Public_Access` and must be in the route lint allow-list.
- Denials answer 401/403. Keep the old body shape when a client reads it (`legacy_permission_error()`).
- `is_admin` is a hint for the response shape, never an authorization input.

## Methods & paths

- `GET projects/{project_id}/tasks`: list
- `GET projects/{project_id}/tasks/{task_id}`: show
- `POST projects/{project_id}/tasks`: create
- `POST projects/{project_id}/tasks/{task_id}/update`: update (yes, POST not PUT: match existing)
- `POST projects/{project_id}/tasks/{task_id}/delete`: delete (yes, POST not DELETE: match existing)

PUT and DELETE are used for some routes (`/attach-users`, `/boards`): match the closest existing route in the same feature.

## Ids

- Route ids win: before permission checks run, URL params overwrite query and body params of the same name. Handlers read them with `$this->url_param( $request, '<key>' )`.
- Ids are positive integers. Lists of ids are `absint`-ed and zeros dropped.

## Includes (`?with=`)

- Opt-in via `?with=relation1,relation2` (nested: `?with=comments.creator`).
- **Never `?include=`**: only `with` is parsed.
- Store-based controllers read it with `RestController::requested_includes()` / `includes()`; the old transformers declared `$availableIncludes`. Both give the same output.

## Pagination

- `?per_page=20&page=1`
- `collection_response()` returns:
  ```json
  {
    "data": [...],
    "meta": { "pagination": { "total": 0, "count": 0, "per_page": 20, "current_page": 1, "total_pages": 1, "links": {} } }
  }
  ```

## Request body

- Frontend `useApi.js` sends POST/PUT/DELETE as JSON to the PHP side. Earlier docs claimed form-urlencoded: that was the Vue era. The current `useApi` sends JSON; the backend reads via `WP_REST_Request` which accepts both.
- GET uses query string with nested-key bracket serialization (`buildQueryString` in `useApi.js`).
- Uploads go as `FormData` through `api.upload()`.

## Response shapes

- Resource: `{ "data": { ... } }`, plus top-level keys such as `message` (`item_response( $data, $extra )`).
- Collection: `{ "data": [ ... ], "meta": { ... } }` (`collection_response()`).
- Errors: return `WP_Error` with a `status` from the handler.
- **Byte-compatible:** a refactor must not change keys, key order, types or values. The mobile app (AppBridge plugin) and Pro read these bodies. Check with `node tests/contract/run.mjs compare`.

## Data-type contracts (sender side)

| Field | Wire type | DB type |
|---|---|---|
| Task `status` | INTEGER `0` or `1` | TINYINT |
| Project `status` | STRING `'incomplete'/'complete'/'archived'/'favourite'` | VARCHAR |
| User attach/detach `users` | STRING `'1,5,12'` | n/a (parsed) |
| Task `assignees` on update | omit to keep; if sent, the full ARRAY of user ids | replaces |
| Task `estimation` | INTEGER seconds | INT |
| Dates | ISO 8601 string | DATETIME |

## Versioning

- The `v2` in the base URL is the only version moniker. New endpoints are added; existing ones are not re-versioned.
- If a breaking change is unavoidable, add a sibling route (e.g., `/v3/projects/...`): confirm with the team first.

## Adding a new endpoint

See `.claude/commands/add-endpoint.md` for the scaffold checklist.
