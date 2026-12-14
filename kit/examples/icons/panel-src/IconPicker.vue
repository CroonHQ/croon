<script setup lang="ts">
import { SelectInput, type FieldEditorProps } from '@croon/panel'
import { computed } from 'vue'
import IconPreview from './IconPreview.vue'
import { useIcons, type IconValue } from './icons'

/**
 * The editor of an icon field: a choice among the set's icons by label,
 * with the chosen one drawn beside it. The value keeps the icon's markup,
 * so a field holding an icon since removed from the set still shows it.
 */
const props = defineProps<FieldEditorProps>()
const value = defineModel<IconValue | null>({ required: true })

const { icons, settings } = useIcons()

const options = computed(() => {
  const listed = (icons.value ?? []).map((icon) => ({ value: icon.name, label: icon.label }))
  const current = value.value

  return current === null || listed.some((option) => option.value === current.name)
    ? listed
    : [{ value: current.name, label: current.name }, ...listed]
})

const chosen = computed({
  get: () => value.value?.name ?? null,
  set: (name: string | null) => {
    const icon = icons.value?.find((item) => item.name === name)
    value.value = icon === undefined ? null : { name: icon.name, svg: icon.svg }
  },
})
</script>

<template>
  <div class="icon-picker">
    <SelectInput
      :id="props.id"
      v-model="chosen"
      :options="options"
      :described-by="props.describedBy"
      :invalid="props.invalid"
      :required="props.field.required"
    />
    <IconPreview v-if="value" :svg="value.svg" :size="settings.previewSize" />
  </div>
</template>

<style lang="scss" scoped>
.icon-picker {
  display: flex;
  gap: var(--space-m);
  align-items: center;
}
</style>
