import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import type { UserConfig } from 'vite'
import { modulePreset, type ModuleOptions } from '../../panel/module-preset.ts'

/**
 * The names each package the panel provides exports, as the Croon release
 * this kit was built from ships them (`shared-exports.json`, written by
 * the kit's build), so an author's build needs no Croon checkout.
 */
const sharedExports = JSON.parse(
  readFileSync(new URL('./shared-exports.json', import.meta.url), 'utf8'),
) as Record<string, readonly string[]>

/**
 * The Vite configuration that builds an extension's panel code: one ES
 * module, `main.js`, whose `register()` the panel calls with its
 * registries, and its styles as `main.css`, which it links as it loads.
 * Vue, the router, the translations, `@croon/panel`, and the rich text
 * editor are never bundled: they are the panel's own copies. Styles may
 * use the panel's Sass mixins as `@croon/styles/<name>`.
 *
 * ```ts
 * // vite.config.ts
 * import { croonModule } from '@croonhq/extension-kit'
 *
 * export default croonModule({ entry: 'panel-src/main.ts', outDir: 'panel' })
 * ```
 */
export function croonModule(options: ModuleOptions): UserConfig {
  return modulePreset(options, {
    styles: fileURLToPath(new URL('./styles', import.meta.url)),
    exportedNames: async (id) => sharedExports[id] ?? [],
  })
}

export type { ModuleOptions }
