<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import FormField from '../../shared/components/FormField.vue'
import { withOptional, type FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * The lengths of title and description past which editors of an SEO field
 * are warned, as a part of the field dialog's settings.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

/** A soft limit, as typed; empty for the default. */
function setLimit(key: 'titleLimit' | 'descriptionLimit', text: string): void {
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
      id="field-title-limit"
      :label="t('panel.settings.titleLimit')"
      :error="fieldError('settings.titleLimit')"
    >
      <input
        id="field-title-limit"
        type="number"
        min="1"
        max="300"
        step="1"
        inputmode="numeric"
        :value="settings.titleLimit ?? 70"
        @change="setLimit('titleLimit', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
    <FormField
      id="field-description-limit"
      :label="t('panel.settings.descriptionLimit')"
      :error="fieldError('settings.descriptionLimit')"
    >
      <input
        id="field-description-limit"
        type="number"
        min="1"
        max="1000"
        step="1"
        inputmode="numeric"
        :value="settings.descriptionLimit ?? 160"
        @change="setLimit('descriptionLimit', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
    <p class="field-settings__hint field-settings__full">
      {{ t('panel.settings.seoLimitsHint') }}
    </p>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.sizes;
  @include field-settings.hint;

  &__full {
    grid-column: 1 / -1;
  }
}
</style>
