# Testing

## Suites

- **API contract harness** for every `pm/v2` and `pm-pro/v2` route: `tests/contract/run.mjs`. This is the "nothing broke" gate for backend work.
- **Lints** that run in CI: `tests/contract/tools/class-case-lint.py` and `tests/contract/tools/route-lint.php`.
- **Playwright** for browser E2E: `tests/e2e-playwright/`.
- **Codeception** is still configured (`codeception.yml`, `acceptance` suite with one Cest). There are no `unit/` or `functional/` test folders today.

## Contract harness

```bash
node tests/contract/run.mjs seed      # (re)create users and fixtures through the API
node tests/contract/run.mjs record    # write snapshots/<role>.json from the current code
node tests/contract/run.mjs compare   # diff against the snapshots, then run the access checks
node tests/contract/run.mjs access    # only the access checks
```

- Roles: admin, manager, coworker, client, outsider. Every GET route is called as each role; status and JSON body are snapshotted (volatile keys like dates and URLs are ignored).
- Access checks: a leak oracle (marker text from a project the role cannot see, and from private items), id fuzzing on query params, and anonymous/outsider writes against another project.
- Env: `CONTRACT_BASE_URL` (default `http://localhost:8901`), `CONTRACT_ADMIN_USER` / `CONTRACT_ADMIN_PASS`, `CONTRACT_STATE_DIR` (one per site: Free-only and Free + Pro keep separate seeds and snapshots; Pro's live in `tests/contract/pro/`), `CONTRACT_CONCURRENCY`.
- Workflow for a refactor: `record` on the code before the change (same seed), make the change, then `compare` must print `compare: 0 differences` and `access: 0 failures`.
- A deliberate response change: say so in the PR, then `record` again and commit the new snapshots with the change.
- Exit code 1 on any diff or access failure. It is not in CI yet; run it locally before you push backend changes.

## Lints (CI, `.github/workflows/e2e-pm.yml`)

- `python3 tests/contract/tools/class-case-lint.py .` fails when PHP names a plugin class with a different letter case than its file (fatal on Linux hosts).
- `route-lint.php` runs inside WordPress (`wp eval`) and fails when a `pm/v2` or `pm-pro/v2` route has no `permission_callback`, uses `__return_true`, or uses `Public_Access` without being on its allow-list.

## When to write a test

- New or changed endpoint → contract harness `record`/`compare`; add fixtures to the seed if the route needs data.
- New permission class or meta capability → the harness access checks must stay at 0 failures for every role; add a Playwright role spec when the UI changes for a role.
- New UI flow that hits the API → Playwright spec.
- Bug fix → regression test FIRST. Reproduce red, then turn it green.

## Playwright conventions

- Specs in `tests/e2e-playwright/tests/<area>/`.
- `npx playwright test` from that dir. CI uses wp-env (`tests/e2e-playwright/.wp-env.json`, PHP 8.1).
- Use `data-testid` attributes for stable selectors; avoid Tailwind class targeting.
- Network mocking: prefer the real backend (local WP). For isolation tests, intercept routes under `**/wp-json/pm/v2/**`.
- `PM_SLOW_API_MS` (`utils/slowApi.ts`) delays every `pm/v2` and `pm-pro/v2` response, to prove loading states and that busy buttons block double submits.

## Running

```bash
# Contract harness (local WordPress with the plugin active)
node tests/contract/run.mjs compare

# Lints
python3 tests/contract/tools/class-case-lint.py .
wp eval 'require dirname( PM_FILE ) . "/tests/contract/tools/route-lint.php";'

# Playwright
cd tests/e2e-playwright
npx playwright test
npx playwright test path/to/spec.ts -g "name pattern"
npx playwright test --headed --debug

# Codeception (acceptance only)
vendor/bin/codecept run acceptance
```

## What NOT to test

- Third-party libs (Radix, Sonner, dnd-kit): assume they work.
- Build output (`views/assets/dist/`).

## CI

- `.github/workflows/e2e-pm.yml` (push, pull request, weekly cron): wp-env, class-case lint, route permission lint, then the Playwright suite in shards.
