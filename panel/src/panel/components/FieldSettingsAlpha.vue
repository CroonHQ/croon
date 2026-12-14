<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import type { FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * Whether a color field accepts transparency, as a part of the field
 * dialog's settings.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

const alpha = computed({
  get: () => settings.value.alpha === true,
  set: (value: boolean) => {
    settings.value = { ...settings.value, alpha: value }
  },
})
</script>

<template>
  <label class="field-settings__check">
    <AppSwitch v-model="alpha" />
    {{ t('panel.settings.alpha') }}
  </label>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.check;
}
</style>
