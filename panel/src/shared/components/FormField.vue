<script setup lang="ts">
import { useI18n } from 'vue-i18n'

/**
 * A labelled control with its hint or error. The label has the id
 * `<id>-label`, for groups of controls that a `<label for>` cannot name:
 * with `group`, the label names no control itself. The `actions` slot
 * ends the label's row, such as the buttons a package adds beside a
 * field. The row wraps, so what the slot holds with `flex-basis: 100%`
 * takes a line of its own between the label and the control.
 */
defineProps<{
  id: string
  label: string
  hint?: string
  error?: string
  required?: boolean
  /** Shown after the label, such as the language being edited. */
  detail?: string
  /** Shown at the end of the label row in monospace, such as the API name. */
  code?: string
  /** The control is a group named by `aria-labelledby`, not by `for`. */
  group?: boolean
}>()

const { t } = useI18n()
</script>

<template>
  <div class="form-field" :class="{ 'form-field--invalid': error }">
    <div class="form-field__top">
      <label :id="`${id}-label`" class="form-field__label" :for="group ? undefined : id">
        {{ label }}
        <template v-if="required">
          <span class="form-field__required" aria-hidden="true">*</span>
          <span class="visually-hidden">{{ t('panel.common.required') }}</span>
        </template>
        <span v-if="detail" class="form-field__detail">{{ detail }}</span>
      </label>
      <code v-if="code" class="form-field__code">{{ code }}</code>
      <slot name="actions" />
    </div>
    <slot :described-by="error ? `${id}-error` : hint ? `${id}-hint` : undefined" />
    <p v-if="error" :id="`${id}-error`" class="form-field__error">{{ error }}</p>
    <p v-else-if="hint" :id="`${id}-hint`" class="form-field__hint">{{ hint }}</p>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.form-field {
  display: grid;
  gap: 0.375rem;
  // Beside a taller field, its rows keep their height, so the controls line up.
  align-content: start;
  min-width: 0;

  &__top {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: baseline;
    min-width: 0;
  }

  // What follows the label (the API name, actions) sits at the row's end.
  &__label {
    display: flex;
    gap: 0.375rem;
    align-items: baseline;
    margin-right: auto;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__required {
    color: var(--color-danger);
  }

  &__detail {
    font-size: var(--text-2xs);
    font-weight: 500;
    color: var(--color-faint);
    text-transform: uppercase;
  }

  // It takes what the row has left, never more, so it is cut short
  // instead of wrapping to a line of its own.
  &__code {
    flex: 1 1 0;
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__hint,
  &__error {
    margin: 0;
    font-size: var(--text-hint);
  }

  &__hint {
    color: var(--color-faint);
  }

  &__error {
    color: var(--color-danger);
  }

  // `:where` keeps these base styles weak, so a control's own class (a
  // monospace API name) wins over them.
  :slotted(:where(input:not([type='checkbox'], [type='radio']), select, textarea)) {
    @include text-control;
  }

  :slotted(select) {
    @include select-chevron;
  }

  :slotted(textarea) {
    height: auto;
    min-height: 6rem;
    padding: 0.625rem var(--space-s);
    resize: vertical;
  }

  &--invalid :slotted(input),
  &--invalid :slotted(select),
  &--invalid :slotted(textarea) {
    border-color: var(--color-danger);
  }
}
</style>
