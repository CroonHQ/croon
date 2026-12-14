<script setup lang="ts">
import { fieldEditorFor } from '../registries'
import type { FieldEditorProps } from '../editors/fieldEditorProps'

/**
 * The control for one value of a field: the editor the registry holds for
 * its type and for the editor its presentation chooses (a switch or a
 * checkbox for yes or no, a menu or buttons for a choice, a Markdown or
 * WYSIWYG editor for formatted long text, and so on). The core registers
 * its editors in `editors/fieldEditors.ts`; a package adds its own the same
 * way. Editors show the field's placeholder and the limits of its
 * validations; the server checks the rest. Values follow the API: dates as
 * `2026-11-14T09:30:00Z` (or `2026-11-14`), lists as arrays, and `null` for
 * no value.
 */
const props = defineProps<FieldEditorProps>()

const model = defineModel<unknown>({ required: true })

/** A value the editor cannot send yet (invalid JSON, half a location), or null once it can. */
const emit = defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <component
    :is="fieldEditorFor(props.field)?.component"
    :id="id"
    v-model="model"
    :field="field"
    :described-by="describedBy"
    :invalid="invalid"
    :source="source"
    :readonly="readonly"
    :path="path"
    @unreadable="emit('unreadable', $event)"
  />
</template>
