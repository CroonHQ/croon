<script setup lang="ts">
import { computed } from 'vue'
import { relationModels } from '../content/relations'
import type { FieldEditorProps } from '../editors/fieldEditorProps'
import RelationInput from './RelationInput.vue'

/** The editor of a reference to one record or to several, of the models the field's settings name. */
const props = defineProps<FieldEditorProps>()
const model = defineModel<unknown>({ required: true })
defineEmits<{ unreadable: [code: string | null] }>()

const models = computed(() => relationModels(props.field))
</script>

<template>
  <RelationInput
    :id="id"
    v-model="model"
    :label="field.label"
    :models="models"
    :multiple="field.type === 'relations'"
    :described-by="describedBy"
  />
</template>
