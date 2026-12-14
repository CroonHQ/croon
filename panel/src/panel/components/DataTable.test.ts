import { afterEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, ref, type App, type Component, type VNode } from 'vue'
import { i18n } from '../../shared/i18n'
import type { ColumnSort } from '../content/columnSort'
import DataTable, { type DataTableColumn } from './DataTable.vue'

interface Post {
  id: string
  title: string
  views: number
}

const POSTS: Post[] = [
  { id: 'a', title: 'Spring fair', views: 12 },
  { id: 'b', title: 'Winter school', views: 3 },
]
const COLUMNS: DataTableColumn[] = [
  { key: 'title', label: 'Title', sortBy: 'title', primary: true },
  { key: 'views', label: 'Views' },
]

/**
 * The table as `h` takes it: a generic component's type is a function that
 * `h` cannot infer, so props and slots are checked by what renders.
 */
const Table = DataTable as Component

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

/**
 * Mounts a table of the posts, bound to a sort and a selection, with
 * `props` over the defaults and the slots given.
 */
function mount(
  props: Record<string, unknown> = {},
  slots: Record<string, (scope: { row: Post }) => VNode> = {},
) {
  const root = document.createElement('div')
  const sort = ref<ColumnSort | null>(null)
  const selected = ref<string[]>([])
  app = createApp({
    render: () =>
      h(
        Table,
        {
          columns: COLUMNS,
          rows: POSTS,
          rowKey: (row: Post) => row.id,
          sort: sort.value,
          'onUpdate:sort': (value: ColumnSort | null) => (sort.value = value),
          selected: selected.value,
          'onUpdate:selected': (value: string[]) => (selected.value = value),
          ...props,
        },
        slots,
      ),
  })
  app.use(i18n).mount(root)

  return { root, sort, selected }
}

function find<E extends Element>(root: Element, selector: string): E {
  const element = root.querySelector<E>(selector)
  if (!element) throw new Error(`Nothing matches ${selector}.`)

  return element
}

function texts(elements: Iterable<Element>): string[] {
  return [...elements].map((element) => element.textContent?.trim() ?? '')
}

/** Ticks or unticks a checkbox as a person does, with its change event. */
function tick(input: HTMLInputElement, checked: boolean): void {
  input.checked = checked
  input.dispatchEvent(new Event('change'))
}

