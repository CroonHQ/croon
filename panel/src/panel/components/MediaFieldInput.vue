<script setup lang="ts">
import { computed } from 'vue'
import { fieldExtensions, fieldKinds, refusedTypesFor } from '../media/assets'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import MediaInput from './MediaInput.vue'

/** The editor of one asset or a gallery of them, chosen from the library as the field's settings say. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const kinds = computed(() => fieldKinds(props.field))
const refusedTypes = computed(() => refusedTypesFor(props.field))
const extensions = computed(() => fieldExtensions(props.field))
const aspectRatio = computed(() =>
  typeof props.field.settings.aspectRatio === 'string'
    ? props.field.settings.aspectRatio
    : undefined,
)
</script>

<template>
  <MediaInput
    :id="id"
    v-model="model"
    :label="field.label"
    :kinds="kinds"
    :multiple="field.type === 'gallery'"
    :refused-types="refusedTypes"
    :extensions="extensions"
    :aspect-ratio="aspectRatio"
    :described-by="describedBy"
  />
</template>
