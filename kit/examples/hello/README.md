# Hello World: your first Croon extension

The smallest extension there is: one operation of the admin API,
`hello.say`, and a screen in the panel that calls it and shows its answer.
It needs Croon Pro, which loads extensions, and Node 24 or later on your own
computer to build the panel code.

## 1. The layout

```
hello/
├── extension.json        what Pro reads first
├── src/                  the server part, PHP
│   ├── HelloExtension.php
│   └── SayHello.php
├── panel-src/            the panel part, before it is built
│   ├── main.ts
│   ├── HelloScreen.vue
│   └── messages.ts
├── package.json, tsconfig.json, vite.config.ts
└── panel/main.js         the panel part, built: what the installation loads
```

The folder's name is the extension's name. Everything the extension adds
starts with it: its operation is `hello.say`, its translations live under
`hello`, and its panel code is in `extensions/hello/panel/`.

## 2. The manifest

`extension.json` names the extension, its version, the major version of
the extension contract it was written for (`contract`), and its entry
class. Pro loads only an extension whose contract matches Croon's.

## 3. The server part

`HelloExtension` implements `Croon\Extension\Extension`. Its `register()`
adds what the extension brings: the operation, and the panel module.

`SayHello` implements `Croon\Operations\Operation`. An operation is how
anything reaches Croon, from the panel and from agents alike: it has a
name, the permission it needs (`ManageProject`), whether it changes data,
a description of its input, a `parse()` that checks the input, and an
`execute()` that answers. This one takes no input and answers who called
and when.

The server part needs no build: Pro reads the PHP as it is.

## 4. The panel part

`panel-src/main.ts` exports `register()`, which the panel calls once as
it starts. It adds a screen at `/admin/hello`, listed under Settings, that
only users who can manage the project see, and the screen's strings in
each of the panel's languages.

`HelloScreen.vue` is built only from the panel's own pieces, imported from
`@croon/panel`: `PageColumn`, `PageHeader`, `AppButton`, `AppNotice`, and
the API client, `operation()`. It looks like the rest of Croon without a
line of styles.

## 5. Build

```bash
pnpm install
pnpm build
```

`pnpm build` checks the types with `vue-tsc` and builds
`panel/main.js` with the preset of `@croonhq/extension-kit`. Vue, the
router, the translations, and `@croon/panel` are the panel's own copies
and are not bundled, so the file stays small.

## 6. Install

Upload the folder to the installation's `extensions/hello/`, without
`node_modules/` (`panel-src/` and the build files may stay or go), and
reload the panel: Settings lists Hello. Settings › Updates lists the
extensions Pro loaded, and the reason for any it did not.

## License

MIT No Attribution (`LICENSE`): copy it, change it, and ship what you make
under any license you choose.
