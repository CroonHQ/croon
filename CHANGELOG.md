# Changelog

Every release of Croon, newest first. Each one is also on
[croon.dev/changelog](https://croon.dev/changelog). Versions follow
[Semantic Versioning](https://semver.org): a major version may change what
sites and extensions rely on, a minor version adds features, and a patch
version fixes bugs.

## 1.4.1 — 2027-01-01

The query builder of a model's API tab is easier to read.

- The query sits above its code, both as wide as the page, with each part
  in its own cell. Its options drop down from the cell and move nothing
  else.
- Sort by says how to sort by several fields: add them to `sort` in the
  code, separated by commas.

## 1.4.0 — 2027-01-01

Images with a blurred placeholder while they load, and a query builder in
every model's API tab.

- The Content API and the Sync API add a placeholder to each image with
  `placeholders=true`: a tiny version, about 300 bytes, that a site shows
  while the image loads. Images already uploaded get theirs a few at a
  time after the update.
- The API tab of a model builds the request you need (language, fields,
  filters, order, limit, relations, and image placeholders), writes its
  code in ten formats, and runs it with Try it.

## 1.3.1 — 2026-12-30

Record lists stay as you left them.

- Going back from a record to its list keeps the filters and sort it had.

## 1.3.0 — 2026-12-19

Security fixes found in a review of Croon, of moderate severity. None is
known to have been used against a site. Update when you can.

- Sign-ins, password resets, and recovery count each attempt before
  checking it, so attempts sent at once share one limit. An IPv6 network
  counts as one address, and failed sign-ins for one email are limited
  from any address.
- Changing your own password or email limits wrong guesses of the current
  password like sign-ins.
- Choosing a password again from a reset link or recovery also
  disconnects that person's agents, not only their sessions.
- One address registers a limited number of agent clients in an hour.
- The SMTP password is kept for the server it was entered for: change the
  server, port, encryption, or username and Settings › Email asks for it
  again. A backup restored over other mail settings does the same.
- A webhook whose address changes asks for its headers again, or to
  replace them with none.
- Importing a package writes only schema files that a server cannot run.
- A request to a public endpoint can remove only the files it uploaded.
- PHP warnings no longer reach the answers of the API.
- Extensions: public endpoints count and check an attempt in one call
  (`attempt()` on the throttle) and read the sender's network
  (`clientNetwork()` on the request).
- Symfony's components are updated to 7.4.27.

## 1.2.2 — 2026-12-17

Croon runs on PHP 8.6 without notices.

- PHP 8.6 deprecates class constants named `namespace`. The two Croon had
  are renamed, so a host that shows PHP's notices no longer prints one
  into the panel or the API's responses.

## 1.2.1 — 2026-12-16

The panel updates a project kept in Git, so a local installation can bring
a new version to a deployment.

- An installation whose folder is a Git repository updates from the panel
  like any other, and the panel reminds to commit the changed files and
  deploy. Only a development copy of Croon (its source, or code folders
  linked from elsewhere) is still left alone.
- Where a deployment carries the code, the panel says to update from the
  local installation's panel, commit, and deploy. A server whose code is a
  Git checkout updated with `git pull` sets `updates.mode` to `deployment`
  in `config.php`, so its panel does not change files the next pull brings.

## 1.2.0 — 2026-12-16

Deploying a project from git, end to end, and a clearer Schema › Changes.

- `updates.mode` in `config.php`: set to `deployment` where a deployment
  copies the code, and the panel announces new releases but never
  installs one that the next deployment would undo.
- The installer finds a project already in `schema/`: it skips the
  starting point, says how many models and records of initial data the
  files hold, and leaves applying them to Schema › Changes. With a package
  beside them, it asks for one of the two to go.
- Schema › Changes shows each change with what it does, the field it is
  about, and the type before and after, tagged safe, changes content,
  migrates content, or blocks applying. A change that blocks applying
  lists the steps to make it again, for development or for a deployed
  installation.
- The history says in one sentence what each apply did, and what each
  migration did to the records: kept, rewritten, emptied, or deleted.
- `schema.apply` with invalid schema files answers `files_invalid` with
  each error and its line, whatever hash it is sent.
- The documentation shows a tested `post-receive` hook that deploys
  Croon with a push and applies the schema changes with a backup.

## 1.1.0 — 2026-12-15

Fields of blocks now change type like any other field.

- Fields of blocks change type like those of any model, in every record
  that holds the block, at any depth.
- Other installations of a project convert them too when they apply the
  schema changes.
- While a field of a block converts, the records that hold the block say so
  and can be saved again once it ends.

## 1.0.0 — 2026-12-14

The first stable release of Croon: Community, free for any number of
projects, and Pro, licensed per project.

- A visual model builder, with collections, singletons, and blocks, and
  fields that change type without losing content.
- Content in several languages, field by field, with history and restore,
  scheduled publishing, and draft previews.
- A REST Content API with TypeScript types, and a complete admin API and MCP
  server for agents.
- Uploaded by FTP to PHP 8.3 hosting, installed at `/install`, and updated
  from the panel with signed releases.
- Croon Pro: a team with roles, structured text, tables, video, code,
  conditional and AI fields, forms, list exports, and editorial AI with your
  own key.
- Community and Pro under the [Croon License 1.0](LICENSE.md).
