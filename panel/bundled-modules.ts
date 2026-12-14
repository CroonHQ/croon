import { writeFileSync } from 'node:fs'
import type { Plugin } from 'vite'

/** The variable that names the file the list is written to. */
const TARGET = 'CROON_BUNDLED_MODULES'

/** Stylesheets: they render no code into a chunk, but into its CSS file. */
const STYLESHEET = /\.(css|scss|sass)$/

/** What the list reads of a build's output: each chunk's modules. */
export type BuiltOutput = Record<
  string,
  { type: 'asset' } | { type: 'chunk'; modules: Record<string, { renderedLength: number }> }
>

/**
 * The paths of the modules from `node_modules` that a build's output
 * contains, sorted: those whose code a chunk renders, and the stylesheets
 * the chunks import, whose rules go into their CSS files. Modules the
 * build left out entirely (tree-shaken) are not among them.
 */
export function bundledModulePaths(output: BuiltOutput): string[] {
  const modules = new Set<string>()

  for (const file of Object.values(output)) {
    if (file.type !== 'chunk') continue

    for (const [id, module] of Object.entries(file.modules)) {
      // Virtual modules start with \0, and a query picks a part of a file.
      const path = id.replace(/^\0/, '').split('?')[0] ?? ''

      if (path.includes('/node_modules/') && (module.renderedLength > 0 || STYLESHEET.test(path))) {
        modules.add(path)
      }
    }
  }

  return [...modules].sort()
}

/**
 * Lists the modules from `node_modules` that a build compiles in, for the
 * software bill of materials of a release (`bin/write-sbom`): when the
 * environment variable `CROON_BUNDLED_MODULES` names a file, a build
 * writes there, as a JSON array, the paths `bundledModulePaths()` finds,
 * and the bill of materials reads each one's package from them. Otherwise
 * it does nothing, so it costs nothing in development or in an
 * extension's build.
 */
export function bundledModules(): Plugin {
  return {
    name: 'croon-bundled-modules',
    apply: 'build',
    generateBundle(_, bundle) {
      const target = process.env[TARGET]

      if (!target) return

      writeFileSync(
        target,
        JSON.stringify(bundledModulePaths(bundle as BuiltOutput), null, 2) + '\n',
      )
    },
  }
}
