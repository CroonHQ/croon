<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import FormField from '../../shared/components/FormField.vue'
import { fieldKinds } from '../media/assets'
import { ASSET_KINDS, type AssetKind } from '../media/types'
import { withOptional, type FieldSettingsPartProps } from '../schema/fieldSettingsValues'

/**
 * What a media or gallery field accepts, as a part of the field dialog's
 * settings: the kinds of file (with Accept SVG under Images), optional size
 * limits (in megabytes here, bytes on the server), and the proportions to
 * suggest.
 */
defineProps<FieldSettingsPartProps>()

const settings = defineModel<Record<string, unknown>>({ required: true })
const { t } = useI18n()

const kinds = computed(() => fieldKinds({ settings: settings.value }))
/** Proportions a media field may suggest, as the server's crops offer them. */
const RATIOS = ['1:1', '4:3', '3:2', '16:9', '3:4', '2:3', '4:5', '9:16']

/** Kinds stay in their own order; a field keeps at least one, which the server checks. */
function toggleKind(kind: AssetKind, checked: boolean): void {
  const next = new Set(kinds.value)

  if (checked) next.add(kind)
  else next.delete(kind)

  settings.value = { ...settings.value, kinds: ASSET_KINDS.filter((item) => next.has(item)) }
}

/** Sets or clears a setting that is left out when empty. */
function setOptional(key: string, value: unknown): void {
  settings.value = withOptional(settings.value, key, value)
}

/** A size limit in megabytes, as typed; empty for none. */
function megabytes(key: 'minSize' | 'maxSize'): string {
  const bytes = settings.value[key]

  return typeof bytes === 'number' ? String(Math.round((bytes / 1_048_576) * 100) / 100) : ''
}

function setMegabytes(key: 'minSize' | 'maxSize', text: string): void {
  const value = Number(text)

  setOptional(
    key,
    text.trim() === '' || !(value > 0) ? null : Math.max(1, Math.round(value * 1_048_576)),
  )
}
</script>

<template>
  <fieldset class="field-settings__group">
    <legend class="field-settings__legend">{{ t('panel.settings.kinds') }}</legend>
    <p v-if="fieldError('settings.kinds')" class="field-settings__error" role="alert">
      {{ fieldError('settings.kinds') }}
    </p>
    <div class="field-settings__toolbar">
      <label v-for="kind in ASSET_KINDS" :key="kind" class="field-settings__check">
        <input
          type="checkbox"
          :checked="kinds.includes(kind)"
          @change="toggleKind(kind, ($event.target as HTMLInputElement).checked)"
        />
        {{ t(`panel.media.kinds.${kind}`) }}
      </label>
    </div>
    <!-- Under Images: stored only when unticked (`svg: false`). -->
    <label v-if="kinds.includes('image')" class="field-settings__check field-settings__svg">
      <input
        type="checkbox"
        :checked="settings.svg !== false"
        @change="setOptional('svg', ($event.target as HTMLInputElement).checked ? null : false)"
      />
      {{ t('panel.settings.svg') }}
    </label>
  </fieldset>
  <div class="field-settings__sizes">
    <FormField
      id="field-min-size"
      :label="t('panel.settings.minSize')"
      :error="fieldError('settings.minSize')"
    >
      <input
        id="field-min-size"
        type="number"
        min="0"
        step="0.1"
        inputmode="decimal"
        :value="megabytes('minSize')"
        @change="setMegabytes('minSize', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
    <FormField
      id="field-max-size"
      :label="t('panel.settings.maxSize')"
      :error="fieldError('settings.maxSize')"
    >
      <input
        id="field-max-size"
        type="number"
        min="0"
        step="0.1"
        inputmode="decimal"
        :value="megabytes('maxSize')"
        @change="setMegabytes('maxSize', ($event.target as HTMLInputElement).value)"
      />
    </FormField>
  </div>
  <FormField
    id="field-ratio"
    v-slot="{ describedBy }"
    :label="t('panel.settings.aspectRatio')"
    :hint="t('panel.settings.aspectRatioHint')"
    :error="fieldError('settings.aspectRatio')"
  >
    <select
      id="field-ratio"
      :value="settings.aspectRatio ?? ''"
      :aria-describedby="describedBy"
      @change="setOptional('aspectRatio', ($event.target as HTMLSelectElement).value)"
    >
      <option value="">{{ t('panel.settings.anyRatio') }}</option>
      <option v-for="ratio in RATIOS" :key="ratio" :value="ratio">{{ ratio }}</option>
    </select>
  </FormField>
</template>

<style lang="scss" scoped>
@use '../../styles/field-settings';

.field-settings {
  @include field-settings.check;
  @include field-settings.group;
  @include field-settings.toolbar;
  @include field-settings.sizes;
  @include field-settings.error;

  &__svg {
    margin-top: var(--space-xs);
  }
}
</style>
