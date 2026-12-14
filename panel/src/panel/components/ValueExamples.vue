<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { exampleText, type MigrationExample } from '../schema/schemaApply'

/**
 * Values before and after a rewrite, one record each, as checks report them
 * (`examples`): a table of the record, which links to its editor in a new
 * tab, its value now, and the value it would have. When every record loses
 * its value, the table names that value alone. In a narrow dialog each
 * record stacks its values, labelled; the explicit roles keep it a table
 * for assistive technology then. The conversion and Apply changes dialogs
 * both show rewrites this way.
 */
const props = defineProps<{
  examples: readonly MigrationExample[]
  /** The address of a record's editor, by ID. */
  href: (id: string) => string
  /** What to call a record, by ID. */
  name: (id: string) => string
}>()

const { t } = useI18n()

const empty = computed(() => t('panel.schemaApply.emptyValue'))
const rows = computed(() =>
  props.examples.map((example) => ({
    id: example.id,
    from: exampleText(example.from, empty.value),
    to: exampleText(example.to, empty.value),
    lost: exampleText(example.to, '') === '',
  })),
)
const allLost = computed(() => rows.value.every((row) => row.lost))
const beforeLabel = computed(() =>
  t(allLost.value ? 'panel.schemaApply.exampleLost' : 'panel.schemaApply.exampleNow'),
)
</script>

<template>
  <div class="value-examples">
    <table class="value-examples__table" role="table">
      <caption class="value-examples__caption">
        {{
          t('panel.schemaApply.examplesTitle')
        }}
      </caption>
      <thead class="value-examples__head" role="rowgroup">
        <tr role="row">
          <th scope="col" role="columnheader">{{ t('panel.schemaApply.exampleRecord') }}</th>
          <th scope="col" role="columnheader">{{ beforeLabel }}</th>
          <th v-if="!allLost" scope="col" role="columnheader">
            {{ t('panel.schemaApply.exampleAfter') }}
          </th>
        </tr>
      </thead>
      <tbody role="rowgroup">
        <tr v-for="row in rows" :key="row.id" class="value-examples__row" role="row">
          <th scope="row" role="rowheader">
            <a
              :href="href(row.id)"
              :aria-label="t('panel.conversion.openRecord', { name: name(row.id) })"
              target="_blank"
              rel="noopener"
              >{{ name(row.id) }}</a
            >
          </th>
          <td role="cell">
            <span class="value-examples__label" aria-hidden="true">{{ beforeLabel }}</span>
            <span class="value-examples__value">{{ row.from }}</span>
          </td>
          <td v-if="!allLost" role="cell">
            <span class="value-examples__label" aria-hidden="true">{{
              t('panel.schemaApply.exampleAfter')
            }}</span>
            <span
              class="value-examples__value"
              :class="{ 'value-examples__value--empty': row.lost }"
              >{{ row.to }}</span
            >
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style lang="scss" scoped>
.value-examples {
  container-type: inline-size;

  &__table {
    width: 100%;
    font-size: var(--text-s);
    table-layout: fixed;
    border-collapse: collapse;

    th,
    td {
      padding: var(--space-2xs) var(--space-s) var(--space-2xs) 0;
      font-weight: inherit;
      text-align: left;
      vertical-align: top;
      overflow-wrap: anywhere;
    }
  }

  &__caption {
    padding-bottom: var(--space-2xs);
    font-size: var(--text-hint);
    color: var(--color-muted);
    text-align: left;
  }

  &__head {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__row {
    border-top: 1px solid var(--color-border);
  }

  // A value keeps its line breaks, so a text joined into one line shows the change.
  &__value {
    white-space: pre-wrap;

    &--empty {
      color: var(--color-muted);
    }
  }

  &__label {
    display: none;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  @container (width < 26rem) {
    &__table,
    &__caption,
    &__table tbody,
    &__row,
    &__table tbody th,
    &__table td {
      display: block;
    }

    // Out of sight, as each value has its label, but still the table's headers.
    &__head {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
    }

    &__row {
      padding: var(--space-2xs) 0;
    }

    &__label {
      display: block;
    }
  }
}
</style>
