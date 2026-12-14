<script setup lang="ts">
import { computed } from 'vue'
import { relationModels } from '../content/relations'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import LinkInput from './LinkInput.vue'

/** The editor of a link to a path, a web address, or a record. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const models = computed(() => relationModels(props.field))
</script>

<template>
  <LinkInput
    :id="id"
    v-model="model"
    :label="field.label"
    :models="models"
    :described-by="describedBy"
    :invalid="invalid"
  />
</template>
