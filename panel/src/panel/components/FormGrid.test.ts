import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App } from 'vue'
import FormGrid from './FormGrid.vue'
import FormGridItem from './FormGridItem.vue'

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

describe('a form grid', () => {
  it('lays out its items at the widths they ask for, the whole row by default', () => {
    const root = document.createElement('div')
    app = createApp({
      render: () =>
        h(FormGrid, () => [
          h(FormGridItem, { width: 50 }, () => 'Half'),
          h(FormGridItem, () => 'Whole'),
        ]),
    })
    app.mount(root)

    const items = [...root.querySelectorAll('.form-grid > .form-grid-item')]
    expect(items.map((item) => item.textContent)).toEqual(['Half', 'Whole'])
    expect(items[0]?.classList.contains('form-grid-item--50')).toBe(true)
    expect(items[1]?.classList.contains('form-grid-item--100')).toBe(true)
  })
})
