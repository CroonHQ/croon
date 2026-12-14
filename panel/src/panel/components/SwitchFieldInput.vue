<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'

/** The editor of a yes or no: a switch with its answer written beside it. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
const { t } = useI18n()
</script>

<template>
  <span class="field-input__switch">
    <AppSwitch
      :id="id"
      :model-value="model === true"
      :aria-describedby="describedBy"
      @update:model-value="model = $event"
    />
    <span aria-hidden="true">{{
      model === true ? t('panel.common.yes') : t('panel.common.no')
    }}</span>
  </span>
</template>

<style lang="scss" scoped>
.field-input {
  &__switch {
    display: inline-flex;
    gap: 0.625rem;
    align-items: center;
    min-height: var(--control-height);
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}
</style>
