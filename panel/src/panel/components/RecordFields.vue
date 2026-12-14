<script setup lang="ts">
import { computed } from 'vue'
import { formEntries } from '../content/formEntries'
import type { Field, LayoutItem } from '../schema/types'
import CollapsibleSection from './CollapsibleSection.vue'
import FormGrid from './FormGrid.vue'
import FormGridItem from './FormGridItem.vue'

/**
 * Fields of the record editor in rows that wrap, each as wide as its
 * presentation says (the full width on narrow screens), and groups of fields
 * as disclosures that open and close; a group says when it holds an error
 * or unsaved changes. Fields and groups a condition hides are left out.
 * The control of each field comes from the `field` slot.
 */
const props = withDefaults(
  defineProps<{
    items: readonly LayoutItem[]
    fields: readonly Field[]
    /** IDs of the fields and groups their conditions hide, left out. */
    hidden?: ReadonlySet<string>
    /** IDs of the groups shown open. */
    openGroups: ReadonlySet<string>
    /** IDs of the groups holding a field with an error. */
    invalidGroups: ReadonlySet<string>
    /** IDs of the groups holding a field with unsaved changes. */
    changedGroups: ReadonlySet<string>
  }>(),
  { hidden: () => new Set() },
)

const emit = defineEmits<{ toggle: [id: string, open: boolean] }>()

defineSlots<{ field(props: { field: Field }): unknown }>()

const entries = computed(() => formEntries(props.items, props.fields, props.hidden))
</script>

<template>
  <FormGrid>
    <template v-for="entry in entries" :key="entry.key">
      <FormGridItem v-if="'field' in entry" :width="entry.field.presentation.width">
        <slot name="field" :field="entry.field" />
      </FormGridItem>
      <FormGridItem v-else>
        <CollapsibleSection
          :title="entry.group.label"
          :open="openGroups.has(entry.group.id)"
          :invalid="invalidGroups.has(entry.group.id)"
          :changed="changedGroups.has(entry.group.id)"
          @update:open="(open) => emit('toggle', entry.group.id, open)"
        >
          <FormGrid>
            <FormGridItem
              v-for="field in entry.fields"
              :key="field.id"
              :width="field.presentation.width"
            >
              <slot name="field" :field="field" />
            </FormGridItem>
          </FormGrid>
        </CollapsibleSection>
      </FormGridItem>
    </template>
  </FormGrid>
</template>
