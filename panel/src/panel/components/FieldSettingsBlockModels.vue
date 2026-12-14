<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  listedIds,
  withToggledId,
  type FieldSettingsPartProps,
} from '../schema/fieldSettingsValues'
import { fieldType } from '../schema/fieldTypes'
import { useSchema } from '../schema/useSchema'

/**
 * The block models a field of a type that holds blocks may hold, as a
 * part of the field dialog's settings.
 */
const props = defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()
const schema = useSchema()

const blockTargets = computed(
  () => schema.schema.value?.models.filter((model) => model.kind === 'block') ?? [],
)
/** The setting holding the block models a field holds, as its type names it. */
const blockSetting = computed(() => fieldType(props.type).blockSetting ?? 'models')
</script>

<template>
  <fieldset class="field-settings__group">
    <legend class="field-settings__legend">{{ t('panel.settings.blockModels') }}</legend>
    <p
      v-if="fieldError(`settings.${blockSetting}`) || fieldError('settings')"
      class="field-settings__error"
      role="alert"
    >
      {{ fieldError(`settings.${blockSetting}`) ?? fieldError('settings') }}
    </p>
    <p v-if="blockTargets.length === 0" class="field-settings__hint">
      {{ t('panel.settings.noBlockModels') }}
    </p>
    <label v-for="model in blockTargets" :key="model.id" class="field-settings__check">
      <input
        type="checkbox"
        :checked="listedIds(settings, blockSetting).includes(model.id)"
        @change="
          settings = withToggledId(
            settings,
            blockSetting,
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
