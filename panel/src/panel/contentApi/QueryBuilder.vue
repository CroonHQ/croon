<script setup lang="ts">
import { Plus } from '@lucide/vue'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import RecordFilterChips from '../components/RecordFilterChips.vue'
import RecordFilterDialog from '../components/RecordFilterDialog.vue'
import { addFilter, filterTargets } from '../content/recordFilters'
import type { Field, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import {
  hasManualOrder,
  includableFields,
  MAXIMUM_LIMIT,
  otherPublicLocales,
  servedFields,
  servesImages,
  SORT_DATES,
  SORT_POSITION,
  sortableFields,
  type ContentQuery,
} from './contentQuery'
import FieldChoice from './FieldChoice.vue'
import OptionList from './OptionList.vue'
import QueryRow from './QueryRow.vue'

/**
 * A Content API query on one model, a button per part: language, fields,
 * filters (the ones of record lists, on fields only), order, limit,
 * relations to include, and image placeholders. Each says what is chosen
 * and drops its controls down. It shows only when the model has something
 * to choose, and a singleton has no list to narrow.
 * The query is always one the API takes: a limit out of range stays in its
 * field, with its error, and never reaches it.
 */
const props = defineProps<{ model: Model }>()

const query = defineModel<ContentQuery>({ required: true })

const { t } = useI18n()
const schema = useSchema()

const filtersOpen = ref(false)
const limitText = ref('')

const isList = computed(() => props.model.kind !== 'singleton')
const locales = computed(() => schema.schema.value?.locales ?? [])
const otherLocales = computed(() => otherPublicLocales(locales.value))
const primaryLocaleName = computed(() =>
  t('panel.apiExamples.primaryLanguage', { name: locales.value[0]?.name ?? '' }),
)
const localeOptions = computed(() => [
  { value: '', label: primaryLocaleName.value },
  ...otherLocales.value.map((locale) => ({ value: locale.code, label: locale.name })),
])
const directions = computed(() => [
  { value: 'asc', label: t('panel.apiExamples.ascending') },
  { value: 'desc', label: t('panel.apiExamples.descending') },
])
const sortOptions = computed(() => [
  { value: '', label: t('panel.apiExamples.defaultOrder') },
  ...(hasManualOrder(props.model)
    ? [{ value: SORT_POSITION, label: t('panel.apiExamples.position') }]
    : []),
  ...SORT_DATES.map((date) => ({ value: date, label: t(`panel.apiExamples.dates.${date}`) })),
  ...sortableFields(props.model).map((field) => ({ value: field.apiKey, label: field.label })),
])
const fields = computed(() => servedFields(props.model))
const canFilter = computed(() => filterTargets(props.model).some((target) => target.field))
/** Relations of fields the query leaves out would not be served. */
const includable = computed(() => {
  const chosen = fields.value.filter((field) => query.value.fields.includes(field.apiKey))

  return includableFields(props.model).filter(
    (field) => chosen.length === 0 || chosen.includes(field),
  )
})
const limitIsValid = computed(() => {
  const limit = Number(limitText.value)

  return (
    /^\d+$/.test(limitText.value) && Number.isInteger(limit) && limit >= 1 && limit <= MAXIMUM_LIMIT
  )
})

const localeName = computed(
  () =>
    otherLocales.value.find((locale) => locale.code === query.value.locale)?.name ??
    primaryLocaleName.value,
)
const sortName = computed(() => {
  const { sort, descending } = query.value

  if (sort === '') return t('panel.apiExamples.defaultOrder')

  const name = sortOptions.value.find((option) => option.value === sort)?.label ?? sort
  const direction = t(`panel.apiExamples.${descending ? 'descending' : 'ascending'}`)

  return `${name} · ${direction}`
})

// What was typed gives way to the limit of the query, such as another one to start from.
watch(query, resetLimit, { immediate: true })

function resetLimit(): void {
  limitText.value = String(query.value.limit)
}

/** The labels of the fields chosen, in the model's order, or `none` without any. */
function names(from: readonly Field[], chosen: readonly string[], none: string): string {
  const labels = from.filter((field) => chosen.includes(field.apiKey)).map((field) => field.label)

  return labels.length > 0 ? labels.join(', ') : none
}

function change(changes: Partial<ContentQuery>): void {
  query.value = { ...query.value, ...changes }
}

function typeLimit(event: Event): void {
  limitText.value = (event.target as HTMLInputElement).value.trim()

  if (limitIsValid.value) change({ limit: Number(limitText.value) })
}
</script>

<template>
  <div class="query-builder">
    <QueryRow
      v-if="otherLocales.length > 0"
      :label="t('panel.apiExamples.language')"
      :value="localeName"
    >
      <OptionList
        name="query-language"
        :label="t('panel.apiExamples.language')"
        :options="localeOptions"
        :model-value="query.locale"
        @update:model-value="(value) => change({ locale: value })"
      />
    </QueryRow>

    <QueryRow
      v-if="fields.length > 0"
      :label="t('panel.apiExamples.fields')"
      :value="names(fields, query.fields, t('panel.apiExamples.allFields'))"
      wide
    >
      <FieldChoice
        :model-value="query.fields"
        :fields="fields"
        :label="t('panel.apiExamples.fields')"
        :all-label="t('panel.apiExamples.allFields')"
        @update:model-value="(value) => change({ fields: value })"
      />
    </QueryRow>

    <template v-if="isList">
      <QueryRow
        v-if="canFilter"
        :label="t('panel.filters.label')"
        :value="
          names(
            fields,
            query.filters.map((filter) => filter.key),
            t('panel.common.none'),
          )
        "
      >
        <RecordFilterChips
          v-if="query.filters.length > 0"
          :model="model"
          :filters="query.filters"
          @remove="
            (key) => change({ filters: query.filters.filter((filter) => filter.key !== key) })
          "
          @clear="change({ filters: [] })"
        />
        <AppButton class="query-builder__add" variant="secondary" @click="filtersOpen = true">
          <AppIcon :icon="Plus" />
          {{ t('panel.filters.add') }}
        </AppButton>
        <p class="query-builder__hint">{{ t('panel.apiExamples.moreOperators') }}</p>
      </QueryRow>

      <QueryRow :label="t('panel.apiExamples.sortBy')" :value="sortName">
        <template v-if="query.sort !== ''">
          <p class="query-builder__hint">{{ t('panel.apiExamples.sortHint') }}</p>
          <SegmentedControl
            name="query-direction"
            :label="t('panel.apiExamples.direction')"
            :options="directions"
            :model-value="query.descending ? 'desc' : 'asc'"
            @update:model-value="(value) => change({ descending: value === 'desc' })"
          />
        </template>
        <OptionList
          name="query-sort"
          :label="t('panel.apiExamples.sortBy')"
          :options="sortOptions"
          :model-value="query.sort"
          @update:model-value="(value) => change({ sort: value })"
        />
      </QueryRow>

      <QueryRow
        :label="t('panel.apiExamples.limit')"
        :value="String(query.limit)"
        @toggle="resetLimit"
      >
        <input
          class="query-builder__input"
          type="text"
          inputmode="numeric"
          autocomplete="off"
          :value="limitText"
          :aria-label="t('panel.apiExamples.limit')"
          :aria-invalid="!limitIsValid || undefined"
          aria-describedby="query-limit-hint"
          @input="typeLimit"
        />
        <p
          id="query-limit-hint"
          role="status"
          class="query-builder__hint"
          :class="{ 'query-builder__hint--error': !limitIsValid }"
        >
          {{
            limitIsValid
              ? t('panel.apiExamples.limitHint')
              : t('panel.apiExamples.limitError', { maximum: MAXIMUM_LIMIT })
          }}
        </p>
      </QueryRow>
    </template>

    <QueryRow
      v-if="includable.length > 0"
      :label="t('panel.apiExamples.include')"
      :value="names(includable, query.include, t('panel.common.none'))"
    >
      <FieldChoice
        :model-value="query.include"
        :fields="includable"
        :label="t('panel.apiExamples.include')"
        @update:model-value="(value) => change({ include: value })"
      />
      <p class="query-builder__hint">{{ t('panel.apiExamples.includeHint') }}</p>
    </QueryRow>

    <QueryRow
      v-if="servesImages(model)"
      :label="t('panel.apiExamples.placeholders')"
      :value="query.placeholders ? t('panel.common.yes') : t('panel.common.no')"
    >
      <AppSwitch
        :model-value="query.placeholders"
        :aria-label="t('panel.apiExamples.placeholders')"
        aria-describedby="query-placeholders-hint"
        @update:model-value="(value) => change({ placeholders: value })"
      />
      <p id="query-placeholders-hint" class="query-builder__hint">
        {{ t('panel.apiExamples.placeholdersHint') }}
      </p>
    </QueryRow>

    <RecordFilterDialog
      v-if="isList"
      v-model:open="filtersOpen"
      :model="model"
      :filtered="query.filters.map((filter) => filter.key)"
      :samples="false"
      fields-only
      @add="(filter) => change({ filters: addFilter(query.filters, filter) })"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.query-builder {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
  gap: 1px;
  min-width: 0;
  overflow: hidden;
  container-type: inline-size;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);

  &__input {
    @include text-control;
  }

  &__add {
    justify-self: start;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);

    &--error {
      color: var(--color-danger);
    }
  }
}
</style>
