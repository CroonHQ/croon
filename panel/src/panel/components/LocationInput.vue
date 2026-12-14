<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { isLocation, locationFrom } from '../editors/values'

/**
 * A point as latitude and longitude in decimal degrees: both or neither.
 * While only one is filled, or one is out of range, a message says so, the
 * field keeps its last complete value, and the state is reported
 * (`unreadable`), so the record editor refuses to save.
 */
const emit = defineEmits<{ unreadable: [code: string | null] }>()

const props = defineProps<{
  id: string
  describedBy?: string
  invalid?: boolean
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()

const latitude = ref('')
const longitude = ref('')
const incomplete = ref(false)

watch(incomplete, (value) => emit('unreadable', value ? 'incomplete_location' : null))

watch(
  model,
  (value) => {
    const current = locationFrom(latitude.value, longitude.value)

    if (isLocation(value)) {
      if (current?.latitude === value.latitude && current.longitude === value.longitude) return
      latitude.value = String(value.latitude)
      longitude.value = String(value.longitude)
    } else if (current !== null) {
      latitude.value = ''
      longitude.value = ''
    }

    incomplete.value = false
  },
  { immediate: true },
)

/** Inputs are read as typed text (a number input with `v-model` would give numbers). */
function update(part: 'latitude' | 'longitude', event: Event): void {
  const text = (event.target as HTMLInputElement).value

  if (part === 'latitude') latitude.value = text
  else longitude.value = text

  const location = locationFrom(latitude.value, longitude.value)
  incomplete.value = location === undefined

  if (location !== undefined) model.value = location
}

function describedByIds(): string | undefined {
  return (
    [props.describedBy, incomplete.value ? `${props.id}-incomplete` : undefined]
      .filter(Boolean)
      .join(' ') || undefined
  )
}
</script>

<template>
  <div class="location-input">
    <div class="location-input__inputs">
      <div class="location-input__part">
        <label :id="`${id}-latitude`" :for="id">{{ t('panel.location.latitude') }}</label>
        <input
          :id="id"
          :value="latitude"
          class="location-input__value"
          type="number"
          min="-90"
          max="90"
          step="any"
          inputmode="decimal"
          :aria-labelledby="`${id}-label ${id}-latitude`"
          :aria-describedby="describedByIds()"
          :aria-invalid="invalid || incomplete"
          @input="update('latitude', $event)"
        />
      </div>
      <div class="location-input__part">
        <label :id="`${id}-longitude`" :for="`${id}-lng`">{{
          t('panel.location.longitude')
        }}</label>
        <input
          :id="`${id}-lng`"
          :value="longitude"
          class="location-input__value"
          type="number"
          min="-180"
          max="180"
          step="any"
          inputmode="decimal"
          :aria-labelledby="`${id}-label ${id}-longitude`"
          :aria-describedby="describedByIds()"
          :aria-invalid="invalid || incomplete"
          @input="update('longitude', $event)"
        />
      </div>
    </div>
    <p v-if="incomplete" :id="`${id}-incomplete`" class="location-input__error" role="alert">
      {{ t('panel.location.incomplete') }}
    </p>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.location-input {
  display: grid;
  gap: 0.375rem;

  &__inputs {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-xs);
  }

  &__part {
    display: grid;
    gap: 0.25rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__value {
    @include text-control;
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}
</style>
