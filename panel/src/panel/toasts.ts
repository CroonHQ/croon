import { onBeforeUnmount, onMounted, readonly, shallowRef, watch, type Ref } from 'vue'

/**
 * Success toasts confirm and leave; progress toasts (something under way,
 * such as a site building) stay until what they follow ends or they are
 * closed; warnings (something done, but not all of it) and errors stay
 * until closed.
 */
export type ToastTone = 'success' | 'progress' | 'warning' | 'error'

export interface Toast {
  id: number
  message: string
  tone: ToastTone
}

/** Space in pixels toasts keep free from the right and bottom edges of the window. */
export interface ToastOffset {
  right: number
  bottom: number
}

/** How long a success toast stays, in milliseconds, unless the person is reading it. */
export const TOAST_DURATION = 4000

const toasts = shallowRef<Toast[]>([])
const offset = shallowRef<ToastOffset>({ right: 0, bottom: 0 })
const timers = new Map<
  number,
  { timer?: ReturnType<typeof setTimeout>; remaining: number; started: number }
>()
let nextId = 1
let paused = false

function schedule(id: number): void {
  const entry = timers.get(id)

  if (!entry) return

  entry.started = Date.now()
  entry.timer = setTimeout(() => dismiss(id), entry.remaining)
}

function dismiss(id: number): void {
  clearTimeout(timers.get(id)?.timer)
  timers.delete(id)
  toasts.value = toasts.value.filter((toast) => toast.id !== id)
}

/**
 * Short messages about what just happened ("Record published"), shared by
 * the whole panel and shown by `ToastRegion`. Success toasts leave after a
 * few seconds; hovering or focusing the toasts holds them so they can be
 * read. Progress toasts stay until whoever showed them dismisses them with
 * the id `show` returns; warning and error toasts stay until they are
 * closed, so none is missed.
 */
export function useToasts() {
  function show(message: string, tone: ToastTone = 'success'): number {
    const id = nextId++

    toasts.value = [...toasts.value, { id, message, tone }]

    if (tone !== 'success') return id

    timers.set(id, { remaining: TOAST_DURATION, started: Date.now() })

    if (!paused) schedule(id)

    return id
  }

  /** Holds every toast, keeping the time each one has left. */
  function pause(): void {
    if (paused) return

    paused = true

    for (const entry of timers.values()) {
      clearTimeout(entry.timer)
      entry.remaining = Math.max(0, entry.remaining - (Date.now() - entry.started))
    }
  }

  function resume(): void {
    if (!paused) return

    paused = false

    for (const id of timers.keys()) schedule(id)
  }

  /** Removes every toast, for example when the person signs out. */
  function clear(): void {
    for (const toast of toasts.value) dismiss(toast.id)
    paused = false
  }

  return {
    toasts: readonly(toasts),
    offset: readonly(offset),
    show,
    dismiss,
    pause,
    resume,
    clear,
  }
}

/**
 * Where toasts go given a page's parts, all optional: `bar` is fixed or
 * sticky at the bottom of the window, so toasts sit above it; `side` is a
 * panel along the right edge, so toasts sit left of it while it stands
 * beside the content; `actions` are buttons that may show at the bottom
 * of the window (in the flow of the page, or at the foot of a drawer over
 * it), so toasts rise above them while they do. Toasts clear the bar and
 * the actions both, whichever reaches higher.
 */
export function toastOffset(
  viewport: { width: number; height: number },
  boxes: { bar?: DOMRect; side?: DOMRect; actions?: DOMRect },
): ToastOffset {
  const { bar, side, actions } = boxes
  const beside =
    side !== undefined &&
    side.width > 0 &&
    side.left > viewport.width / 2 &&
    side.height >= viewport.height / 2

  if (beside) return { right: Math.max(0, Math.round(viewport.width - side.left)), bottom: 0 }
  const overBar = bar && bar.height > 0 ? Math.round(bar.height) : 0
  const shown =
    actions !== undefined &&
    actions.height > 0 &&
    actions.top < viewport.height &&
    actions.bottom > 0

  return {
    right: 0,
    bottom: Math.max(overBar, shown ? Math.round(viewport.height - actions.top) : 0),
  }
}

/**
 * Keeps toasts clear of a page's parts (see `toastOffset`) while the page
 * is mounted: measured again when they change size or show, when the
 * window resizes or anything scrolls, and when a toast appears.
 */
export function useToastClearance(parts: {
  bar?: Readonly<Ref<HTMLElement | null>>
  side?: Readonly<Ref<HTMLElement | null>>
  actions?: Readonly<Ref<HTMLElement | null>>
}): void {
  let frame = 0

  function measure(): void {
    offset.value = toastOffset(
      { width: window.innerWidth, height: window.innerHeight },
      {
        bar: parts.bar?.value?.getBoundingClientRect(),
        side: parts.side?.value?.getBoundingClientRect(),
        actions: parts.actions?.value?.getBoundingClientRect(),
      },
    )
  }

  function schedule(): void {
    cancelAnimationFrame(frame)
    frame = requestAnimationFrame(measure)
  }

  const resizes = typeof ResizeObserver === 'undefined' ? undefined : new ResizeObserver(schedule)
  const shows =
    typeof IntersectionObserver === 'undefined' ? undefined : new IntersectionObserver(schedule)

  watch(
    () => [parts.bar?.value, parts.side?.value, parts.actions?.value] as const,
    (current, previous) => {
      for (const element of previous ?? []) {
        if (element) {
          resizes?.unobserve(element)
          shows?.unobserve(element)
        }
      }

      for (const element of current) {
        if (element) {
          resizes?.observe(element)
          shows?.observe(element)
        }
      }

      schedule()
    },
    { immediate: true, flush: 'post' },
  )
  watch(() => toasts.value.length, schedule)

  onMounted(() => {
    window.addEventListener('resize', schedule)
    document.addEventListener('scroll', schedule, { capture: true, passive: true })
  })

  onBeforeUnmount(() => {
    window.removeEventListener('resize', schedule)
    document.removeEventListener('scroll', schedule, { capture: true })
    cancelAnimationFrame(frame)
    resizes?.disconnect()
    shows?.disconnect()
    offset.value = { right: 0, bottom: 0 }
  })
}
