<script setup lang="ts">
import { RotateCcw } from '@lucide/vue'
import type { Component } from 'vue'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import FormField from '../../shared/components/FormField.vue'
import MenuIconPicker from './MenuIconPicker.vue'
import { isPlainLabel, type EntryLook } from './menu'

/**
 * Edits a model's or the media library's entry in the menu being arranged,
 * as the folder dialog edits a folder: its label, such as "Pages" for the
 * model "Page", and its icon. The sidebar, the menu preview, and the
 * entry's page show them, while everything else keeps the entry's own name
 * (`name`) and icon (`defaultIcon`). An empty label, or "Use “Page”", goes
 * back to that name, and the Default tile to that icon. It changes the
 * editor's draft only; the editor saves the whole menu.
 */
const props = defineProps<{
  /** The entry's own name: the model's label, or the media library's. */
  name: string
  /** The icon of its kind, which it shows without one of its own. */
  defaultIcon: Component
  /** What the entry shows of its own now. */
  look: EntryLook
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ save: [look: EntryLook] }>()

const { t } = useI18n()
const label = ref('')
const icon = ref('')
const submitted = ref(false)
const error = computed(() =>
  submitted.value && !isPlainLabel(label.value.trim()) ? t('panel.menu.plainLabel') : undefined,
)

watch(open, (isOpen) => {
  if (!isOpen) return

  submitted.value = false
  label.value = props.look.label
  icon.value = props.look.icon
})

function save(): void {
  submitted.value = true

  if (error.value) return

  emit('save', { label: label.value.trim(), icon: icon.value })
  open.value = false
}
</script>

<template>
  <AppDialog v-model:open="open" :title="t('panel.menu.editEntry', { name })" width="m">
    <form class="entry-dialog" novalidate @submit.prevent="save">
      <FormField
        id="menu-entry-label"
        v-slot="{ describedBy }"
        :label="t('panel.menu.label')"
        :hint="t('panel.menu.entryLabelHint', { name })"
        :error="error"
      >
        <input
          id="menu-entry-label"
          v-model="label"
          :aria-describedby="describedBy"
          :placeholder="name"
          maxlength="100"
          autocomplete="off"
        />
      </FormField>
      <AppButton
        v-if="label.trim() !== ''"
        class="entry-dialog__own-name"
        variant="secondary"
        @click="label = ''"
      >
        <AppIcon :icon="RotateCcw" :size="14" />
        {{ t('panel.menu.useOwnName', { name }) }}
      </AppButton>
      <MenuIconPicker
        v-model="icon"
        name="menu-entry-icon"
        :default-label="t('panel.menu.defaultIcon')"
        :default-icon="defaultIcon"
      />
      <footer class="entry-dialog__actions">
        <AppButton type="submit">{{ t('panel.common.save') }}</AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.entry-dialog {
  display: grid;
  gap: var(--space-m);

  // Right under the label it clears, so the way back sits beside the name;
  // bordered, so it reads as a button before it is hovered.
  &__own-name {
    gap: var(--space-2xs);
    justify-self: start;
    margin-top: calc(var(--space-s) * -1);
  }

  &__actions {
    display: flex;
    justify-content: flex-end;
  }
}
</style>
