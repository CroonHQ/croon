import { createHash } from 'node:crypto'
import { mkdirSync, mkdtempSync, readFileSync, rmSync } from 'node:fs'
import { join } from 'node:path'
import { build } from 'vite'
import { afterAll, describe, expect, it } from 'vitest'
import { createApp, h } from 'vue'
import { i18n } from '../../shared/i18n'
import { croonModule } from '../../../module-preset'
import { fieldEditorFor, registries, type PanelRegistries } from '../registries'
import { loadModules } from './loadModules'
import { exposeShared } from './shared'

// Inside the project, where the test runner may import the built module from.
const temporary = join(import.meta.dirname, '../../../../node_modules/.tmp')
mkdirSync(temporary, { recursive: true })
const outDir = mkdtempSync(join(temporary, 'croon-module-'))

afterAll(() => {
  rmSync(outDir, { recursive: true, force: true })
})

describe('a module built with the preset', () => {
  it('loads on the panel’s shared Vue, registers, and links its styles', async () => {
    await build({
      ...croonModule({ entry: join(import.meta.dirname, 'fixtures/greeting/main.ts'), outDir }),
      configFile: false,
      logLevel: 'silent',
    })
    const code = readFileSync(join(outDir, 'main.js'), 'utf8')

    // Vue and the panel's components are read from the panel, not bundled.
    expect(code).toContain('__croonPanel')
    expect(code).not.toContain('Vue warn')
    // The bound grows with `PANEL_EXPORTS`: the preset reads each name the module may import.
    expect(code.length).toBeLessThan(8_000)
    // The panel's Sass mixins compile into the module's own styles.
    expect(readFileSync(join(outDir, 'main.css'), 'utf8')).toContain('var(--color-input)')
    // Its styles are linked with a hash of them, so changed styles get a new address.
    const styles = readFileSync(join(outDir, 'main.css'))
    const hash = createHash('sha256').update(styles).digest('hex').slice(0, 16)
    expect(code).toContain(`./main.css?v=${hash}`)

    exposeShared()
    const failures = await loadModules([join(outDir, 'main.js')], registries)
    const editor = fieldEditorFor({
      type: 'acme.greeting',
      presentation: { help: '', placeholder: '', editor: '', width: 100 },
    })
    const element = document.createElement('div')

    if (!editor) throw new Error('The module registered no editor.')

    createApp({ render: () => h(editor.component, { field: { label: 'Ada' } }) })
      .use(i18n)
      .mount(element)

    expect(failures).toEqual([])
    expect(element.textContent).toBe('Hello, Ada')
    expect(document.head.querySelector('link[rel="stylesheet"]')?.getAttribute('href')).toMatch(
      new RegExp(`main\\.css\\?v=${hash}$`),
    )
  })
})

describe('loading modules', () => {
  it('leaves out a module that fails, and goes on with the next', async () => {
    const registered: string[] = []
    const failures = await loadModules(['/a.js', '/b.js', '/c.js'], registries, async (url) => {
      if (url === '/a.js') throw new Error('Not found.')
      if (url === '/b.js') return { nothing: true }

      return { register: () => void registered.push(url) }
    })

    expect(failures).toEqual([
      { url: '/a.js', reason: 'Not found.' },
      { url: '/b.js', reason: 'It exports no register() function.' },
    ])
    expect(registered).toEqual(['/c.js'])
  })

  it('drops what a module registered before it failed, and keeps the next one’s', async () => {
    const component = { render: () => null }
    const failures = await loadModules(['/a.js', '/b.js'], registries, (url) =>
      Promise.resolve({
        register: (target: PanelRegistries) => {
          target.notices.add({ name: `acme.${url}`, component })
          target.listActions.add({ name: 'acme.export', component })
          if (url === '/a.js') throw new Error('Half done.')
        },
      }),
    )

    expect(failures).toEqual([{ url: '/a.js', reason: 'Half done.' }])
    expect(registries.notices.find('acme./a.js')).toBeUndefined()
    expect(registries.notices.find('acme./b.js')).toBeDefined()
    expect(registries.listActions.all().map(({ name }) => name)).toEqual(['acme.export'])
  })
})
