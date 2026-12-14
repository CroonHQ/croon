<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { summarizeLinks, type Cell } from '../content/listColumns'
import { useDateFormat } from '../preferences/usePreferences'

/**
 * One field's value in a row of the record list: options as tags, a
 * colour with its swatch, linked records by title ("+N" for more), a dash
 * for nothing, and the rest as text in the reader's language.
 */
const props = defineProps<{
  cell: Cell
}>()

const { t, locale } = useI18n()
const dates = useDateFormat()

const text = computed(() => {
  const cell = props.cell

  switch (cell.kind) {
    case 'number':
      // No thousands separators: numbers in content are as often years or
      // codes as quantities, and "1,965" misreads a year.
      return new Intl.NumberFormat(locale.value, {
        useGrouping: false,
        maximumFractionDigits: 20,
      }).format(cell.value)
    case 'boolean':
      return cell.value ? t('panel.common.yes') : t('panel.common.no')
    case 'date':
      return cell.includeTime ? dates.dateTime(cell.value) : dates.calendarDate(cell.value)
    case 'text':
    case 'option':
      return cell.text
    case 'color':
      return cell.value
    case 'location': {
      const degrees = new Intl.NumberFormat(locale.value, { maximumFractionDigits: 6 })

      return `${degrees.format(cell.latitude)}, ${degrees.format(cell.longitude)}`
    }
    default:
      return ''
  }
})
</script>

<template>
  <span v-if="cell.kind === 'option'" class="record-cell__tag">{{ text }}</span>
  <span v-else-if="cell.kind === 'color'" class="record-cell__color">
    <span class="record-cell__swatch" :style="{ backgroundColor: cell.value }" aria-hidden="true" />
    <code>{{ text }}</code>
  </span>
  <AppTooltip v-else-if="cell.kind === 'links'" :text="summarizeLinks(cell.titles).full">
    <span class="record-cell__text" aria-hidden="true">{{ summarizeLinks(cell.titles).text }}</span>
    <span class="visually-hidden">{{ summarizeLinks(cell.titles).full }}</span>
  </AppTooltip>
  <span v-else-if="cell.kind === 'empty'" class="record-cell__none">
    <span aria-hidden="true">–</span>
    <span class="visually-hidden">{{ t('panel.records.noValue') }}</span>
  </span>
  <span v-else class="record-cell__text">{{ text }}</span>
</template>

<style lang="scss" scoped>
.record-cell {
  &__text {
    display: inline-block;
    max-width: 14rem;
    overflow: hidden;
    text-overflow: ellipsis;
    vertical-align: middle;
  }

  &__color {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
  }

  &__swatch {
    width: 0.875rem;
    height: 0.875rem;
    border-radius: 4px;
    box-shadow: inset 0 0 0 1px rgb(0 0 0 / 15%);
  }

  &__tag {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    background: var(--color-neutral-soft);
    border-radius: 5px;
  }

  &__none {
    color: var(--color-faint);
  }
}
</style>
