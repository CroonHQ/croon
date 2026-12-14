/**
 * Builds the extension kit, the npm package `@croonhq/extension-kit` (see
 * https://croon.dev/docs/extensions › Panel code), from this checkout: the module preset with the
 * names the panel's packages export written in, the types of
 * `@croon/panel` in one declaration file with a `tsconfig.json` that points
 * the name at it, the panel's Sass mixins that modules may use, PHP stubs
 * of the extension contract, the license, and the readme. Its version is Croon's. With `--examples`, it also builds
 * each example extension with the kit and zips it, built, for croon.dev.
 *
 * Usage: node kit/build.ts [--examples] [<outDir>]  (default dist/kit)
 */
import { execFileSync } from 'node:child_process'
import {
  copyFileSync,
  cpSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'
import { build as bundle } from 'rolldown'
import { dts } from 'rolldown-plugin-dts'
import { build as viteBuild, type UserConfig } from 'vite'
import { installedNames, PROVIDED_PACKAGES, type ModuleOptions } from '../panel/module-preset.ts'
import { SHARED_STYLES } from '../panel/src/panel/modules/sharedNames.ts'

const root = resolve(import.meta.dirname, '..')

/** The example extensions, in `kit/examples/`. */
export const EXAMPLES = ['hello', 'icons'] as const

/** Croon's version, which the kit takes. */
export function croonVersion(): string {
  const source = readFileSync(join(root, 'src/Application.php'), 'utf8')
  const version = /const string VERSION = '([^']+)'/.exec(source)?.[1]

  if (version === undefined) throw new Error('Croon’s version is not in src/Application.php.')

  return version
}

/** Builds the kit into `outDir`, emptied first. */
export async function buildKit(outDir: string): Promise<void> {
  rmSync(outDir, { recursive: true, force: true })
  mkdirSync(join(outDir, 'styles'), { recursive: true })
  mkdirSync(join(outDir, 'php'), { recursive: true })

  const names = Object.fromEntries(
    await Promise.all(PROVIDED_PACKAGES.map(async (id) => [id, await installedNames(id)])),
  )
  writeFileSync(join(outDir, 'shared-exports.json'), JSON.stringify(names, null, 2) + '\n')

  await bundle({
    input: { index: join(root, 'kit/src/index.ts') },
    platform: 'node',
    plugins: [dts({ tsconfig: join(root, 'tsconfig.node.json') })],
    external: isPackage,
    output: { dir: outDir, format: 'es' },
    logLevel: 'warn',
  })
  await bundle({
    input: { panel: join(root, 'panel/src/panel/modules/croonPanel.ts') },
    plugins: [
      dts({ tsc: { vue: true }, tsconfig: join(root, 'tsconfig.app.json'), dtsOnly: true }),
    ],
    external: isPackage,
    output: { dir: outDir, format: 'es' },
    logLevel: 'warn',
  })

  for (const name of SHARED_STYLES) {
    copyFileSync(join(root, `panel/src/styles/_${name}.scss`), join(outDir, `styles/_${name}.scss`))
  }

  for (const file of ['LICENSE.md', 'README.md']) {
    copyFileSync(join(root, 'kit', file), join(outDir, file))
  }

  copyFileSync(join(root, 'kit/tsconfig.extension.json'), join(outDir, 'tsconfig.json'))

  execFileSync('php', [
    join(root, 'bin/write-extension-stubs'),
    join(outDir, 'php/croon-contract.php'),
  ])
  writeFileSync(join(outDir, 'package.json'), JSON.stringify(manifest(), null, 2) + '\n')
}

/**
 * The kit's `package.json`: `kit/package.json` with Croon's version, the
 * build tools the preset runs on at the versions the panel builds with
 * (Vite and Sass as peers, so the author runs Vite and it finds Sass), and the libraries whose
 * types modules read, at the versions the panel ships.
 */
function manifest(): object {
  const own = readJson(join(root, 'package.json'))
  const template = readJson(join(root, 'kit/package.json'))
  const pick = (from: Record<string, string>, names: readonly string[]): Record<string, string> =>
    Object.fromEntries(names.map((name) => [name, from[name] ?? missing(name)]))

  return {
    ...template,
    version: croonVersion(),
    dependencies: pick(own.devDependencies, ['@vitejs/plugin-vue', '@vue/tsconfig']),
    // Vite is the author's own, so its command is theirs to run (`vite build`),
    // and Sass beside it, where Vite looks for it.
    peerDependencies: {
      ...pick(own.devDependencies, ['sass-embedded', 'vite']),
      ...pick(own.dependencies, ['vue', 'vue-i18n', 'vue-router']),
    },
  }
}

