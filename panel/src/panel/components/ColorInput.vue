<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { isHexColor } from '../editors/values'

/**
 * A colour: the browser's colour picker and a hexadecimal input, kept in
 * sync. With `alpha`, the text input also takes eight digits (`#rrggbbaa`);
 * the picker keeps the opacity typed there. A value the input cannot read
 * is sent as typed, so the server explains what is wrong.
 */
const props = defineProps<{
  id: string
  alpha: boolean
  describedBy?: string
  invalid?: boolean
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()

const text = ref(typeof model.value === 'string' ? model.value : '')
const valid = computed(() => isHexColor(text.value, props.alpha))
/** The picker shows the colour without its opacity, or black while there is none. */
const pickerValue = computed(() => (valid.value ? text.value.slice(0, 7).toLowerCase() : '#000000'))

watch(model, (value) => {
  const next = typeof value === 'string' ? value : ''

  if (next.toLowerCase() !== text.value.trim().toLowerCase()) text.value = next
})

function setText(event: Event): void {
  text.value = (event.target as HTMLInputElement).value
  const value = text.value.trim()
  model.value = value === '' ? null : isHexColor(value, props.alpha) ? value.toLowerCase() : value
}

function pick(event: Event): void {
  const opacity = valid.value && text.value.length === 9 ? text.value.slice(7) : ''
  text.value = `${(event.target as HTMLInputElement).value}${opacity}`.toLowerCase()
  model.value = text.value
}
</script>

<template>
  <div class="color-input">
    <input
      class="color-input__picker"
      type="color"
      :value="pickerValue"
      :aria-label="t('panel.color.picker')"
      @input="pick"
    />
    <input
      :id="id"
      class="color-input__hex"
      :value="text"
      :placeholder="alpha ? '#rrggbbaa' : '#rrggbb'"
      :maxlength="alpha ? 9 : 7"
      :aria-describedby="describedBy"
      :aria-invalid="invalid"
      autocomplete="off"
      spellcheck="false"
      @input="setText"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.color-input {
  display: flex;
  gap: var(--space-xs);
  max-width: 16rem;

  &__picker {
    flex: none;
    width: var(--control-height);
    height: var(--control-height);
    padding: 3px;
    background: var(--color-input);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-m);
    cursor: pointer;
  }

  &__hex {
    @include text-control;
  }
}
</style>
