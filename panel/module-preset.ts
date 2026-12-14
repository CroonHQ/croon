import vue from '@vitejs/plugin-vue'
import { createHash } from 'node:crypto'
import { join } from 'node:path'
import { mergeConfig, type Plugin, type UserConfig } from 'vite'
import { bundledModules } from './bundled-modules.ts'
import {
  PANEL_EXPORTS,
  RICH_TEXT_PACKAGES,
  SHARED_GLOBAL,
  SHARED_PACKAGES,
} from './src/panel/modules/sharedNames.ts'

/** What a module's build starts from and where it writes. */
export interface ModuleOptions {
  /** The module's source entry, whose `register()` the panel calls. */
  entry: string
  /** The folder the built `main.js` and `main.css` go to, emptied first. */
  outDir: string
}

/**
 * What the preset builds against: the folder of the panel's Sass mixins
 * (`@croon/styles`), and the names each shared package exports, which the
 * module that stands for it re-exports.
 */
export interface PresetSources {
  styles: string
  exportedNames(id: string): Promise<readonly string[]>
}

/**
 * The Vite configuration that builds panel code for Croon Pro or an
 * extension: one ES module, `main.js`, whose `register()` the panel calls
 * with its registries, and its styles as `main.css`, which the module links
 * as it loads. Uploaded built under `pro/panel/` or
 * `extensions/<name>/panel/`, it needs no Node on the host.
 *
 * Vue, the router, the translations, `@croon/panel` (the panel's shared
 * components, composables, and API client), and the rich text editor are
 * never bundled: their imports read the panel's own copies, which it
 * shares on `globalThis` (see `src/panel/modules/shared.ts`). A module
 * that imports the rich text editor waits for the panel to load it.
 * Styles may use the panel's Sass mixins as `@croon/styles/<name>` (such
 * as `@use '@croon/styles/controls' as *`), which compile into the
 * module's own stylesheet.
 *
 * This is the preset as this checkout runs it, for Pro, which also lists
 * what the build compiles in for its bill of materials. Extension authors
 * get the same preset from the extension kit (`kit/`, see
 * https://croon.dev/docs/extensions › Panel code):
 *
 * ```ts
 * // vite.config.ts of an extension
 * import { croonModule } from '@croonhq/extension-kit'
 * export default croonModule({ entry: 'panel-src/main.ts', outDir: 'panel' })
 * ```
 */
export function croonModule(options: ModuleOptions): UserConfig {
  return mergeConfig(
    modulePreset(options, {
      styles: join(import.meta.dirname, 'src/styles'),
      exportedNames: installedNames,
    }),
    { plugins: [bundledModules()] },
  )
}

/** The preset itself, given what it builds against (`croonModule()` and the kit's). */
export function modulePreset(options: ModuleOptions, sources: PresetSources): UserConfig {
  return {
    plugins: [vue(), sharedImports(sources), linkedStyles()],
    resolve: {
      alias: { '@croon/styles': sources.styles },
    },
    build: {
      outDir: options.outDir,
      emptyOutDir: true,
      lib: {
        entry: options.entry,
        formats: ['es'],
        fileName: () => 'main.js',
        cssFileName: 'main',
      },
    },
  }
}

/**
 * Every package a module may import that the panel provides: those it
 * shares when it starts, and the rich text editor's.
 */
export const PROVIDED_PACKAGES: readonly string[] = [
  ...Object.keys(SHARED_PACKAGES),
  ...RICH_TEXT_PACKAGES,
]

const IDENTIFIER = /^[A-Za-z_$][\w$]*$/

/**
 * The names a shared package exports, for the module that stands for it:
 * `@croon/panel`'s from their list, the others' from the package as this
 * Croon checkout installs it, the version its panel ships. A name a later
 * Croon drops reads as `undefined` in a module built before.
 */
export async function installedNames(id: string): Promise<string[]> {
  if (id === '@croon/panel') return [...PANEL_EXPORTS]

  const names = Object.keys((await import(id)) as object)

  return names.filter((name) => name !== 'default' && IDENTIFIER.test(name))
}

const VIRTUAL = '\0croon-shared:'

function isShared(id: string): id is keyof typeof SHARED_PACKAGES {
  return Object.hasOwn(SHARED_PACKAGES, id)
}

function isRichText(id: string): boolean {
  return (RICH_TEXT_PACKAGES as readonly string[]).includes(id)
}

/**
 * Replaces each import of a shared package with a module that reads the
 * panel's copy: at once for those the panel loads when it starts, and
 * after the panel loads them for the rich text editor's.
 */
function sharedImports(sources: PresetSources): Plugin {
  return {
    name: 'croon-shared-imports',
    enforce: 'pre',
    resolveId(id) {
      return isShared(id) || isRichText(id) ? VIRTUAL + id : null
    },
    async load(id) {
      if (!id.startsWith(VIRTUAL)) return null

      const name = id.slice(VIRTUAL.length)
      const panel = `globalThis[${JSON.stringify(SHARED_GLOBAL)}]`
      const source = isShared(name)
        ? `${panel}.${SHARED_PACKAGES[name]}`
        : `(await ${panel}.richText())[${JSON.stringify(name)}]`

      return [
        `const __croonShared = ${source};`,
        ...(await sources.exportedNames(name)).map(
          (exported) => `export const ${exported} = __croonShared.${exported};`,
        ),
        'export default __croonShared.default ?? __croonShared;',
      ].join('\n')
    },
  }
}

/**
 * Makes `main.js` link `main.css` beside it, when the module has styles,
 * with a hash of the styles as its query (`main.css?v=<hash>`). Hosts serve
 * the file themselves, often cached for weeks, so its address changes
 * whenever its contents do, and never otherwise.
 */
function linkedStyles(): Plugin {
  return {
    name: 'croon-linked-styles',
    // After Vite writes the module's styles into the bundle.
    generateBundle: {
      order: 'post',
      handler(_, bundle) {
        const entry = bundle['main.js']
        const styles = bundle['main.css']

        if (styles?.type !== 'asset' || entry?.type !== 'chunk') return

        const hash = createHash('sha256').update(styles.source).digest('hex').slice(0, 16)

        entry.code =
          "{ const link = document.createElement('link'); link.rel = 'stylesheet';" +
          ` link.href = new URL('./main.css?v=${hash}', import.meta.url).href;` +
          ' document.head.append(link) }\n' +
          entry.code
      },
    },
  }
}
