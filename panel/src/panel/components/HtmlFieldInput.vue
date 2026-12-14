<script setup lang="ts">
import { computed } from 'vue'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import { DEFAULT_TOOLBAR, type ToolbarOption } from '../schema/types'
import HtmlInput from './HtmlInput.vue'

/** The editor of a long text written in a WYSIWYG editor, with the toolbar the field chooses. */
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
  <HtmlInput
    :id="id"
    v-model="model"
    :label="field.label"
    :toolbar="toolbar"
    :described-by="describedBy"
    :invalid="invalid"
    :readonly="readonly"
  />
</template>
