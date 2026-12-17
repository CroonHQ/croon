# Croon

A headless CMS you upload to any PHP hosting. Models are built visually and
saved as schema files you keep in Git, editors get a panel made for them,
and any frontend (Next.js, Astro, Nuxt, and others) reads the content through a
REST Content API. Croon installs by FTP and `/install`: no SSH, Composer,
Node, or Docker on the server.

[Website](https://croon.dev) · [Features](https://croon.dev/features) ·
[Download](https://croon.dev/download) ·
[Documentation](https://croon.dev/docs) · [Pricing](https://croon.dev/pricing) ·
[Changelog](https://croon.dev/changelog)

This repository is the source of Croon Community, which is free for any
number of projects. [Croon Pro](https://croon.dev/pro) adds a team with
roles, more field types, forms, list exports, and editorial AI, and plugs
into the [extension contract](https://croon.dev/docs/extensions). Both are under the
[Croon License](LICENSE.md), also published at
[croon.dev/license](https://croon.dev/license).

To use Croon, [download the ZIP](https://croon.dev/download): it ships with
its dependencies and the compiled panel, and updates itself from the panel.
The rest of this file is for working on the source.

- Questions and ideas: [Discussions](https://github.com/croonhq/croon/discussions).
- Bugs: [issues](https://github.com/croonhq/croon/issues); see
  [CONTRIBUTING.md](CONTRIBUTING.md).
- Vulnerabilities: never in an issue; see [SECURITY.md](SECURITY.md).

## Requirements

- Runtime: PHP 8.3 or later (8.6 recommended) with `pdo_sqlite` (or
  `pdo_mysql`), and `gd` or `imagick` for image sizes. No SSH, Composer,
  Node, or Docker needed on the server.
- Development: PHP 8.3, Composer 2, Node 24, pnpm 10.

## Setup

```bash
composer install
pnpm install
pnpm exec playwright install chromium
```

## Development

Run the PHP server and the panel dev server in two terminals:

```bash
composer serve   # API and built panel on http://127.0.0.1:8000
pnpm dev         # panel with hot reload on http://localhost:5173, proxying /api
```

The dev server mounts the panel at its root and the installer at
`/install.html`; the PHP server mounts the built apps at `/admin` and
`/install`.

The first visit to the PHP server opens the installer. Installing writes
`config.php` and `storage/database.sqlite` in the checkout, and uploads go to
`media/`; all are ignored by git, and deleting them starts over. The end-to-end tests use their own
temporary installations.

`pnpm build` compiles the panel and the installer into `assets/panel/`.

`composer license-service` serves a license service for development on
`http://127.0.0.1:8300` (`bin/dev-license-service.php`): it accepts any
key except those starting with `REFUSED`, and serves the releases in the
folder `CROON_RELEASES` names. Point an installation at it with
`updates.licenses` in its `config.php`, and trust the key those releases
are signed with in `updates.keys`.

## Checks

| Command           | What it runs                                                            |
| ----------------- | ----------------------------------------------------------------------- |
| `composer format` | Formats PHP with Pint                                                   |
| `composer check`  | Pint (check only), PHPStan at max level, Pest; each in parallel         |
| `pnpm format`     | Formats the panel and config files with Prettier                        |
| `pnpm check`      | Prettier (check only), ESLint, Vitest, type check and build, Playwright |

While working on a change, run only the tests it touches, and leave the full
checks for the end:

```bash
vendor/bin/pest tests/Feature/UsersTest.php
vendor/bin/pest --filter="signs in"
pnpm vitest run panel/src/panel/project
pnpm test:kit                                  # the extension kit, when it changes
pnpm exec playwright test --project settings   # after pnpm build
```

`composer check` and `pnpm check` can run at the same time, in two
terminals: they use no common port, folder, or cache. `composer check`
alone takes under a minute and `pnpm check` about 3.5 minutes.

The tests use SQLite. What only MySQL shows (`tests/Feature/MysqlTest.php`) is
skipped unless `CROON_TEST_MYSQL` names an empty database to use and throw
away; run it when a change touches how records are written at the same time, or
backups:

```bash
CROON_TEST_MYSQL=mysql://user:password@127.0.0.1:3306/croon_test vendor/bin/pest tests/Feature/MysqlTest.php
```

The end-to-end tests (`tests/e2e/`) run in 6 Playwright workers. Each worker
serves its own temporary installation with PHP's built-in server, on ten
ports of its own from 8100, and each spec file starts from a freshly
installed Croon (`tests/e2e/test.ts`), setting up the content it needs
through the admin API (`tests/e2e/setup.ts`). `E2E_WORKERS` sets the
number of workers (`E2E_WORKERS=1` runs one spec at a time), and `E2E_PORT` the first port.

Tests hash passwords at bcrypt's lowest cost (`TEST_PASSWORD_COST` in
`tests/Pest.php`); installations use PHP's default.

## Packaging

```bash
bin/package           # builds dist/croon-<version>.zip and dist/install.php from HEAD
bin/package v0.2.0    # or from any commit or tag
bin/package --sign <secret-key-file> v0.2.0   # also signs the release and writes its bill of materials beside it
```

The script builds from a commit, never from uncommitted changes, and fails if
the package does not boot.

## Extension kit

```bash
pnpm kit              # builds the extension kit into dist/kit
pnpm kit --examples   # and zips the example extensions into dist/kit-examples
```

Extensions build their panel code with it: see
[Extensions › Panel code](https://croon.dev/docs/extensions).

## Documentation

Installing, modelling content, the APIs, and extensions:
[croon.dev/docs](https://croon.dev/docs).
