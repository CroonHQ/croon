<script setup lang="ts">
import { Search } from '@lucide/vue'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import FormField from '../../shared/components/FormField.vue'
import { useSession } from '../auth/session'
import {
  FILTER_STATUSES,
  filterTargets,
  isComplete,
  operatorsFor,
  optionsOf,
  valueCountOf,
  type FilterOperator,
  type FilterTarget,
  type RecordFilter,
} from '../content/recordFilters'
import { recordTitle } from '../content/recordTitle'
import { relationModels } from '../content/relations'
import type { EditorRecord } from '../content/types'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import FilterDialog from './FilterDialog.vue'
import RecordPickerDialog from './RecordPickerDialog.vue'

/**
 * Adds one filter to a record list, in a `FilterDialog`: what to filter by (the status,
 * whether records are samples while the model has any, when they were
 * created or last changed, or a field whose values filter),
 * an operator that fits it, and its value, with a native control for each
 * (a text or number field, a day, the field's options, or a record chosen
 * with the record picker). Adding a filter on something already filtered
 * replaces that filter, which the dialog says beforehand. Every control
 * is labelled and native, so it works from the keyboard.
 */
const props = defineProps<{
  model: Model
  /** The keys already filtered, to say when adding replaces a filter. */
  filtered: readonly string[]
  /** Whether the model has sample records, which can then be told apart. */
  samples: boolean
  /** Offers only the model's fields, as the Content API filters. */
  fieldsOnly?: boolean
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ add: [filter: RecordFilter] }>()

const { t } = useI18n()
const schema = useSchema()
const session = useSession()

const targets = computed(() =>
  filterTargets(props.model).filter(
    (item) => (item.kind !== 'sample' || props.samples) && (item.field || !props.fieldsOnly),
  ),
)
const key = ref('')
const operator = ref<FilterOperator>('is')
const first = ref('')
const second = ref('')
const chosen = ref<string[]>([])
/** The record chosen for a relation filter, with its title. */
const record = ref<{ id: string; title: string } | null>(null)
const picking = ref(false)

const target = computed<FilterTarget | undefined>(() =>
  targets.value.find((item) => item.key === key.value),
)
const operators = computed(() => (target.value ? operatorsFor(target.value.kind) : []))
const count = computed(() => valueCountOf(operator.value))
const options = computed(() => optionsOf(target.value?.field))
/** The models whose records a relation filter can name, those the person may read. */
const pickerModels = computed(() =>
  relationModels(target.value?.field ?? { settings: {} }).flatMap((modelId) => {
    const found = schema.modelById(modelId)

    return found && session.canContent(found.id, 'read') ? [found] : []
  }),
)
const control = computed(() => {
  switch (target.value?.kind) {
    case 'status':
      return 'status'
    case 'number':
      return 'number'
    case 'date':
    case 'recordDate':
      return 'date'
    case 'select':
    case 'multiSelect':
      return 'options'
    case 'relation':
    case 'relations':
      return 'record'
    default:
      return 'text'
  }
})

const filter = computed<RecordFilter>(() => {
  const value = (() => {
    switch (count.value) {
      case 'none':
        return ''
      case 'two':
        return `${first.value},${second.value}`
      case 'many':
        return chosen.value.join(',')
      default:
        return control.value === 'record' ? (record.value?.id ?? '') : first.value
    }
  })()

  return { key: key.value, operator: operator.value, value }
})
const complete = computed(
  () => target.value !== undefined && isComplete(filter.value, target.value),
)

/** What a target is called: a record property, or the field's label. */
function targetLabel(item: FilterTarget): string {
  return item.field ? item.field.label : t(`panel.records.filters.targets.${item.key}`)
}

watch(open, (isOpen) => {
  if (!isOpen) return

  key.value = targets.value[0]?.key ?? ''
  reset()
})

// Another target starts over with its first operator and no value.
watch(key, () => reset())

function reset(): void {
  operator.value = operators.value[0] ?? 'is'
  first.value = control.value === 'status' ? FILTER_STATUSES[0] : ''
  second.value = ''
  chosen.value = []
  record.value = null
}

/**
 * What an input holds, as text: `v-model` would turn a number field's
 * value into a number, and values are kept as the address writes them.
 */
function inputText(event: Event): string {
  return (event.target as HTMLInputElement).value
}

function toggleOption(value: string, checked: boolean): void {
  chosen.value = checked
    ? options.value
        .map((option) => option.value)
        .filter((item) => item === value || chosen.value.includes(item))
    : chosen.value.filter((item) => item !== value)
}

