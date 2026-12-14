import Sortable from 'sortablejs'
import { onBeforeUnmount, watch, type Ref } from 'vue'
import { i18n } from './i18n'
import { useKeyboardReorder } from './reorder'

export interface ReorderableListOptions {
  /** The element whose children are the items, each marked with `data-reorder-item`. */
  list: Readonly<Ref<HTMLElement | null | undefined>>
  /** A stable key per item, in order; each item's `DragHandle` carries it. */
  keys(): readonly string[]
  /** The item's name, in what is announced. */
  name(key: string): string
  /** Moves the item at `from` to `to`. */
  move(from: number, to: number): void
  /** Keeps the item where it was dropped, by drag or from the keyboard, such as saving it. */
  drop?(key: string): void | Promise<void>
}

/**
 * A flat list that reorders by dragging its items' handles (SortableJS) or
 * from the keyboard on those handles (`useKeyboardReorder`). After a drag the
 * list's elements go back where Vue left them and `move` changes the data, so
 * Vue stays the only one to render the order.
 */
export function useReorderableList(options: ReorderableListOptions) {
  const { t } = i18n.global

  function position(key: string): { index: number; count: number } | undefined {
    const keys = options.keys()
    const index = keys.indexOf(key)

    return index < 0 ? undefined : { index, count: keys.length }
  }

  const keyboard = useKeyboardReorder({
    position,
    name: options.name,
    move: (key, to) => options.move(options.keys().indexOf(key), to),
    drop: options.drop,
    focus: (key) =>
      options.list.value
        ?.querySelector<HTMLElement>(`[data-reorder-handle="${CSS.escape(key)}"]`)
        ?.focus(),
  })

  let sortable: Sortable | undefined
  let anchor: Node | null = null

  watch(
    options.list,
    (element) => {
      sortable?.destroy()
      sortable = element
        ? Sortable.create(element, {
            animation: 150,
            forceFallback: true,
            fallbackOnBody: true,
            handle: '[data-reorder-handle]',
            draggable: '[data-reorder-item]',
            ghostClass: 'reorder-ghost',
            fallbackClass: 'reorder-dragging',
            onStart: ({ item }) => {
              anchor = item.nextSibling
            },
            onEnd: ({ item, from, oldDraggableIndex, newDraggableIndex }) => {
              from.insertBefore(item, anchor)

              if (oldDraggableIndex === undefined || newDraggableIndex === undefined) return
              if (oldDraggableIndex === newDraggableIndex) return

              const key = options.keys()[oldDraggableIndex]

              options.move(oldDraggableIndex, newDraggableIndex)

              if (key !== undefined) {
                keyboard.announcement.value = t('panel.reorder.dropped', {
                  name: options.name(key),
                  position: newDraggableIndex + 1,
                  total: options.keys().length,
                })
                void options.drop?.(key)
              }
            },
          })
        : undefined
    },
    { flush: 'post', immediate: true },
  )

  onBeforeUnmount(() => sortable?.destroy())

  return keyboard
}
