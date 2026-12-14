<script setup lang="ts">
import { computed } from 'vue'
import { registries } from '../registries'
import type { Field, FieldTypeName } from '../schema/types'

/**
 * The settings of one field type that its variant does not fix (the
 * variant fixes a long text's format, whether a number is whole, and
 * whether a date has a time). It shows, in the order they registered, each
 * part of the field settings registry that applies to the field (the core's
 * and a package's alike), and each part emits a new `settings` object to
 * the field dialog when its setting changes.
 */
const props = defineProps<{
  type: FieldTypeName
  /** The other fields of the model, for settings that name one. */
  fields: readonly Field[]
  fieldError: (key: string) => string | undefined
}>()

const settings = defineModel<Record<string, unknown>>({ required: true })

const parts = computed(() =>
  registries.fieldSettings.all().filter((part) => part.appliesTo(props.type, settings.value)),
)
</script>

<template>
  <div v-if="parts.length > 0" class="field-settings">
    <component
      :is="part.component"
      v-for="part in parts"
      :key="part.name"
      v-model="settings"
      :type="type"
      :fields="fields"
      :field-error="fieldError"
    />
  </div>
</template>

<style lang="scss" scoped>
.field-settings {
  display: grid;
  gap: var(--space-m);
}
</style>
