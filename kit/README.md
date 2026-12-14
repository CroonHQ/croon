# Croon extension kit

Everything you need on your own computer to build the panel code of a
[Croon](https://croon.dev) extension:

- `croonModule()`, the Vite preset that builds your panel code the way the
  panel loads it;
- the types of `@croon/panel`, the panel's own building blocks: page frame and
  header, tables, search, filters, forms, every input, dialogs, notices, and
  the API client;
- the panel's Sass mixins (`@croon/styles/controls`, `field-settings`,
  `tables`);
- PHP stubs of Croon's extension contract, for your editor and PHPStan.

Extensions run on installations with Croon Pro. The server part of an
extension needs no build; this kit is only for its panel code.

## Install

Use the kit of the Croon version your installation runs, or an earlier one of
the same major version:

```bash
pnpm add -D @croonhq/extension-kit@<croon-version> vite sass-embedded vue vue-router vue-i18n typescript vue-tsc
```

Node 24 or later builds it. The installation itself never needs Node: you
upload what you build.

## Configure

`vite.config.ts`:

```ts
import { croonModule } from '@croonhq/extension-kit'

export default croonModule({ entry: 'panel-src/main.ts', outDir: 'panel' })
```

`tsconfig.json`:

```json
{
  "extends": "@croonhq/extension-kit/tsconfig.json",
  "include": ["panel-src/**/*.ts", "panel-src/**/*.vue"]
}
```

The kit's `tsconfig.json` points `@croon/panel` at its types. If you set
`paths` of your own, copy its entry into them.

## Write

Your entry exports `register()`, which the panel calls once as it starts:

```ts
import type { PanelRegistries } from '@croon/panel'
import OrdersScreen from './OrdersScreen.vue'

export function register(registries: PanelRegistries): void {
  registries.screens.add({
    route: { path: '/acme/orders', name: 'acme-orders', component: OrdersScreen },
  })
}
```

Build screens from the panel's own pieces (`PageColumn`, `PageHeader`,
`DataTable`, `SearchBox`, `FormGrid`, `FormField`, `TextInput`, `AppDialog`,
and the rest that `@croon/panel` exports). They style themselves, so your
extension looks and behaves like Croon and follows it when the panel changes;
style only your own layout, with the panel's CSS custom properties.

Vue, the router, the translations, `@croon/panel`, and the rich text editor
are the panel's own copies: the preset never bundles them.

## Build

```bash
pnpm vue-tsc --noEmit && pnpm vite build
```

Upload `panel/main.js` (and `main.css`, when you have styles) to the
extension's `extensions/<name>/panel/` folder on the installation.

## PHP stubs

`php/croon-contract.php` declares the interfaces, classes, and enums of the
extension contract. Add it to PHPStan's `stubFiles`, and to your editor's
include path, for types without a copy of Croon:

```neon
parameters:
    stubFiles:
        - node_modules/@croonhq/extension-kit/php/croon-contract.php
```

Never load it at run time: the installation has the real classes.

## Examples and guide

Two example extensions, each with a step-by-step article, are in
[croon.dev's documentation](https://croon.dev/docs): Hello World, as small as an
extension can be, and an icon set with a field type, a screen with a list and
a form, and a settings tab.

## Compatibility

Within a major version of Croon the contract only grows: what this kit types
keeps working with every later release of the same major version. A newer kit
may type something an older Croon lacks; your extension's `extension.json`
then says the Croon it needs in `requires`.

## License

The Croon Extension Kit License: see `LICENSE.md`.
