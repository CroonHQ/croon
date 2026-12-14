<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue'
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import type { FieldSettingsPartProps } from '../schema/fieldSettingsValues'
import type { SelectOption } from '../schema/types'

/**
 * The options of a select field, as a part of the field dialog's
 * settings. They drag by their handle (or move from the keyboard on it) to
 * change their order.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

const options = computed(() =>
  Array.isArray(settings.value.options) ? (settings.value.options as SelectOption[]) : [],
)

function setOptions(next: SelectOption[]): void {
  settings.value = { ...settings.value, options: next }
}

/** A key per option that follows it through edits and moves; options have no ID of their own. */
const optionKeys = ref<string[]>([])
let lastKey = 0

watch(
  () => options.value.length,
  (length) => {
    while (optionKeys.value.length < length) optionKeys.value.push(`option-${++lastKey}`)
    optionKeys.value.length = length
  },
  { immediate: true },
)

/** What an option is called where it is announced: its label, its value, or its number. */
function optionName(index: number): string {
  const option = options.value[index]

  return option?.label || option?.value || t('panel.settings.option', { number: index + 1 })
}

function removeOption(index: number): void {
  optionKeys.value = optionKeys.value.filter((_, i) => i !== index)
  setOptions(options.value.filter((_, i) => i !== index))
}

const optionList = useTemplateRef('optionList')
const optionOrder = useReorderableList({
  list: optionList,
  keys: () => optionKeys.value,
  name: (key) => optionName(optionKeys.value.indexOf(key)),
  move: (from, to) => {
    optionKeys.value = moveIndex(optionKeys.value, from, to)
    setOptions(moveIndex(options.value, from, to))
  },
})
</script>

<template>
  <fieldset class="field-settings__group">
    <legend class="field-settings__legend">{{ t('panel.settings.options') }}</legend>
    <p v-if="fieldError('settings.options')" class="field-settings__error" role="alert">
      {{ fieldError('settings.options') }}
    </p>
    <ol ref="optionList" class="field-settings__options">
      <li
        v-for="(option, index) in options"
        :key="optionKeys[index]"
        class="field-settings__option"
        :class="{
          'field-settings__option--picked': optionOrder.picked.value === optionKeys[index],
        }"
        data-reorder-item
      >
        <DragHandle
          :item="optionKeys[index] ?? ''"
          :name="optionName(index)"
          :picked="optionOrder.picked.value === optionKeys[index]"
          @keydown="optionOrder.onKeydown($event, optionKeys[index] ?? '')"
          @blur="optionOrder.onBlur(optionKeys[index] ?? '')"
        />
        <input
          :value="option.label"
          :aria-label="t('panel.settings.optionLabel', { number: index + 1 })"
          :placeholder="t('panel.settings.optionLabel', { number: index + 1 })"
          @input="
            setOptions(
              options.map((item, i) =>
                i === index ? { ...item, label: ($event.target as HTMLInputElement).value } : item,
              ),
            )
          "
        />
        <input
          :value="option.value"
          :aria-label="t('panel.settings.optionValue', { number: index + 1 })"
          :placeholder="t('panel.settings.optionValue', { number: index + 1 })"
          @input="
            setOptions(
              options.map((item, i) =>
                i === index ? { ...item, value: ($event.target as HTMLInputElement).value } : item,
              ),
            )
          "
        />
        <AppButton
          variant="ghost"
          :aria-label="t('panel.settings.removeOption', { number: index + 1 })"
          @click="removeOption(index)"
        >
          <AppIcon :icon="Trash2" />
        </AppButton>
      </li>
    </ol>
    <p class="visually-hidden" role="status">{{ optionOrder.announcement.value }}</p>
    <AppButton variant="secondary" @click="setOptions([...options, { value: '', label: '' }])">
      <AppIcon :icon="Plus" />
      {{ t('panel.settings.addOption') }}
    </AppButton>
  </fieldset>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.group;
  @include field-settings.error;

  &__options {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__option {
    display: grid;
    grid-template-columns: auto 1fr 1fr auto;
    gap: var(--space-xs);
    align-items: center;
    border-radius: var(--radius);

    &--picked,
    &.reorder-dragging {
      background: var(--color-surface-raised);
      box-shadow:
        0 0 0 1px var(--color-accent),
        var(--shadow-overlay);
    }

    // Set by SortableJS on the place the dragged option would land.
    &.reorder-ghost {
      background: var(--color-accent-soft);
      opacity: 0.6;
    }

    input {
      min-width: 0;
      height: var(--control-height);
      padding: 0 var(--space-s);
      font: inherit;
      color: inherit;
      background: var(--color-surface-raised);
      border: 1px solid var(--color-border-strong);
      border-radius: var(--radius);
    }
  }
}
</style>
