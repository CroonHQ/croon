<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import type { AssetFolder } from '../media/types'

/**
 * Chooses where files or a folder move: the library's root or one of its
 * folders, as a tree of radio buttons, so it works by keyboard and on
 * phones, where dragging does not. `allowed` says which places may be
 * chosen (not where they already are, not inside a folder being moved);
 * `error` explains why the last move was refused.
 */
const props = defineProps<{
  title: string
  folders: readonly AssetFolder[]
  allowed: (folderId: string | null) => boolean
  busy: boolean
  error?: string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ choose: [folderId: string | null] }>()
const { t } = useI18n()
/** The chosen place: a folder ID, `''` for the root, null before any choice. */
const chosen = ref<string | null>(null)

watch(open, (isOpen) => {
  if (isOpen) chosen.value = null
})

function submit(): void {
  if (chosen.value === null) return

  emit('choose', chosen.value === '' ? null : chosen.value)
}
</script>

<template>
  <AppDialog v-model:open="open" width="s" :title="title" :locked="busy">
    <form class="folder-picker" novalidate @submit.prevent="submit">
      <p v-if="error" class="folder-picker__error" role="alert">{{ error }}</p>
      <fieldset class="folder-picker__places">
        <legend class="visually-hidden">{{ t('panel.media.folders.destination') }}</legend>
        <label
          class="folder-picker__place"
          :class="{ 'folder-picker__place--disabled': !allowed(null) }"
        >
          <input
            v-model="chosen"
            type="radio"
            name="folder-picker"
            value=""
            :disabled="!allowed(null)"
          />
          {{ t('panel.media.folders.root') }}
        </label>
        <label
          v-for="folder in props.folders"
          :key="folder.id"
          class="folder-picker__place"
          :class="{ 'folder-picker__place--disabled': !allowed(folder.id) }"
          :style="{ paddingLeft: `calc(var(--space-s) + ${folder.depth} * 1.25rem)` }"
        >
          <input
            v-model="chosen"
            type="radio"
            name="folder-picker"
            :value="folder.id"
            :disabled="!allowed(folder.id)"
          />
          {{ folder.name }}
        </label>
      </fieldset>

      <footer class="folder-picker__actions">
        <AppButton variant="secondary" :disabled="busy" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="busy" :disabled="chosen === null">
          {{ t('panel.media.folders.moveHere') }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.folder-picker {
  display: grid;
  gap: var(--space-m);

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__places {
    display: grid;
    max-height: min(24rem, 50vh);
    overflow-y: auto;
    margin: 0;
    padding: var(--space-2xs) 0;
    border: 1px solid var(--color-border);
    border-radius: var(--radius);
  }

  &__place {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 2.25rem;
    padding: 0 var(--space-s);
    font-size: var(--text-s);
    cursor: pointer;

    &:hover:not(&--disabled) {
      background: var(--color-hover);
    }

    &--disabled {
      color: var(--color-faint);
      cursor: default;
    }
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
