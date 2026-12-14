<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { utcToZonedInput, zonedInputToUtc } from '../../shared/dates'
import { useDateFormat } from '../preferences/usePreferences'

/**
 * A date, or with `includeTime` a moment, in a native input drawn like
 * the panel's other controls. A moment is stored in UTC (`2026-03-01T09:30:00Z`) and edited
 * in the time zone of the person's preferences, which its tooltip names; a
 * date is stored as typed (`2026-03-01`). Emptying it gives null.
 */
const props = defineProps<{
  id?: string
  describedBy?: string
  invalid?: boolean
  /** A moment with its time, stored in UTC, instead of a date alone, stored as typed. */
  includeTime?: boolean
}>()

const model = defineModel<string | null>({ required: true })
const { t } = useI18n()
const { display } = useDateFormat()

const inputValue = computed({
  get: () => {
    if (model.value === null) return ''
    return props.includeTime ? utcToZonedInput(model.value, display.value.timeZone) : model.value
  },
  set: (value: string) => {
    if (value === '') {
      model.value = null
    } else {
      model.value = props.includeTime ? zonedInputToUtc(value, display.value.timeZone) : value
    }
  },
})
</script>

<template>
  <div class="date-time-input">
    <AppTooltip
      v-if="includeTime"
      v-slot="{ id: tipId }"
      class="date-time-input__tip"
      :text="t('panel.common.timeIn', { zone: display.timeZone })"
      align="start"
    >
      <input
        :id="id"
        v-model="inputValue"
        class="date-time-input__control"
        type="datetime-local"
        :aria-describedby="[describedBy, tipId].filter(Boolean).join(' ')"
        :aria-invalid="invalid"
      />
    </AppTooltip>
    <input
      v-else
      :id="id"
      v-model="inputValue"
      class="date-time-input__control"
      type="date"
      :aria-describedby="describedBy"
      :aria-invalid="invalid"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.date-time-input {
  &__tip {
    display: flex;
  }

  &__control {
    @include text-control;
  }
}
</style>
