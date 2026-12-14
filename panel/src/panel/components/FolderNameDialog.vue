<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import FormField from '../../shared/components/FormField.vue'

/**
 * Names a new folder of the media library or renames one: a single name,
 * starting from `initial`. `error` explains why the server refused the
 * last name, and the dialog stays open to change it.
 */
const props = defineProps<{
  title: string
  action: string
  initial: string
  busy: boolean
  error?: string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ save: [name: string] }>()
const { t } = useI18n()
const name = ref('')

watch(open, (isOpen) => {
  if (isOpen) name.value = props.initial
})
</script>

<template>
  <AppDialog v-model:open="open" width="s" :title="title" :locked="busy">
    <form class="folder-name" novalidate @submit.prevent="emit('save', name)">
      <FormField id="folder-name" :label="t('panel.media.folders.name')" :error="error" required>
        <template #default="{ describedBy }">
          <input
            id="folder-name"
            v-model="name"
            type="text"
            maxlength="100"
            autocomplete="off"
            :aria-invalid="error ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
      </FormField>
      <footer class="folder-name__actions">
        <AppButton variant="secondary" :disabled="busy" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="busy" :disabled="name.trim() === ''">
          {{ action }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.folder-name {
  display: grid;
  gap: var(--space-m);

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