describe('a data table', () => {
  it('shows a header per column and each row’s values by default', () => {
    const { root } = mount()

    expect(texts(root.querySelectorAll('thead th'))).toEqual(['Title', 'Views'])
    expect(texts(root.querySelectorAll('tbody tr:first-child td'))).toEqual(['Spring fair', '12'])
  })

  it('fills cells from their column’s slot', () => {
    const { root } = mount(
      {},
      { 'cell-title': ({ row }) => h('a', { href: `#${row.id}` }, row.title) },
    )

    expect(root.querySelector('tbody td a')?.getAttribute('href')).toBe('#a')
  })

  it('sorts by a column ascending, then descending, then back to none', async () => {
    const { root, sort } = mount()
    const header = find(root, 'thead th')
    const button = () => find<HTMLButtonElement>(header, 'button')
    const hint = () =>
      document.getElementById(button().getAttribute('aria-describedby') ?? '')?.textContent?.trim()

    expect(header.getAttribute('aria-sort')).toBe('none')
    expect(hint()).toBe('Sort by Title, ascending')
    expect(root.querySelectorAll('thead th')[1]?.querySelector('button')).toBeNull()

    button().click()
    await nextTick()
    expect(sort.value).toEqual({ key: 'title', descending: false })
    expect(header.getAttribute('aria-sort')).toBe('ascending')

    button().click()
    await nextTick()
    expect(sort.value).toEqual({ key: 'title', descending: true })

    button().click()
    await nextTick()
    expect(sort.value).toBeNull()
  })

  it('ticks rows one by one or all at once', async () => {
    const { root, selected } = mount({ selectable: true, rowLabel: (row: Post) => row.title })
    const all = () => find<HTMLInputElement>(root, 'thead input[type="checkbox"]')
    const first = find<HTMLInputElement>(root, 'tbody input[type="checkbox"]')

    expect(all().getAttribute('aria-label')).toBe('Select all 2 shown')
    expect(first.getAttribute('aria-label')).toBe('Select Spring fair')

    tick(first, true)
    await nextTick()
    expect(selected.value).toEqual(['a'])
    expect(all().indeterminate).toBe(true)
    expect(find(root, 'tbody tr').classList.contains('data-table__row--selected')).toBe(true)

    tick(all(), true)
    await nextTick()
    expect(selected.value).toEqual(['a', 'b'])
    expect(all().checked).toBe(true)

    tick(all(), false)
    await nextTick()
    expect(selected.value).toEqual([])
  })

  it('opens a row clicked outside its checkbox', () => {
    const onOpen = vi.fn()
    const { root } = mount({ selectable: true, onOpen })

    find<HTMLElement>(root, 'tbody tr td:last-child').click()
    find<HTMLInputElement>(root, 'tbody input[type="checkbox"]').click()

    expect(onOpen).toHaveBeenCalledOnce()
    expect(onOpen).toHaveBeenCalledWith(POSTS[0])
  })

  it('shows skeleton rows while the first page loads', () => {
    const { root } = mount({ rows: [], loading: true, skeletonRows: 3 })

    expect(root.querySelectorAll('tbody tr')).toHaveLength(3)
  })

  it('shows its empty slot instead when there is nothing', () => {
    const { root } = mount({ rows: [] }, { empty: () => h('p', 'Nothing yet') })

    expect(root.querySelector('table')).toBeNull()
    expect(root.textContent).toContain('Nothing yet')
  })

  it('offers more rows while fewer than the total are shown', () => {
    const onMore = vi.fn()
    const { root } = mount({ total: 5, onMore }, { more: () => h('p', 'Hint') })

    const more = [...root.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('Show more (3)'),
    )
    more?.click()

    expect(onMore).toHaveBeenCalledOnce()
    expect(root.textContent).toContain('Hint')
  })

  it('leads each row with its own cell and marks rows that reorder', () => {
    const { root } = mount(
      { reorderable: true, picked: 'b' },
      {
        leading: ({ row }) => h('button', { type: 'button' }, `Move ${row.title}`),
        'leading-header': () => h('span', 'Order'),
      },
    )
    const rows = root.querySelectorAll('tbody tr')

    expect(root.querySelector('thead td')?.textContent).toBe('Order')
    expect(rows[0]?.querySelector('td')?.textContent).toBe('Move Spring fair')
    expect(rows[0]?.hasAttribute('data-reorder-item')).toBe(true)
    expect(rows[1]?.classList.contains('data-table__row--picked')).toBe(true)
  })

  it('shows a picture of each row before its columns, under no header', () => {
    const { root } = mount(
      { selectable: true },
      { thumbnail: ({ row }) => h('i', `Picture of ${row.title}`) },
    )
    const headers = [...root.querySelectorAll('thead tr > *')]
    const cells = [...(root.querySelector('tbody tr')?.children ?? [])]

    expect(headers.map((header) => header.tagName)).toEqual(['TD', 'TD', 'TH', 'TH'])
    expect(headers[1]?.textContent).toBe('')
    expect(cells[1]?.textContent).toBe('Picture of Spring fair')
    expect(cells[2]?.textContent?.trim()).toBe('Spring fair')
  })

  it('keeps the place of the pictures while the first page loads', () => {
    const { root } = mount(
      { rows: [], loading: true },
      { thumbnail: () => h('i'), 'thumbnail-skeleton': () => h('b', 'Placeholder') },
    )

    expect(root.querySelector('tbody tr')?.firstElementChild?.textContent).toBe('Placeholder')
  })

  it('lets rows be dragged only when asked to', () => {
    expect(mount().root.querySelector('tbody tr')?.hasAttribute('draggable')).toBe(false)
    app?.unmount()

    const onRowDrag = vi.fn()
    const onRowDragEnd = vi.fn()
    const { root } = mount({ onRowDrag, onRowDragEnd })
    const row = find(root, 'tbody tr')

    row.dispatchEvent(new Event('dragstart'))
    row.dispatchEvent(new Event('dragend'))

    expect(row.getAttribute('draggable')).toBe('true')
    expect(onRowDrag).toHaveBeenCalledWith(POSTS[0], expect.any(Event))
    expect(onRowDragEnd).toHaveBeenCalledOnce()
  })
})
