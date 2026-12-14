<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import {
  listedIds,
  withToggledId,
  type FieldSettingsPartProps,
} from '../schema/fieldSettingsValues'
import { useSchema } from '../schema/useSchema'

/**
 * The models a relation, relations, or link field may point to, as a part
 * of the field dialog's settings.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()
const schema = useSchema()

/** The models a relation may name: content, never blocks or forms. */
const targets = schema.contentModels
</script>

<template>
  <fieldset class="field-settings__group">
    <legend class="field-settings__legend">{{ t('panel.settings.models') }}</legend>
    <p v-if="type === 'link'" class="field-settings__hint">
      {{ t('panel.settings.linkFieldModels') }}
    </p>
    <p
      v-if="fieldError('settings.models') || fieldError('settings')"
      class="field-settings__error"
      role="alert"
    >
      {{ fieldError('settings.models') ?? fieldError('settings') }}
    </p>
    <label v-for="model in targets" :key="model.id" class="field-settings__check">
      <input
        type="checkbox"
        :checked="listedIds(settings, 'models').includes(model.id)"
        @change="
          settings = withToggledId(
            settings,
            'models',
            model.id,
            ($event.target as HTMLInputElement).checked,
          )
        "
      />
      {{ model.label }}
    </label>
  </fieldset>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.check;
  @include field-settings.group;
  @include field-settings.error;
  @include field-settings.hint;
}
</style>
