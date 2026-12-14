<script setup lang="ts">
import { X } from '@lucide/vue'
import {
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogOverlay,
  DialogPortal,
  DialogRoot,
  DialogTitle,
} from 'reka-ui'
import { useI18n } from 'vue-i18n'
import { FIELDS, firstFocusable } from '../focus'
import AppIcon from './AppIcon.vue'

/**
 * A modal dialog, centred (`s`, `m`) or as a drawer along the right edge
 * (`drawer`), for a whole form beside the page it serves. Reka UI handles
 * focus trapping, Escape, and restoring focus to the control that opened
 * it. Opening focuses the first field, else the first button past the
 * close button, else the dialog itself, which shows no ring: only controls
 * do. `locked` keeps it open while it works; `role` makes it an alert
 * dialog, for confirmations, which stack above any other open dialog: a
 * page may ask while a drawer it holds is open. The `start` slot puts a
 * control before the title, such as a way back to the view it came from;
 * the `actions` slot adds controls to the header, before the close button,
 * such as a link to a page.
 */
withDefaults(
  defineProps<{
    title: string
    description?: string
    width?: 's' | 'm' | 'l' | 'drawer'
    /** `alertdialog` for a dialog that asks before an action. */
    role?: 'dialog' | 'alertdialog'
    /** Keeps Escape and the overlay from closing it, such as while it works. */
    locked?: boolean
  }>(),
  { description: undefined, width: 'm', role: 'dialog', locked: false },
)

const open = defineModel<boolean>('open', { required: true })
const { t } = useI18n()

/**
 * Focuses the first form field; without one, the first button (in its
 * order, so a confirmation starts on Cancel); else the dialog. Links, such
 * as samples to open, are never where a dialog starts.
 */
function focusFirstControl(event: Event): void {
  const dialog = event.target

  if (!(dialog instanceof HTMLElement)) return

  event.preventDefault()

  const first = (selector: string): HTMLElement | undefined =>
    firstFocusable(dialog, selector, '.app-dialog__close')
  const control = first(FIELDS) ?? first('button')

  if (!control) {
    dialog.focus()

    return
  }

  control.focus()

  if (control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement) {
    control.select()
  }
}
</script>

<template>
  <DialogRoot v-model:open="open">
    <DialogPortal>
      <DialogOverlay
        class="app-dialog__overlay"
        :class="{ 'app-dialog__overlay--alert': role === 'alertdialog' }"
      />
      <DialogContent
        class="app-dialog"
        :class="[`app-dialog--${width}`, { 'app-dialog--alert': role === 'alertdialog' }]"
        aria-modal="true"
        :role="role"
        v-bind="description ? {} : { 'aria-describedby': undefined }"
        @open-auto-focus="focusFirstControl"
        @escape-key-down="locked && $event.preventDefault()"
        @pointer-down-outside="locked && $event.preventDefault()"
      >
        <header class="app-dialog__header">
          <slot name="start" />
          <DialogTitle class="app-dialog__title">{{ title }}</DialogTitle>
          <span v-if="$slots.actions" class="app-dialog__header-actions"
            ><slot name="actions"
          /></span>
          <DialogClose
            class="app-dialog__close"
            :aria-label="t('panel.common.close')"
            :disabled="locked"
          >
            <AppIcon :icon="X" />
          </DialogClose>
        </header>
        <DialogDescription v-if="description" class="app-dialog__description">
          {{ description }}
        </DialogDescription>
        <slot />
      </DialogContent>
    </DialogPortal>
  </DialogRoot>
</template>

<!-- Not scoped: the dialog renders in a portal at the end of <body>. -->
<style lang="scss">
@use '../../styles/tabs';

.app-dialog {
  position: fixed;
  top: 12vh;
  left: 50%;
  z-index: 60;
  display: grid;
  gap: var(--space-m);
  max-height: 76vh;
  width: calc(100vw - 2rem);
  padding: var(--space-l);
  overflow: auto;
  // The surface the tabs it holds stick over, how far above its padding
  // they stick, and how far past it they run on a narrow screen.
  --tabs-background: var(--color-surface-raised);
  --sticky-inset: calc(var(--space-l) * -1);
  --tabs-bleed: var(--space-l);

  // A control reached by focus stays clear of a sticky row of tabs.
  @include tabs.where-sticky {
    scroll-padding-top: tabs.$row-clearance;
  }

  background: var(--tabs-background);
  border-radius: var(--radius-xl);
  box-shadow: var(--shadow-overlay);
  transform: translateX(-50%);
  animation: app-dialog-in 0.16s ease-out;

  &:focus {
    outline: none;
  }

  &--s {
    max-width: 26rem;
  }

  &--m {
    max-width: 36rem;
  }

  // Room for a grid, such as the media library's.
  &--l {
    top: 8vh;
    max-width: 58rem;
    max-height: 84vh;
  }

  // Above dialogs and their menus, below toasts.
  &--alert {
    z-index: 65;
  }

  &__overlay {
    position: fixed;
    inset: 0;
    z-index: 60;
    background: rgb(0 0 0 / 35%);

    &--alert {
      z-index: 65;
    }
  }

  &__header {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
  }

  &__title {
    min-width: 0;
    margin: 0 auto 0 0;
    overflow-wrap: anywhere;
    font-size: var(--text-l);
  }

  &__header-actions {
    display: flex;
    flex: none;
    gap: var(--space-2xs);
    align-items: center;
  }

  &__description {
    margin: calc(var(--space-s) * -1) 0 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__close {
    display: grid;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }
}

// Along the right edge, as tall as the window; the content scrolls inside.
.app-dialog--drawer {
  inset: 0 0 0 auto;
  grid-template-rows: auto 1fr;
  width: min(42rem, 100vw);
  max-width: none;
  max-height: none;
  border-radius: var(--radius-xl) 0 0 var(--radius-xl);
  transform: none;
  animation-name: app-drawer-in;
}

@keyframes app-drawer-in {
  from {
    opacity: 0;
    transform: translateX(1.5rem);
  }
}

@media (prefers-reduced-motion: reduce) {
  .app-dialog,
  .app-dialog--drawer {
    animation: none;
  }
}

@keyframes app-dialog-in {
  from {
    opacity: 0;
    transform: translate(-50%, 0.5rem);
  }
}
</style>
