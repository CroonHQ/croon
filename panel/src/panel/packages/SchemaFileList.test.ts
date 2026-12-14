import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import type { SchemaFiles } from './packages'
import SchemaFileList from './SchemaFileList.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

function mount(files: SchemaFiles): HTMLElement {
  const root = document.createElement('div')
  app = createApp({ render: () => h(SchemaFileList, { files }) })
  app.use(i18n).mount(root)

  return root
}

describe('a list of schema files', () => {
  it('names the files added, changed, and removed, leaving out the empty groups', () => {
    const root = mount({
      added: ['models/post.json'],
      changed: ['models/news.json', 'project.json'],
      removed: [],
    })
    const groups = [...root.querySelectorAll('.schema-files__groups > div')].map((group) => [
      group.querySelector('dt')?.textContent,
      [...group.querySelectorAll('code')].map((code) => code.textContent),
    ])

    expect(root.querySelector('summary')?.textContent.trim()).toBe(
      'Schema files: 1 new, 2 changed, 0 removed.',
    )
    expect(groups).toEqual([
      ['New', ['models/post.json']],
      ['Changed', ['models/news.json', 'project.json']],
    ])
  })

  it('shows nothing when no file changes', () => {
    expect(mount({ added: [], changed: [], removed: [] }).querySelector('details')).toBeNull()
  })
})
