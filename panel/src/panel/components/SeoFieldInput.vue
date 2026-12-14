<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import SeoInput from './SeoInput.vue'

/** The editor of the SEO of a page: its parts, with a preview of the page. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <SeoInput
    :id="id"
    v-model="model"
    :field="field"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
