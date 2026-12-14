<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, useId, useTemplateRef } from 'vue'

/**
 * A short text shown beside what it explains while the pointer is over it
 * or it has focus, in the panel's style instead of the browser's own
 * `title`, which shows late and never to the keyboard. The default slot is
 * the trigger and receives `id`, the tooltip's ID: screen readers read the
 * tooltip only where the trigger points at it (`aria-describedby`), or
 * where the trigger says the same itself, so it is never read twice or out
 * of place. A trigger that is not a control needs `tabindex="0"` for the
 * keyboard to show it. The tooltip sits in the page's body, placed below
 * the trigger (above it when there is no room), so no scrolling container
 * cuts it; it listens for scrolling and Escape only while it shows.
 * Escape hides it wherever the focus is; a tooltip shown by
 * the pointer keeps that Escape to itself, while one shown by the focus
 * lets it close the dialog around too. Pressing the trigger hides it until
 * the pointer leaves, so what the press opens gets the next Escape.
 * Attributes such as `class` go to the trigger's wrapper. With `truncated`,
 * it shows only while some text of the trigger is cut short, as by an
 * ellipsis, so a text that fits is not repeated.
 */
const props = withDefaults(
  defineProps<{ text: string; align?: 'start' | 'center' | 'end'; truncated?: boolean }>(),
  { align: 'center', truncated: false },
)

/** The space between the trigger and the tooltip, and the least from the window's edge, in pixels. */
const GAP = 6

const id = useId()
const trigger = useTemplateRef<HTMLElement>('trigger')
const tip = useTemplateRef<HTMLElement>('tip')
const shown = ref(false)
const placed = ref(false)
const byPointer = ref(false)
/** Whether the trigger was pressed since the pointer came over it: the focus the press brings shows nothing. */
let pressed = false
const place = ref({ top: 0, left: 0 })

async function show(event: MouseEvent | FocusEvent): Promise<void> {
  if (!trigger.value || pressed || (props.truncated && !isCut(trigger.value))) return

  byPointer.value = event.type === 'mouseenter'

  if (!shown.value) {
    shown.value = true
    placed.value = false
    window.addEventListener('scroll', hide, true)
    document.addEventListener('keydown', dismiss, true)
    // Measured once its text is up to date.
    await nextTick()
  }

  const box = trigger.value?.getBoundingClientRect()

  if (!box || !shown.value) return

  const width = tip.value?.offsetWidth ?? 0
  const height = tip.value?.offsetHeight ?? 0
  const start = {
    start: box.left,
    center: box.left + box.width / 2 - width / 2,
    end: box.right - width,
  }
  const below = box.bottom + GAP
  const top = below + height > window.innerHeight - GAP ? box.top - GAP - height : below

  place.value = {
    top: Math.max(GAP, top),
    left: Math.min(Math.max(GAP, start[props.align]), window.innerWidth - width - GAP),
  }
  placed.value = true
}

/** Whether the element, or one inside it, holds more than it shows. */
function isCut(element: HTMLElement): boolean {
  return [element, ...element.querySelectorAll<HTMLElement>('*')].some(
    (item) => item.scrollWidth > item.clientWidth,
  )
}

/** Hides it, also on any scroll, which moves the trigger away from where it was placed. */
function hide(): void {
  shown.value = false
  window.removeEventListener('scroll', hide, true)
  document.removeEventListener('keydown', dismiss, true)
}

function press(): void {
  pressed = true
  hide()
}

function leave(): void {
  pressed = false
  hide()
}

function dismiss(event: KeyboardEvent): void {
  if (event.key !== 'Escape' || !shown.value) return

  if (byPointer.value) event.stopPropagation()

  hide()
}

onBeforeUnmount(hide)
</script>

<template>
  <span
    ref="trigger"
    class="app-tooltip"
    @mouseenter="show"
    @mouseleave="leave"
    @pointerdown="press"
    @focusin="show"
    @focusout="hide"
  >
    <slot :id="id" />
    <Teleport to="body">
      <span
        :id="id"
        ref="tip"
        class="app-tooltip__text"
        :class="{ 'app-tooltip__text--shown': shown && placed }"
        aria-hidden="true"
        :style="{ top: `${place.top}px`, left: `${place.left}px` }"
      >
        {{ text }}
      </span>
    </Teleport>
  </span>
</template>

<style lang="scss" scoped>
.app-tooltip {
  display: inline-flex;

  &__text {
    position: fixed;
    z-index: 1000;
    width: max-content;
    max-width: 18rem;
    padding: var(--space-2xs) var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 400;
    line-height: 1.4;
    color: var(--color-text);
    white-space: normal;
    pointer-events: none;
    visibility: hidden;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
    box-shadow: var(--shadow-overlay);
    opacity: 0;
    transition: opacity 0.12s ease;

    &--shown {
      visibility: visible;
      opacity: 1;
    }
  }
}
</style>