/**
 * Builds each example's panel code with the kit in `kitDir` and zips the
 * example, built, into `outDir/croon-extension-<name>.zip`, with the kit's
 * version in its `package.json`.
 */
export async function packExamples(kitDir: string, outDir: string): Promise<void> {
  mkdirSync(outDir, { recursive: true })

  for (const name of EXAMPLES) {
    const example = await buildExample(kitDir, name)
    const archive = join(resolve(outDir), `croon-extension-${name}.zip`)
    rmSync(archive, { force: true })
    execFileSync('zip', ['-qrX', archive, name], { cwd: dirname(example) })
    rmSync(dirname(example), { recursive: true, force: true })
  }
}

/**
 * Copies the example `name` into a new folder of the checkout (so it
 * resolves Vue and the build tools from it), installs the kit in `kitDir`
 * there as an author installs it, names this Croon's contract in its
 * `extension.json` and the kit's version in its `package.json`, and builds
 * its panel code into its `panel/`, as an author does. It answers the example's folder, built and
 * without `node_modules/`; the caller removes the folder above it.
 */
export async function buildExample(
  kitDir: string,
  name: (typeof EXAMPLES)[number],
): Promise<string> {
  const { croonModule } = (await import(pathToFileURL(join(kitDir, 'index.js')).href)) as {
    croonModule: (options: ModuleOptions) => UserConfig
  }
  mkdirSync(join(root, 'node_modules/.tmp'), { recursive: true })
  const example = join(mkdtempSync(join(root, 'node_modules/.tmp/croon-example-')), name)
  cpSync(join(root, 'kit/examples', name), example, {
    recursive: true,
    filter: (path) => !/\/(node_modules|panel)$/.test(path),
  })

  const config = readJson(join(example, 'package.json'))
  config.devDependencies['@croonhq/extension-kit'] = `^${croonVersion()}`
  writeFileSync(join(example, 'package.json'), JSON.stringify(config, null, 2) + '\n')

  // The contract the example is for is this Croon's: its major version (`Contract::of()`).
  const manifestPath = join(example, 'extension.json')
  const extension = JSON.parse(readFileSync(manifestPath, 'utf8')) as Record<string, unknown>
  extension.contract = Number(croonVersion().split('.')[0])
  writeFileSync(manifestPath, JSON.stringify(extension, null, 2) + '\n')

  mkdirSync(join(example, 'node_modules/@croonhq'), { recursive: true })
  symlinkSync(resolve(kitDir), join(example, 'node_modules/@croonhq/extension-kit'), 'dir')

  try {
    await viteBuild({
      ...croonModule({ entry: join(example, 'panel-src/main.ts'), outDir: join(example, 'panel') }),
      root: example,
      configFile: false,
      logLevel: 'warn',
    })
  } catch (error) {
    rmSync(dirname(example), { recursive: true, force: true })
    throw error
  }

  rmSync(join(example, 'node_modules'), { recursive: true })

  return example
}

function isPackage(id: string, importer: string | undefined): boolean {
  return importer !== undefined && /^[@a-z]/.test(id)
}

/** What the build reads and writes of a `package.json`. */
interface PackageJson {
  dependencies: Record<string, string>
  devDependencies: Record<string, string>
  [key: string]: unknown
}

function readJson(path: string): PackageJson {
  return { dependencies: {}, devDependencies: {}, ...JSON.parse(readFileSync(path, 'utf8')) }
}

function missing(name: string): never {
  throw new Error(`${name} is not among the panel’s packages.`)
}

if (import.meta.main) {
  const args = process.argv.slice(2)
  const examples = args.includes('--examples')
  const outDir = resolve(args.find((arg) => arg !== '--examples') ?? join(root, 'dist/kit'))

  await buildKit(outDir)
  console.log(`Built the extension kit ${croonVersion()} in ${outDir}`)

  if (examples) {
    await packExamples(outDir, join(outDir, '..', 'kit-examples'))
    console.log(
      `Zipped the example extensions: ${readdirSync(join(outDir, '..', 'kit-examples')).join(', ')}`,
    )
  }
}
