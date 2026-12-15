# Changelog

Every release of Croon, newest first. Each one is also on
[croon.dev/changelog](https://croon.dev/changelog). Versions follow
[Semantic Versioning](https://semver.org): a major version may change what
sites and extensions rely on, a minor version adds features, and a patch
version fixes bugs.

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
