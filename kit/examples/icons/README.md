# Icon set: a complete Croon extension

An extension that keeps the site's own icon set: a table of its own, a
field type whose value is one of the icons, a screen with a list and a
form, and a settings tab. It builds on [Hello World](../hello/README.md);
read that first.

## 1. What it adds

| Part         | Where                                                                                                   |
| ------------ | ------------------------------------------------------------------------------------------------------- |
| A table      | `CreateIconsTable`, a migration                                                                         |
| Operations   | `icons.list`, `icons.save`, `icons.delete`, `icons.settings.get`, `icons.settings.update`               |
| A field type | `IconType`, `icons.icon`, with its editor `IconPicker`                                                  |
| A screen     | `IconsScreen`: the list (`IconList`), the form (`IconDialog`), and the settings tab (`IconSettingsTab`) |

`IconsExtension::register()` adds the server parts, and
`panel-src/main.ts` the panel's.

## 2. A table of its own

A migration's ID starts with the extension's name and a dot
(`icons.2026_12_09_000001_create_icons`), so it never collides with
another's; Croon runs it once, after its own. Its tables start with the
name too (`icons_icons`), and `Connection::table()` adds the installation's
prefix. `Icons` reads and writes the table; the operations use it.

## 3. Operations that check their input

`SaveIcon::parse()` checks every field of its input and reports all the
problems at once (`ValidationFailed`), each next to its field in the
form. Its SVG check, `Svg::problem()`, parses the markup as XML and reads
it against an allow-list: one `<svg>` element holding only drawing,
grouping, and gradient elements, with their geometry and presentation
attributes, and no value that points outside the icon. Anything else,
scripts, event handlers, links, images, and styles included, is refused,
so sites can set an icon inline. `IconType` runs the same check on a
field's value, since an editor or an agent may write one without the
set's form. The panel itself shows icons as images, never inline.

`DeleteIcon` answers `ResourceNotFound` for an icon that does not exist,
which the panel shows as a 404. Settings are kept with
`services()->settings('icons')`, under the extension's own key.

## 4. A field type

`IconType` implements `FieldType`. Its value is the icon's name and its
markup, `{ name, svg }`, so the Content API serves sites what they draw,
and changing the set later never changes a published page. Its index is
the name, so records can be filtered and sorted by it, and
`siteDeclarations()` gives sites a TypeScript type for it.

In the panel, `fieldTypes.add()` describes the same type,
`fieldVariants.add()` puts it in the type picker beside the media fields,
and `fieldEditors.add()` names its editor. `IconPicker` takes
`FieldEditorProps`, the props every field editor gets, and a `v-model`
for the value.

## 5. A screen with tabs, a list, and a form

`IconsScreen` uses `AppTabs` with `useRouteTab()`, so each tab has its own
address (`?tab=settings`). The list is a `DataTable` with a `SearchBox`
and an `EmptyState`; the form is an `AppDialog` with `FormGrid`,
`FormField`, `TextInput`, and `FileInput`, and `useFormErrors()` puts each
error the server reports next to its field. Deleting asks first, with
`ConfirmDialog`. The settings tab warns before leaving with unsaved
changes (`useLeaveGuard()`).

Its own styles only lay out what it adds (the icon previews, the list's
icon column, the picker beside its preview): the panel's pieces style
themselves.

### A tab in one of Croon's screens instead

An icon set is the site's content, so it has a screen of its own. An
extension that connects Croon with a service (a chat, a CRM) fits better
as a tab of a screen Croon already has, beside the tabs that are there:

```ts
registries.tabs.add({
  screen: 'integrations',
  value: 'acme-slack',
  permission: 'project.manage',
  label: 'acme.tabs.slack',
  component: SlackTab,
})
```

The screens that take tabs are Settings › Integrations (`integrations`),
General (`project`), Updates (`updates`), and Team (`team`). The tab gets
its own address (`?tab=acme-slack`), only people with `permission` see it,
and its `value` starts with the extension's name, as everything the
extension adds does. Its component is a screen's content without the
page frame: the screen already draws its title and tabs.

## 6. Build and install

```bash
pnpm install
pnpm build
```

Upload the folder to the installation's `extensions/icons/` without
`node_modules/`. The first request after that runs its migration.

## License

MIT No Attribution (`LICENSE`): copy it, change it, and ship what you make
under any license you choose.
