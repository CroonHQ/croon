<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import {
  filterTargets,
  optionsOf,
  valueCountOf,
  type FilterTarget,
  type RecordFilter,
} from '../content/recordFilters'
import { recordTitle } from '../content/recordTitle'
import type { EditorRecord } from '../content/types'
import { useDateFormat } from '../preferences/usePreferences'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import FilterChips, { type FilterChip } from './FilterChips.vue'

/**
 * The filters of a record list as `FilterChips` (what, how, and the
 * value: "Price is between 10 and 20"), each with a button that removes
 * it, and Clear all. A filter on a record names that record by its title,
 * read from the server, or as a record the person cannot see.
 */
const props = defineProps<{
  model: Model
  filters: readonly RecordFilter[]
}>()

const emit = defineEmits<{ remove: [key: string]; clear: [] }>()

const { t } = useI18n()
const schema = useSchema()
const dates = useDateFormat()

/** Titles of the records filters name, by ID; null for one the person cannot read. */
const titles = ref<Record<string, string | null>>({})
const targets = computed(() => new Map(filterTargets(props.model).map((item) => [item.key, item])))

watch(
  () => props.filters,
  async (filters) => {
    const ids = filters
      .filter((filter) =>
        ['relation', 'relations'].includes(targets.value.get(filter.key)?.kind ?? ''),
      )
      .map((filter) => filter.value)
      .filter((id) => id !== '' && !(id in titles.value))

    for (const id of ids) {
      try {
        const { record } = await operation<{ record: EditorRecord }>('records.get', { id })
        const owner = schema.modelById(record.model)

        titles.value = {
          ...titles.value,
          [id]:
            (owner && recordTitle(record, owner, schema.localeCodes.value[0] ?? 'en')) ||
            t('panel.records.untitled'),
        }
      } catch {
        titles.value = { ...titles.value, [id]: null }
      }
    }
  },
  { immediate: true },
)

function targetLabel(target: FilterTarget | undefined, key: string): string {
  if (!target) return key

  return target.field ? target.field.label : t(`panel.records.filters.targets.${target.key}`)
}

/** One value as the chip shows it. */
function valueText(target: FilterTarget | undefined, value: string): string {
  switch (target?.kind) {
    case 'status':
      return t(`panel.records.filters.statuses.${value}`)
    case 'date':
    case 'recordDate':
      return dates.calendarDate(value)
    case 'select':
    case 'multiSelect':
      return optionsOf(target.field).find((option) => option.value === value)?.label ?? value
    case 'relation':
    case 'relations': {
      const title = titles.value[value]

      return title === null ? t('panel.relations.hidden') : (title ?? '…')
    }
    default:
      return value
  }
}

const chips = computed<FilterChip[]>(() =>
  props.filters.map((filter) => {
    const target = targets.value.get(filter.key)
    const count = valueCountOf(filter.operator)
    const values =
      count === 'none' ? [] : count === 'one' ? [filter.value] : filter.value.split(',')
    const shown = values.map((value) => valueText(target, value))

    return {
      key: filter.key,
      label: targetLabel(target, filter.key),
      condition: t(`panel.records.filters.operators.${filter.operator}`),
      value:
        count === 'two'
          ? t('panel.records.filters.range', { from: shown[0], to: shown[1] })
          : shown.join(', '),
    }
  }),
)
</script>

<template>
  <FilterChips :chips="chips" @remove="(key) => emit('remove', key)" @clear="emit('clear')" />
</template>
