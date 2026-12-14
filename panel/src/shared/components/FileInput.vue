<script setup lang="ts">
import { FileUp } from '@lucide/vue'
import { ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from './AppIcon.vue'

/**
 * A single file picker drawn in the panel's style, in place of the browser's
 * own, whose button and text follow the browser's language and look. The
 * native input stays inside, visually hidden but focusable, so the keyboard,
 * `<label for>`, and screen readers work as with any file input. A file can
 * also be dropped on it.
 */
const props = defineProps<{
  id: string
  accept?: string
  disabled?: boolean
  describedBy?: string
}>()

const file = defineModel<File | null>({ required: true })

const { t } = useI18n()
const input = useTemplateRef<HTMLInputElement>('input')
const dragging = ref(false)

// Cleared from outside, such as after an upload: the native input forgets
// its file too, so choosing the same file again is a change.
watch(file, (chosen) => {
  if (chosen === null && input.value) input.value.value = ''
})

function choose(event: Event): void {
  file.value = (event.target as HTMLInputElement).files?.[0] ?? null
}

function drop(event: DragEvent): void {
  dragging.value = false
  if (props.disabled) return
  const dropped = event.dataTransfer?.files[0]
  if (dropped) file.value = dropped
}
</script>

<template>
  <label
    class="file-input"
    :class="{ 'file-input--dragging': dragging, 'file-input--disabled': disabled }"
    @dragover.prevent="dragging = !disabled"
    @dragleave="dragging = false"
    @drop.prevent="drop"
  >
    <input
      :id="id"
      ref="input"
      class="visually-hidden"
      type="file"
      :accept="accept"
      :disabled="disabled"
      :aria-describedby="describedBy"
      @change="choose"
    />
    <span class="file-input__button" aria-hidden="true">
      <AppIcon :icon="FileUp" />
      {{ t('panel.common.chooseFile') }}
    </span>
    <span class="file-input__name" :class="{ 'file-input__name--empty': !file }" aria-hidden="true">
      {{ file ? file.name : t('panel.common.noFileChosen') }}
    </span>
  </label>
</template>

<style lang="scss" scoped>
.file-input {
  display: flex;
  gap: var(--space-s);
  align-items: center;
  width: 100%;
  min-width: 0;
  height: var(--control-height);
  padding: 0 var(--space-s) 0 0.25rem;
  font-size: var(--text-s);
  background: var(--color-input);
  border: 1px dashed var(--color-border-strong);
  border-radius: var(--radius-m);
  cursor: pointer;
  transition:
    border-color 0.12s,
    background-color 0.12s,
    box-shadow 0.12s;

  &:hover:not(.file-input--disabled),
  &--dragging {
    border-color: var(--color-accent);
  }

  &--dragging {
    background: var(--color-hover);
  }

  &:focus-within {
    border-color: var(--color-accent);
    box-shadow: var(--focus-ring);
  }

  &--disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }

  &__button {
    display: inline-flex;
    flex: none;
    gap: 0.375rem;
    align-items: center;
    height: calc(var(--control-height) - 0.625rem);
    padding: 0 var(--space-xs);
    font-weight: 500;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius);
  }

  &__name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;

    &--empty {
      color: var(--color-faint);
    }
  }
}
</style>
