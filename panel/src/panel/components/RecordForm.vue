<script setup lang="ts">
import { computed, h, provide, type FunctionalComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTabs from '../../shared/components/AppTabs.vue'
import { blockFormKey } from '../content/blocks'
import { hiddenIds, withFailingShown } from '../content/conditions'
import { recordContextKey, withFieldValue } from '../content/recordContext'
import type { SlugSource } from '../editors/slugify'
import { isSection, itemsOf, layoutOf, sectionsHolding } from '../schema/layout'
import type { Field, LayoutItem, Model, Section } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { seoPageKey } from '../seo/seo'
import RecordField from './RecordField.vue'
import RecordFields from './RecordFields.vue'

/**
 * The fields of a record laid out by its model: fields and groups above the
 * tabs, then the tabs, each field with its value in the language shown.
 * Translated fields read and write `locale`; shared slugs are made from
 * their source in `primaryLocale`. The record editor and the drawer that
 * creates or edits a related record share it; each keeps its own values, language,
 * tab, open groups, and errors. Fields the person may not change
 * (`editable`) show their values read-only. Tabs and groups holding an
 * error or an unsaved change (`changes`) say so. Fields inside blocks, at
 * any depth, read their errors from the form (`blockFormKey`); SEO fields
 * read the record they describe (`seoPageKey`), and every field the record
 * itself (`recordContextKey`), for the actions packages add beside them
 * (`registries.fieldActions`). Fields and groups their
 * conditions hide in the language shown are left out, unless a field holds
 * an error, which then shows with it; so a hidden field's error never
 * marks a tab or group it cannot be seen in.
 */
const props = withDefaults(
  defineProps<{
    model: Model
    /** The language shown. */
    locale: string
    /** The language the record is named in, which shared slugs follow. */
    primaryLocale: string
    /** The record's languages (for a new record, those it starts with); the language shown by default. */
    locales?: readonly string[]
    /** The record's ID, or null while it is new. */
    recordId?: string | null
    /** Whether translated fields say which language they show. */
    showLocale: boolean
    /** Whether fields show their API names, to people who can change the schema. */
    showCodes: boolean
    /** Whether slugs still follow their source; once published, they change only on purpose. */
    follows: boolean
    /** Errors by key, such as `title` or `title.en`. */
    errors: Readonly<Record<string, string>>
    /** Keys of the values not saved yet, as errors are keyed. */
    changes?: readonly string[]
    fieldError: (key: string) => string | undefined
    /** Prefixes the IDs of the controls, so two forms on one page never share one. */
    idPrefix?: string
    /** Whether the person may change a field's value in the language shown; all by default. */
    editable?: (field: Field) => boolean
  }>(),
  {
    idPrefix: 'value',
    changes: () => [],
    editable: () => true,
    locales: undefined,
    recordId: null,
  },
)
const { schema } = useSchema()

const values = defineModel<Record<string, unknown>>({ required: true })
const activeTab = defineModel<string>('activeTab', { required: true })
const openGroups = defineModel<Set<string>>('openGroups', { required: true })

/** A value of `field` its editor cannot send yet, in the language shown, or null once it can. */
const emit = defineEmits<{ unreadable: [field: Field, code: string | null] }>()

const { t } = useI18n()

provide(blockFormKey, {
  errors: () => props.errors,
  fieldError: (key) => props.fieldError(key),
  showCodes: () => props.showCodes,
})
// SEO fields preview the record's page: its title in the language shown.
provide(seoPageKey, {
  model: () => props.model,
  values: () => values.value,
  locale: () => props.locale,
  primaryLocale: () => props.primaryLocale,
})
provide(recordContextKey, {
  model: () => props.model,
  recordId: () => props.recordId,
  locale: () => props.locale,
  locales: () => props.locales ?? [props.locale],
  values: () => values.value,
})

const layout = computed(() => layoutOf(props.model))
/** Fields and groups above the tabs. */
const topItems = computed(() => itemsOf(layout.value, null))
const tabs = computed(() =>
  layout.value.filter(
    (item): item is Section & { id: string } =>
      isSection(item) && item.kind === 'tab' && item.id !== undefined,
  ),
)
const hidden = computed(() =>
  withFailingShown(
    props.model,
    hiddenIds(props.model, values.value, props.locale, schema.value?.missingTypes),
    Object.keys(props.errors),
  ),
)
const invalidSections = computed(() =>
  sectionsHolding(layout.value, props.model.fields, Object.keys(props.errors)),
)
const changedSections = computed(() =>
  sectionsHolding(layout.value, props.model.fields, props.changes),
)
const tabOptions = computed(() =>
  tabs.value.map((tab) => ({
    value: tab.id,
    label: tab.label,
    invalid: invalidSections.value.has(tab.id),
    changed: changedSections.value.has(tab.id),
  })),
)

/** A translated field's values, by language; empty until it has any. */
function translations(field: Field): Record<string, unknown> {
  const value = values.value[field.apiKey]

  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {}
}

function valueOf(field: Field): unknown {
  return field.localized
    ? (translations(field)[props.locale] ?? null)
    : (values.value[field.apiKey] ?? null)
}

function setValue(field: Field, value: unknown): void {
  values.value = withFieldValue(values.value, field, props.locale, value)
}

/**
 * The text field a slug is made from, with its value: in the language shown
 * for a translated slug, otherwise in the primary language.
 */
function slugSource(field: Field): SlugSource | undefined {
  const source = props.model.fields.find((item) => item.id === field.settings.source)

  if (field.type !== 'slug' || !source) return undefined

  const value = source.localized
    ? translations(source)[field.localized ? props.locale : props.primaryLocale]
    : values.value[source.apiKey]

  return {
    label: source.label,
    value: typeof value === 'string' ? value : null,
    locale: props.locale,
    follows: props.follows,
  }
}

/**
 * Error of a field in the language shown, or of the field as a whole. A
 * value that does not match the field's pattern gets the pattern's own
 * description when it has one.
 */
function errorOf(field: Field): string | undefined {
  const localeKey = pathOf(field)
  const key = field.localized && props.errors[localeKey] !== undefined ? localeKey : field.apiKey
  const description = field.validations.pattern?.description

  return props.errors[key] === 'pattern' && description ? description : props.fieldError(key)
}

/** The error key of a field's value in the language shown, which the places inside its blocks extend. */
function pathOf(field: Field): string {
  return field.localized ? `${field.apiKey}.${props.locale}` : field.apiKey
}

function toggleGroup(id: string, open: boolean): void {
  const next = new Set(openGroups.value)

  if (open) next.add(id)
  else next.delete(id)

  openGroups.value = next
}

/** Fields and groups of one part of the form (above the tabs, or a tab). */
const FormPart: FunctionalComponent<{ items: readonly LayoutItem[] }> = (part) =>
  h(
    RecordFields,
    {
      items: part.items,
      fields: props.model.fields,
      hidden: hidden.value,
      openGroups: openGroups.value,
      invalidGroups: invalidSections.value,
      changedGroups: changedSections.value,
      onToggle: toggleGroup,
    },
    {
      field: ({ field }: { field: Field }) =>
        h(RecordField, {
          field,
          idPrefix: props.idPrefix,
          modelValue: valueOf(field),
          locale: field.localized && props.showLocale ? props.locale : undefined,
          code: props.showCodes ? field.apiKey : undefined,
          error: errorOf(field),
          source: slugSource(field),
          readonly: !props.editable(field),
          path: pathOf(field),
          'onUpdate:modelValue': (value: unknown) => setValue(field, value),
          onUnreadable: (code: string | null) => emit('unreadable', field, code),
        }),
    },
  )
</script>

<template>
  <FormPart v-if="topItems.length > 0" :items="topItems" />
  <AppTabs
    v-if="tabs.length > 0"
    v-model="activeTab"
    :tabs="tabOptions"
    :label="t('panel.records.tabs')"
  >
    <template v-for="tab in tabs" :key="tab.id" #[tab.id]>
      <FormPart :items="tab.items" />
    </template>
  </AppTabs>
  <p v-if="model.fields.length === 0" class="record-form__empty">
    {{ t('panel.records.noFields') }}
  </p>
</template>

<style lang="scss" scoped>
.record-form__empty {
  margin: 0;
  font-size: var(--text-s);
  color: var(--color-muted);
}
</style>