function pick(records: EditorRecord[]): void {
  const picked = records[0]
  const pickedModel = picked ? schema.modelById(picked.model) : undefined

  if (!picked) return

  record.value = {
    id: picked.id,
    title:
      (pickedModel && recordTitle(picked, pickedModel, schema.localeCodes.value[0] ?? 'en')) ||
      t('panel.records.untitled'),
  }
}
</script>

<template>
  <FilterDialog
    v-model:open="open"
    :complete="complete"
    :replaces="filtered.includes(key) ? (target ? targetLabel(target) : key) : ''"
    @add="emit('add', filter)"
  >
    <FormField id="record-filter-target" :label="t('panel.records.filters.target')">
      <select id="record-filter-target" v-model="key">
        <option v-for="item in targets" :key="item.key" :value="item.key">
          {{ targetLabel(item) }}
        </option>
      </select>
    </FormField>
    <FormField
      v-if="operators.length > 1"
      id="record-filter-operator"
      :label="t('panel.records.filters.operator')"
    >
      <select id="record-filter-operator" v-model="operator">
        <option v-for="item in operators" :key="item" :value="item">
          {{ t(`panel.records.filters.operators.${item}`) }}
        </option>
      </select>
    </FormField>

    <template v-if="count !== 'none'">
      <FormField
        v-if="control === 'status'"
        id="record-filter-value"
        :label="t('panel.records.filters.value')"
      >
        <select id="record-filter-value" v-model="first">
          <option v-for="status in FILTER_STATUSES" :key="status" :value="status">
            {{ t(`panel.records.filters.statuses.${status}`) }}
          </option>
        </select>
      </FormField>
      <FormField
        v-else-if="control === 'options'"
        id="record-filter-value"
        :label="t('panel.records.filters.value')"
        group
      >
        <fieldset
          id="record-filter-value"
          class="record-filter__options"
          aria-labelledby="record-filter-value-label"
        >
          <label v-for="option in options" :key="option.value" class="record-filter__option">
            <input
              type="checkbox"
              :checked="chosen.includes(option.value)"
              @change="toggleOption(option.value, ($event.target as HTMLInputElement).checked)"
            />
            {{ option.label }}
          </label>
        </fieldset>
      </FormField>
      <FormField
        v-else-if="control === 'record'"
        id="record-filter-value"
        :label="t('panel.records.filters.value')"
        group
      >
        <div
          id="record-filter-value"
          class="record-filter__record"
          role="group"
          aria-labelledby="record-filter-value-label"
        >
          <span class="record-filter__record-title">
            {{ record?.title ?? t('panel.records.filters.noRecord') }}
          </span>
          <AppButton
            variant="secondary"
            :disabled="pickerModels.length === 0"
            @click="picking = true"
          >
            <AppIcon :icon="Search" />
            {{
              record
                ? t('panel.records.filters.changeRecord')
                : t('panel.records.filters.chooseRecord')
            }}
          </AppButton>
        </div>
      </FormField>
      <div v-else-if="count === 'two'" class="record-filter__range">
        <FormField id="record-filter-from" :label="t('panel.records.filters.from')">
          <input
            id="record-filter-from"
            :value="first"
            :type="control === 'text' ? 'text' : control"
            :step="control === 'number' ? 'any' : undefined"
            @input="first = inputText($event)"
          />
        </FormField>
        <FormField id="record-filter-to" :label="t('panel.records.filters.to')">
          <input
            id="record-filter-to"
            :value="second"
            :type="control === 'text' ? 'text' : control"
            :step="control === 'number' ? 'any' : undefined"
            @input="second = inputText($event)"
          />
        </FormField>
      </div>
      <FormField v-else id="record-filter-value" :label="t('panel.records.filters.value')">
        <input
          id="record-filter-value"
          :value="first"
          :type="control === 'text' ? 'text' : control"
          :step="control === 'number' ? 'any' : undefined"
          autocomplete="off"
          @input="first = inputText($event)"
        />
      </FormField>
    </template>
    <template #outside>
      <RecordPickerDialog
        v-model:open="picking"
        :models="pickerModels"
        :exclude="[]"
        :multiple="false"
        :field-label="target?.field?.label ?? ''"
        @pick="pick"
      />
    </template>
  </FilterDialog>
</template>

<style lang="scss" scoped>
.record-filter {
  &__range {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--space-s);
  }

  &__options {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs) var(--space-m);
    margin: 0;
    padding: var(--space-xs) 0;
    border: 0;
  }

  &__option {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__record {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
  }

  &__record-title {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    font-size: var(--text-s);
    white-space: nowrap;
  }
}
</style>
