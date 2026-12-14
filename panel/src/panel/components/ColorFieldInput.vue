<script setup lang="ts">
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import ColorInput from './ColorInput.vue'

/** The editor of a colour: with an opacity when the field's settings ask for one. */
defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()
</script>

<template>
  <ColorInput
    :id="id"
    v-model="model"
    :alpha="field.settings.alpha === true"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
