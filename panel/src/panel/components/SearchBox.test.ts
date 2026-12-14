import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, nextTick, ref, type App } from 'vue'
import SearchBox from './SearchBox.vue'

/** The box's props, with the attributes it passes on to its field. */
type Props = Omit<InstanceType<typeof SearchBox>['$props'], 'modelValue'> & Record<string, unknown>

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

/** Mounts the box bound to a query, and returns its field and the query. */
function mount(props: Props) {
  const root = document.createElement('div')
  const query = ref('')
  app = createApp({
    render: () =>
      h(SearchBox, {
        modelValue: query.value,
        'onUpdate:modelValue': (value: string) => (query.value = value),
        ...props,
      }),
  })
  app.mount(root)

  const input = root.querySelector('input')
  if (!input) throw new Error('The search box has no field.')

  return { root, input, query }
}

describe('a search box', () => {
  it('is a search field named by its label, which is also its placeholder', () => {
    const { input } = mount({ label: 'Search posts' })

    expect(input.type).toBe('search')
    expect(input.getAttribute('aria-label')).toBe('Search posts')
    expect(input.placeholder).toBe('Search posts')
  })

  it('updates its model as the person types', async () => {
    const { input, query } = mount({ label: 'Search' })

    input.value = 'spring'
    input.dispatchEvent(new Event('input'))
    await nextTick()

    expect(query.value).toBe('spring')
  })

  it('passes its class to the wrapper and other attributes to the field', () => {
    const { root, input } = mount({
      label: 'Search',
      placeholder: 'Title or slug',
      maxlength: 10,
      disabled: true,
      class: 'list__search',
      'aria-controls': 'results',
    })

    expect(root.firstElementChild?.classList.contains('list__search')).toBe(true)
    expect(input.classList.contains('list__search')).toBe(false)
    expect(input.getAttribute('aria-controls')).toBe('results')
    expect(input.placeholder).toBe('Title or slug')
    expect(input.maxLength).toBe(10)
    expect(input.disabled).toBe(true)
  })
})
