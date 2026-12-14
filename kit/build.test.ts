import { execFileSync } from 'node:child_process'
import {
  cpSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  symlinkSync,
} from 'node:fs'
import { join, resolve } from 'node:path'
import ts from 'typescript'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'
import { PROVIDED_PACKAGES } from '../panel/module-preset'
import { PANEL_EXPORTS } from '../panel/src/panel/modules/sharedNames'
import { buildExample, buildKit, croonVersion, EXAMPLES } from './build'

const root = resolve(import.meta.dirname, '..')
// Inside the checkout, so what the kit and the examples import resolves from it.
const temporary = join(root, 'node_modules/.tmp')
mkdirSync(temporary, { recursive: true })
const work = mkdtempSync(join(temporary, 'croon-kit-test-'))
const kit = join(work, 'kit')

beforeAll(async () => {
  await buildKit(kit)
}, 60_000)

afterAll(() => {
  rmSync(work, { recursive: true, force: true })
})

/** The names a declaration file exports as values, as TypeScript reads it. */
function exportedValues(file: string): string[] {
  const program = ts.createProgram([file], { skipLibCheck: true, types: [] })
  const checker = program.getTypeChecker()
  const source = program.getSourceFile(file)
  const module = source && checker.getSymbolAtLocation(source)

  if (module === undefined) throw new Error(`${file} is not a module.`)

  return checker
    .getExportsOfModule(module)
    .filter((symbol) => {
      const target = symbol.flags & ts.SymbolFlags.Alias ? checker.getAliasedSymbol(symbol) : symbol

      return (target.flags & ts.SymbolFlags.Value) !== 0
    })
    .map((symbol) => symbol.name)
    .sort()
}

describe('the extension kit', () => {
  it('types exactly what the panel shares as @croon/panel', () => {
    expect(exportedValues(join(kit, 'panel.d.ts'))).toEqual([...PANEL_EXPORTS].sort())
  })

  it('names what the panel provides, so a build needs no Croon checkout', () => {
    const names = JSON.parse(readFileSync(join(kit, 'shared-exports.json'), 'utf8')) as Record<
      string,
      string[]
    >

    expect(Object.keys(names).sort()).toEqual([...PROVIDED_PACKAGES].sort())
    expect(names.vue).toContain('ref')
    expect(names['@croon/panel']).toEqual([...PANEL_EXPORTS])
  })

  it('takes Croon’s version and the versions the panel builds with', () => {
    const manifest = JSON.parse(readFileSync(join(kit, 'package.json'), 'utf8')) as {
      version: string
      dependencies: Record<string, string>
      peerDependencies: Record<string, string>
    }
    const own = JSON.parse(readFileSync(join(root, 'package.json'), 'utf8')) as {
      dependencies: Record<string, string>
      devDependencies: Record<string, string>
    }

    expect(manifest.version).toBe(croonVersion())
    expect(manifest.peerDependencies.vite).toBe(own.devDependencies.vite)
    expect(manifest.peerDependencies.vue).toBe(own.dependencies.vue)
  })

  it('ships PHP stubs of the extension contract', () => {
    const stubs = join(kit, 'php/croon-contract.php')

    expect(execFileSync('php', ['-l', stubs], { encoding: 'utf8' })).toContain('No syntax errors')
    expect(readFileSync(stubs, 'utf8')).toContain('interface Extension')
  })

  it('packs an example for this Croon’s contract and kit', async () => {
    const example = await buildExample(kit, 'hello')

    try {
      const extension = JSON.parse(readFileSync(join(example, 'extension.json'), 'utf8')) as {
        contract: number
      }
      const manifest = JSON.parse(readFileSync(join(example, 'package.json'), 'utf8')) as {
        devDependencies: Record<string, string>
      }

      expect(extension.contract).toBe(Number(croonVersion().split('.')[0]))
      expect(manifest.devDependencies['@croonhq/extension-kit']).toBe(`^${croonVersion()}`)
      expect(readFileSync(join(example, 'panel/main.js'), 'utf8')).toContain('hello.say')
    } finally {
      rmSync(join(example, '..'), { recursive: true, force: true })
    }
  }, 60_000)

  it.each(EXAMPLES)(
    'typechecks the %s example as its author would, against the kit alone',
    (name) => {
      const author = join(work, name)
      cpSync(join(root, 'kit/examples', name), author, { recursive: true })
      mkdirSync(join(author, 'node_modules/@croonhq'), { recursive: true })
      symlinkSync(kit, join(author, 'node_modules/@croonhq/extension-kit'), 'dir')

      // The packages an author installs beside the kit, at the panel's versions.
      for (const name of ['vue', 'vue-router', 'vue-i18n', '@lucide/vue']) {
        mkdirSync(join(author, 'node_modules', name, '..'), { recursive: true })
        symlinkSync(
          realpathSync(join(root, 'node_modules', name)),
          join(author, 'node_modules', name),
          'dir',
        )
      }

      expect(() =>
        execFileSync(join(root, 'node_modules/.bin/vue-tsc'), ['--noEmit', '-p', 'tsconfig.json'], {
          cwd: author,
          encoding: 'utf8',
        }),
      ).not.toThrow()
    },
    60_000,
  )
})
