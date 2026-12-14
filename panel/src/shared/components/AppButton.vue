<script setup lang="ts">
/**
 * The panel's button. `icon` makes a square button for a single icon, which
 * needs an `aria-label`; `block` makes it fill its container. `danger`
 * offers an action that removes something; `destructive`, filled red, is
 * the one that does it, in its confirmation.
 */
withDefaults(
  defineProps<{
    type?: 'button' | 'submit'
    variant?: 'primary' | 'secondary' | 'ghost' | 'danger' | 'destructive'
    size?: 'm' | 'icon'
    block?: boolean
    busy?: boolean
    disabled?: boolean
  }>(),
  { type: 'button', variant: 'primary', size: 'm', block: false, busy: false, disabled: false },
)
</script>

<template>
  <button
    class="app-button"
    :class="[`app-button--${variant}`, `app-button--${size}`, { 'app-button--block': block }]"
    :type="type"
    :disabled="disabled || busy"
    :aria-busy="busy"
  >
    <slot />
  </button>
</template>

<style lang="scss" scoped>
.app-button {
  display: inline-flex;
  gap: 0.375rem;
  align-items: center;
  justify-content: center;
  font: inherit;
  font-size: var(--text-s);
  font-weight: 500;
  line-height: 1;
  white-space: nowrap;
  border: 1px solid transparent;
  border-radius: var(--radius);
  cursor: pointer;
  transition:
    background-color 0.12s,
    border-color 0.12s,
    color 0.12s;

  // `aria-disabled` keeps a button that does nothing focusable, to explain why.
  &:disabled,
  &[aria-disabled='true'] {
    cursor: not-allowed;
    opacity: 0.55;
  }

  &[aria-busy='true'] {
    cursor: progress;
  }

  &--m {
    height: var(--control-height);
    padding: 0 var(--space-s);
  }

  // Icon buttons of toolbars, such as the top bar's and the record editor's.
  &--icon {
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    padding: 0;
  }

  &--block {
    width: 100%;
  }

  &--primary {
    color: var(--color-on-accent);
    background: var(--color-accent);

    &:hover:not(:disabled, [aria-disabled='true']) {
      background: var(--color-accent-hover);
    }
  }

  &--secondary {
    color: var(--color-text);
    background: var(--color-surface-raised);
    border-color: var(--color-border-strong);

    &:hover:not(:disabled, [aria-disabled='true']) {
      background: var(--color-hover);
    }
  }

  &--ghost {
    color: var(--color-muted);
    background: transparent;

    &:hover:not(:disabled, [aria-disabled='true']) {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &--danger {
    color: var(--color-danger);
    background: transparent;
    border-color: var(--color-border-strong);

    &:hover:not(:disabled, [aria-disabled='true']) {
      background: var(--color-danger-soft);
    }
  }

  // The page's background as text keeps it readable on the red of either theme.
  &--destructive {
    color: var(--color-background);
    background: var(--color-danger);

    &:hover:not(:disabled, [aria-disabled='true']) {
      background: color-mix(in srgb, var(--color-danger) 88%, var(--color-text));
    }
  }
}
</style>
