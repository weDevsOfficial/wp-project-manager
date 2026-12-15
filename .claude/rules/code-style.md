# Code Style

## PHP

- **PSR-4** autoloading: `WeDevs\PM\` → `src/`, `WeDevs\PM\Core\` → `core/`.
- **Indentation:** 4 spaces. Match existing files.
- **Naming:**
  - Classes: `PascalCase_With_Underscores` (legacy WP style; match existing, e.g., `Task_Controller`, `Create_Task`, `Milestone_Store`). Newer REST classes use `Categories_Controller` under `src/<Module>/REST/`.
  - Class names must match their file name's letter case exactly (Linux hosts are case-sensitive). CI runs `tests/contract/tools/class-case-lint.py`.
  - Methods: `snake_case` (`change_status`, `get_tasks`).
  - Variables: `$snake_case`.
  - Constants: `UPPER_SNAKE` (`PM_VERSION`, `PM_FILE`).
- **File header:** new top-level PHP files include
  ```php
  <?php
  if ( ! defined( 'ABSPATH' ) ) { exit; }
  ```
- **Namespace** declared on the first non-comment line.
- **Use statements** grouped (vendor, then internal), one per line.
- **Sanitization first**: sanitize at controller entry, not in models.
- **SQL lives in stores** (`src/<Module>/DataStore/*_Store.php`, extending `Core\Abstracts\Base_Store`), always through `$wpdb->prepare()`. No new Eloquent queries, no SQL in controllers.
- **WordPress text domain:** literal `'wedevs-project-manager'` (string). Never a variable. Never concatenated.
- **Hooks:** `do_action()` / `apply_filters()` named `wedevs_pm_<event>` (e.g., `wedevs_pm_after_create_task`). Never rename an existing hook.
- **PHP 7.4 to 8.4:** no dynamic properties (declare every property), no PHP 8-only syntax.
- **Line endings:** despite `.editorconfig` saying `eol=lf`, the committed **source files (PHP/JS/JSX/CSS) are actually CRLF** (dotfiles/`.md` under `.claude/` are LF). **Match whatever the file you're editing already uses**: never flip a file's endings, or the whole file churns in the diff. For CRLF source, re-normalize edits with `perl -0777 -i -pe 's/\r?\n/\r\n/g' <file>`.
- **Final newline** at EOF.

## JavaScript / JSX

- **Files:** `.jsx` for components, `.js` for plain modules. No `.tsx` in tree (lint config mentions TS but it's unused: match existing).
- **Indentation:** 2 spaces (match existing `views/assets/src/**`).
- **Imports:**
  - Order: React → third-party → `@` aliases → relative → CSS.
  - Aliases: `@`, `@components`, `@store`, `@hooks`, `@lib` (see `webpack.config.js`).
  - Default import for React: `import React from 'react'`.
  - Side-effect imports last (`import './styles.css'`).
- **Naming:**
  - Components: `PascalCase` (file + export).
  - Hooks: `useCamelCase` (file `useThing.js`).
  - Redux slices: `<feature>Slice.js`, exports `<feature>Slice`.
  - Async thunks: `<feature>/<verb>` (e.g., `tasks/fetch`).
  - Utility functions: `camelCase`.
  - Constants: `UPPER_SNAKE` for module-level, `camelCase` for local.
- **Components:** functional + hooks only. No class components.
- **Default vs named exports:** prefer named exports for components and hooks. Lazy-loaded pages use default export (see `index.jsx` `React.lazy()` calls).
- **Props:** destructure in signature. Mark JSDoc shape for public components.
- **Async:** `async`/`await`. No `.then().catch()` chains except for Redux thunk integration.
- **Quotes:** single `'…'`. Backticks for templates.
- **Semicolons:** off (existing files omit them). Match the surrounding file.
- **Trailing commas:** match the file.
- **Tailwind utilities:** join with `cn()` from `@lib/utils`.

## CSS

- **Class prefix:** `pm-` for every custom class.
- **Scope:** all rules live under `#wedevs-project-manager`. CSS variables on `:root` (so Radix portals inherit).
- **No `!important` in handwritten CSS**: Tailwind utilities already carry `!important` via config (`important: true`). Use a utility instead.
- **Banned class names** (collide with WP core): `.button .active .modal .form .card .table .spinner .notice .header`.
- **Z-index max: 700.** Never exceed.

## Comments

- Default: **no comments**. Names should explain the what.
- Write a comment only when the **why** is non-obvious: a workaround, an invariant, a hidden constraint. One short line max.
- No multi-paragraph doc blocks. No "added for issue #123" rot.
- PHPDoc on PUBLIC controller methods is fine when it documents the route shape; otherwise skip.

## Logging

- PHP: `error_log()` only for unrecoverable conditions in dev paths. Never log secrets.
- JS: `console.error` for handled errors at module boundaries. No `console.log` in committed code.
