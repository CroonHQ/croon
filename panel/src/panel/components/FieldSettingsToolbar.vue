<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { DEFAULT_TOOLBAR, TOOLBAR_OPTIONS, type ToolbarOption } from '../schema/types'
import type { FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * The toolbar buttons an editor of formatted text offers,
 * as a part of the field dialog's settings.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

const toolbar = computed(() =>
  Array.isArray(settings.value.toolbar)
    ? (settings.value.toolbar as ToolbarOption[])
    : DEFAULT_TOOLBAR,
)

/** Options stay in the toolbar's own order, whatever order they are ticked in. */
function toggleToolbar(option: ToolbarOption, checked: boolean): void {
  const next = new Set(toolbar.value)

  if (checked) next.add(option)
  else next.delete(option)

  settings.value = { ...settings.value, toolbar: TOOLBAR_OPTIONS.filter((item) => next.has(item)) }
}
</script>

<template>
  <fieldset class="field-settings__group">
    <legend class="field-settings__legend">{{ t('panel.settings.toolbar') }}</legend>
    <p v-if="fieldError('settings.toolbar')" class="field-settings__error" role="alert">
      {{ fieldError('settings.toolbar') }}
    </p>
    <div class="field-settings__toolbar">
      <label v-for="option in TOOLBAR_OPTIONS" :key="option" class="field-settings__check">
        <input
          type="checkbox"
          :checked="toolbar.includes(option)"
          @change="toggleToolbar(option, ($event.target as HTMLInputElement).checked)"
        />
        {{ t(`panel.toolbar.${option}`) }}
      </label>
    </div>
  </fieldset>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.check;
  @include field-settings.group;
  @include field-settings.toolbar;
  @include field-settings.error;
}
</style>
