<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import { DEFAULT_TOOLBAR, type ToolbarOption } from '../schema/types'
import MarkdownInput from './MarkdownInput.vue'

/** The editor of a long text written in Markdown, with the toolbar and the limits the field chooses. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const toolbar = computed(() =>
  Array.isArray(props.field.settings.toolbar)
    ? (props.field.settings.toolbar as ToolbarOption[])
    : DEFAULT_TOOLBAR,
)
</script>

<template>
  <MarkdownInput
    :id="id"
    v-model="model"
    :label="field.label"
    :toolbar="toolbar"
    :placeholder="field.presentation.placeholder || undefined"
    :described-by="describedBy"
    :invalid="invalid"
    :maxlength="field.validations.length?.max"
  />
</template>
