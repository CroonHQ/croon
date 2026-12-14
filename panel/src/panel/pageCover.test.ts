import { describe, expect, it } from 'vitest'
import { createApp, defineComponent, h, nextTick, ref, type Ref } from 'vue'
import { providePageCover, usePageCover } from './pageCover'

describe('page cover', () => {
  it('covers the page while a screen asks, and uncovers it when the screen goes', async () => {
    const active = ref(false)
    const shown = ref(true)
    let covered: Ref<boolean> | undefined

    const Screen = defineComponent(() => {
      usePageCover(() => active.value)

      return () => null
    })
    const Shell = defineComponent(() => {
      covered = providePageCover()

      return () => (shown.value ? h(Screen) : null)
    })

    const app = createApp(Shell)
    app.mount(document.createElement('div'))
    expect(covered?.value).toBe(false)

    active.value = true
    await nextTick()
    expect(covered?.value).toBe(true)

    active.value = false
    await nextTick()
    expect(covered?.value).toBe(false)

    active.value = true
    await nextTick()
    shown.value = false
    await nextTick()
    expect(covered?.value).toBe(false)

    app.unmount()
  })
})
