import type { PanelRegistries } from '../registries'
import { markRegistries } from '../registry'

/**
 * Built panel code of Pro or of an extension: what its entry file exports.
 * `register()` adds to the panel's registries as the core does (`core.ts`).
 */
export interface PanelModule {
  register(registries: PanelRegistries): void | Promise<void>
}

/** A module that could not load, and why, for the panel to say (Settings › Updates). */
export interface ModuleFailure {
  url: string
  reason: string
}

function isPanelModule(value: unknown): value is PanelModule {
  return (
    typeof value === 'object' &&
    value !== null &&
    typeof (value as Partial<PanelModule>).register === 'function'
  )
}

/**
 * Imports the modules the server lists (`croon-modules`), in order, and
 * lets each register; the panel starts once they all have. A module that
 * does not load or whose `register()` fails is left out and reported, so
 * the panel still works without it, and what it registered before failing
 * goes with it (but its interface strings, which nothing then shows).
 * `load` imports a module, the browser's `import()` by default.
 */
export async function loadModules(
  urls: readonly string[],
  registries: PanelRegistries,
  load: (url: string) => Promise<unknown> = (url) => import(/* @vite-ignore */ url),
): Promise<ModuleFailure[]> {
  const failures: ModuleFailure[] = []

  for (const url of urls) {
    const revert = markRegistries(registries)

    try {
      const module = await load(url)

      if (!isPanelModule(module)) {
        throw new Error('It exports no register() function.')
      }

      await module.register(registries)
    } catch (error) {
      revert()
      const reason = error instanceof Error ? error.message : String(error)
      console.error(`Croon could not load the panel module ${url}: ${reason}`)
      failures.push({ url, reason })
    }
  }

  return failures
}
