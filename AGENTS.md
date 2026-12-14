# Project instructions

Instructions for coding agents working on this repository. People start with
[README.md](README.md).

## Context

- Product: Croon, a headless CMS that installs on conventional PHP hosting
  by FTP and `/install`, with a panel for editors and a REST Content API for
  any frontend. This repository is Croon Community; Croon Pro is a separate
  package that plugs into the extension contract.
- Stack: a PHP >= 8.3 core on Symfony 7.4 LTS components with a thin kernel
  of its own (not the Symfony framework bundle), and a Vue 3 + Vite
  single-page admin panel.
- Build and dependencies: Composer and pnpm in development only; the
  distributed ZIP ships `vendor/` and the compiled panel.
- Delivery: a downloadable ZIP and a built-in updater. No required external
  services.

## Commands

- Install: `composer install`, `pnpm install`.
- Develop: `composer serve` (PHP on :8000) and `pnpm dev` (panel on :5173).
- Format: `composer format`, `pnpm format`.
- Validate: `composer check` (Pint, PHPStan max, Pest) and `pnpm check`
  (Prettier, ESLint, Vitest, vue-tsc and build, Playwright).

## Architecture

- One operations engine, two clients: every structural action (create a
  model, add a field, apply a migration, create a seeder) is an engine
  operation exposed by the admin API. The panel and agents (MCP) are clients
  of that API and never bypass it, so validation, permissions, and the
  change log are identical for both.
- Schema lives in declarative files (the source of truth) with immutable
  internal IDs separate from API names; the database is derived from them.
- Content is stored as JSON documents keyed by UUID, with index tables for
  filtering and sorting. SQLite by default, MySQL optional. Never rely on
  auto-increment IDs across installations.
- The MCP server is an adapter over the admin API, never a core dependency.
- A site's frontend only reads the Content API (REST), apart from the
  public endpoints packages add (such as Pro's form submissions).
- Builder, migration, and seeder logic lives in reusable services, never in
  controllers or panel code.
- What Croon does, for the people who use it: https://croon.dev/docs
  (installation, models and field types, the Content API, the admin API,
  agents, packages, and extensions). Each class's docblock says why it
  exists; read the code around a change before making it.

## Rules

- The source ships to every installation and is read by its users: it must
  be exemplary. PHP: `declare(strict_types=1)`, `final` and `readonly` by
  default, typed everything, PHPStan at max level with no ignores unless
  justified inline, PSR-4 under `Croon\`. Vue: `<script setup lang="ts">`,
  type-based props and emits, scoped SCSS with BEM. No dead code, no
  commented-out code, no TODOs without context; a short docblock on each
  class says why it exists.
- Croon must run on conventional shared PHP hosting without SSH, Composer,
  Node, or Docker. Anything that needs them at runtime is out of scope.
- Long work (data migrations, image processing, AI batches) runs in
  resumable batches that fit shared-hosting execution time limits.
- Permissions are enforced on the server, never only by hiding interface.
- The environment (development, staging, production) and schema editing
  (open, locked) live in `config.php`, outside the database, and can never
  be changed from the panel or the API.
- Secrets (API keys, SMTP, license keys, agent tokens) never go into export
  packages unless the user opts in, and then the package is encrypted.
- Extension-facing APIs are Croon's own interfaces, never Symfony types, so
  a component upgrade does not break extensions.
- Every new runtime dependency must justify its weight: it ships in the ZIP
  to every installation.
- Tests grow with the code: new logic gets unit tests, every endpoint its
  success and error paths, every panel route and interaction an end-to-end
  test, and every bug fix a regression test.

## Validation

- While working, run only the tests that cover the change
  (`vendor/bin/pest <file>` or `--filter`, `pnpm vitest run <path>`,
  `pnpm exec playwright test --project <spec>` after `pnpm build`); run
  `composer check` and `pnpm check` once, when the change is done. They can
  run at the same time: they share no port, folder, or cache.
- `pnpm check` ends with Playwright, in 6 workers. Each spec file starts
  from a fresh installation and sets up its own content
  (`tests/e2e/test.ts`, `tests/e2e/setup.ts`): never rely on another spec.
  `E2E_WORKERS` changes the workers; `E2E_PORT` moves the ports (8100 on,
  ten per worker). When a change touches neither the panel nor the API it
  calls, run its other steps instead (`pnpm format:check`, `pnpm lint`,
  `pnpm test:unit`).
- Environment: PHP 8.3 CLI with pdo_sqlite, sqlite3, intl, gd or imagick,
  and zip; Composer 2; Node 24; pnpm 10.
