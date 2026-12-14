<script setup lang="ts">
import { CircleAlert, CircleCheck, LoaderCircle, TriangleAlert, X } from '@lucide/vue'
import { computed, nextTick, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import { useToasts, type Toast } from '../toasts'

/**
 * Shows the panel's toasts at the bottom right of the window (bottom centre
 * on narrow screens), clear of the parts a page asks them to avoid, such as
 * the record editor's bottom bar and side panel (`useToastClearance`).
 * Success and progress toasts sit in a polite live region, kept in the
 * accessibility tree even when empty, so screen readers announce them
 * without interrupting; each warning and error toast is an alert, read at
 * once. Pointing at or focusing a toast holds the success toasts until the
 * pointer or focus leaves.
 */
const { t } = useI18n()
const { toasts, offset, dismiss, pause, resume } = useToasts()
const region = useTemplateRef('region')
/** Warnings and errors, which stay until closed. */
const alerts = computed(() =>
  toasts.value.filter((toast) => toast.tone === 'warning' || toast.tone === 'error'),
)
/** Successes and work under way, announced politely. */
const notices = computed(() =>
  toasts.value.filter((toast) => toast.tone === 'success' || toast.tone === 'progress'),
)
let pointerInside = false

/** Holds the toasts while the pointer is over them or focus is inside them. */
function update(): void {
  const focusInside = region.value?.contains(document.activeElement) === true

  if (pointerInside || focusInside) {
    pause()
  } else {
    resume()
  }
}

function onPointer(inside: boolean): void {
  pointerInside = inside
  update()
}

/** Focus moves after `focusout`; check where it landed. */
async function onFocusChange(): Promise<void> {
  await nextTick()
  update()
}

/** Removing the focused toast fires no `focusout`, so check again afterwards. */
async function close(toast: Toast): Promise<void> {
  dismiss(toast.id)
  await nextTick()
  update()
}
</script>

<template>
  <div
    ref="region"
    class="toast-region"
    :style="{ '--toast-right': `${offset.right}px`, '--toast-bottom': `${offset.bottom}px` }"
    @mouseenter="onPointer(true)"
    @mouseleave="onPointer(false)"
    @focusin="onFocusChange"
    @focusout="onFocusChange"
  >
    <TransitionGroup tag="div" name="toast-region__toast" class="toast-region__stack">
      <div
        v-for="toast in alerts"
        :key="toast.id"
        class="toast-region__toast"
        :class="`toast-region__toast--${toast.tone}`"
        role="alert"
      >
        <AppIcon
          class="toast-region__icon"
          :icon="toast.tone === 'warning' ? TriangleAlert : CircleAlert"
          :size="18"
        />
        <span class="toast-region__message">{{ toast.message }}</span>
        <button
          type="button"
          class="toast-region__dismiss"
          :aria-label="t('panel.toasts.dismiss')"
          @click="close(toast)"
        >
          <AppIcon :icon="X" :size="15" />
        </button>
      </div>
    </TransitionGroup>
    <TransitionGroup
      tag="div"
      name="toast-region__toast"
      class="toast-region__stack"
      role="status"
      aria-live="polite"
    >
      <div
        v-for="toast in notices"
        :key="toast.id"
        class="toast-region__toast"
        :class="`toast-region__toast--${toast.tone}`"
      >
        <AppIcon
          class="toast-region__icon"
          :icon="toast.tone === 'progress' ? LoaderCircle : CircleCheck"
          :size="18"
        />
        <span class="toast-region__message">{{ toast.message }}</span>
        <button
          type="button"
          class="toast-region__dismiss"
          :aria-label="t('panel.toasts.dismiss')"
          @click="close(toast)"
        >
          <AppIcon :icon="X" :size="15" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>

<style lang="scss" scoped>
.toast-region {
  position: fixed;
  right: calc(1.25rem + var(--toast-right, 0px));
  bottom: calc(1.25rem + var(--toast-bottom, 0px));
  z-index: 70;
  display: grid;
  justify-items: end;
  max-width: calc(100vw - 2rem);
  pointer-events: none;
  transition:
    right 0.2s ease-out,
    bottom 0.2s ease-out;

  // An empty stack takes no space; the status one stays in the accessibility tree.
  &__stack {
    display: grid;
    gap: var(--space-xs);
    justify-items: inherit;

    &:not(:empty) + &:not(:empty) {
      margin-top: var(--space-xs);
    }
  }

  &__toast {
    // The kind's colour: the accent bar and a tint of the surface, bright;
    // the icon takes the kind's text colour, which keeps its contrast.
    --toast-color: var(--color-success-fill);
    --toast-icon: var(--color-success);

    display: flex;
    gap: var(--space-s);
    align-items: center;
    width: min(24rem, calc(100vw - 2rem));
    padding: var(--space-s) var(--space-xs) var(--space-s) var(--space-m);
    font-size: var(--text-m);
    line-height: 1.4;
    color: var(--color-text);
    pointer-events: auto;
    background: color-mix(in srgb, var(--toast-color) 8%, var(--color-surface-raised));
    border: 1px solid color-mix(in srgb, var(--toast-color) 30%, var(--color-surface-raised));
    border-radius: var(--radius-l);
    box-shadow:
      inset 4px 0 0 var(--toast-color),
      var(--shadow-overlay);

    &--progress {
      --toast-color: var(--color-accent);
      --toast-icon: var(--color-accent-text);
    }

    &--warning {
      --toast-color: var(--color-warning-fill);
      --toast-icon: var(--color-warning);
    }

    &--error {
      --toast-color: var(--color-danger);
      --toast-icon: var(--color-danger);
    }

    &-enter-active {
      transition:
        opacity 0.2s ease-out,
        transform 0.25s cubic-bezier(0.2, 0.9, 0.3, 1.1);
    }

    &-leave-active {
      transition:
        opacity 0.15s ease-in,
        transform 0.15s ease-in;
    }

    &-enter-from {
      opacity: 0;
      transform: translateX(1.5rem);
    }

    &-leave-to {
      opacity: 0;
      transform: translateX(0.75rem);
    }
  }

  &__icon {
    flex: none;
    color: var(--toast-icon);
  }

  &__toast--progress &__icon {
    animation: toast-region-spin 1s linear infinite;
  }

  &__message {
    flex: 1;
    min-width: 0;
    font-weight: 500;
    overflow-wrap: anywhere;
  }

  &__dismiss {
    display: grid;
    flex: none;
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

    &:focus-visible {
      outline: none;
      box-shadow: var(--focus-ring);
    }
  }
}

@media (width < 48rem) {
  .toast-region {
    right: var(--space-m);
    bottom: calc(var(--space-m) + var(--toast-bottom, 0px));
    left: var(--space-m);
    justify-items: center;

    &__stack {
      justify-self: stretch;
    }

    &__toast {
      width: min(24rem, 100%);

      &-enter-from,
      &-leave-to {
        transform: translateY(0.75rem);
      }
    }
  }
}

@keyframes toast-region-spin {
  to {
    transform: rotate(1turn);
  }
}

// Toasts still fade, without moving; the progress icon stays still.
@media (prefers-reduced-motion: reduce) {
  .toast-region__toast-enter-from,
  .toast-region__toast-leave-to {
    transform: none;
  }

  .toast-region__toast--progress .toast-region__icon {
    animation: none;
  }
}
</style>
