<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import FormField from '../../shared/components/FormField.vue'
import { withOptional, type FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * The fewest and most blocks a blocks field holds, as a part of the field
 * dialog's settings.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

/** A number of blocks, as typed; empty for no limit. */
function setCount(key: 'min' | 'max', text: string): void {
  const value = Number(text)

  settings.value = withOptional(
    settings.value,
    key,
    text.trim() === '' || !Number.isInteger(value) ? null : value,
  )
}
</script>

<template>
  <div class="field-settings__sizes">
    <FormField
      id="field-min-blocks"
      :label="t('panel.settings.minBlocks')"
      :error="fieldError('settings.min')"
    >
      <input
        id="field-min-blocks"
        type="number"
        min="1"
        step="1"
        inputmode="numeric"
        :value="settings.min ?? ''"
        @change="setCount('min', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
    <FormField
      id="field-max-blocks"
      :label="t('panel.settings.maxBlocks')"
      :error="fieldError('settings.max')"
    >
      <input
        id="field-max-blocks"
        type="number"
        min="1"
        step="1"
        inputmode="numeric"
        :value="settings.max ?? ''"
        @change="setCount('max', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.sizes;
}
</style>
