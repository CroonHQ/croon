import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { TOAST_DURATION, toastOffset, useToasts } from './toasts'

describe('useToasts', () => {
  const toasts = useToasts()

  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    toasts.clear()
    vi.useRealTimers()
  })

  it('shows a toast and removes it after a few seconds', () => {
    toasts.show('Record published')

    expect(toasts.toasts.value).toMatchObject([{ message: 'Record published', tone: 'success' }])

    vi.advanceTimersByTime(TOAST_DURATION)
    expect(toasts.toasts.value).toEqual([])
  })

  it('holds toasts while paused and keeps the time they had left', () => {
    toasts.show('Draft saved')
    vi.advanceTimersByTime(3000)

    toasts.pause()
    vi.advanceTimersByTime(10_000)
    expect(toasts.toasts.value).toHaveLength(1)

    toasts.resume()
    vi.advanceTimersByTime(999)
    expect(toasts.toasts.value).toHaveLength(1)
    vi.advanceTimersByTime(1)
    expect(toasts.toasts.value).toEqual([])
  })

  it('keeps warning and error toasts until they are closed', () => {
    toasts.show('The order could not be saved.', 'error')
    toasts.show('3 published, 1 needs fixes', 'warning')
    toasts.show('Draft saved')

    vi.advanceTimersByTime(TOAST_DURATION * 10)
    expect(toasts.toasts.value).toMatchObject([{ tone: 'error' }, { tone: 'warning' }])

    toasts.dismiss(toasts.toasts.value[0]?.id ?? 0)
    toasts.dismiss(toasts.toasts.value[0]?.id ?? 0)
    expect(toasts.toasts.value).toEqual([])
  })

  it('keeps a progress toast until whoever showed it dismisses it', () => {
    const id = toasts.show('Building Production site', 'progress')

    vi.advanceTimersByTime(TOAST_DURATION * 10)
    expect(toasts.toasts.value).toMatchObject([{ id, tone: 'progress' }])

    toasts.dismiss(id)
    expect(toasts.toasts.value).toEqual([])
  })

  it('removes error toasts too when cleared', () => {
    toasts.show('The order could not be saved.', 'error')

    toasts.clear()
    expect(toasts.toasts.value).toEqual([])
  })

  it('dismisses one toast on request', () => {
    toasts.show('Field added')
    toasts.show('The order could not be saved.', 'error')

    const [first, second] = toasts.toasts.value
    toasts.dismiss(first?.id ?? 0)

    expect(toasts.toasts.value).toEqual([second])
  })
})

describe('toastOffset', () => {
  const viewport = { width: 1440, height: 900 }
  const box = (left: number, top: number, width: number, height: number) =>
    ({ left, top, width, height, right: left + width, bottom: top + height }) as DOMRect

  it('keeps toasts left of a side panel beside the content', () => {
    expect(
      toastOffset(viewport, { side: box(1140, 0, 300, 900), actions: box(1160, 840, 100, 40) }),
    ).toEqual({ right: 300, bottom: 0 })
  })

  it('keeps toasts above a bottom bar', () => {
    expect(toastOffset(viewport, { bar: box(232, 840, 1208, 60), side: box(0, 0, 0, 0) })).toEqual({
      right: 0,
      bottom: 60,
    })
  })

  it('lifts toasts above actions in the flow only while they show', () => {
    const narrow = { width: 390, height: 760 }
    const stacked = box(0, 600, 390, 1200)

    expect(toastOffset(narrow, { side: stacked, actions: box(16, 680, 120, 60) })).toEqual({
      right: 0,
      bottom: 80,
    })
    expect(toastOffset(narrow, { side: stacked, actions: box(16, 1500, 120, 60) })).toEqual({
      right: 0,
      bottom: 0,
    })
  })

  it("lifts toasts above a drawer's actions, over the bottom bar", () => {
    const narrow = { width: 390, height: 760 }
    const drawer = box(70, 0, 320, 760)
    const bar = box(0, 704, 390, 56)

    expect(toastOffset(narrow, { bar, side: drawer, actions: box(90, 640, 280, 100) })).toEqual({
      right: 0,
      bottom: 120,
    })
    // Closed, the drawer's actions take no room, and toasts clear the bar.
    expect(toastOffset(narrow, { bar, side: box(0, 0, 0, 0), actions: box(0, 0, 0, 0) })).toEqual({
      right: 0,
      bottom: 56,
    })
  })
})
