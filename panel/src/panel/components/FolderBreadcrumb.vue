<script setup lang="ts">
import { ChevronRight } from '@lucide/vue'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import type { AssetFolder } from '../media/types'

/**
 * Where the media library is: the root, then each folder down to the one
 * open (`trail`), the last one current. Earlier steps open their folder
 * (`open`, null for the root) and take what is dropped on them when
 * `canDrop` accepts it (`drop`), so a file moves up a level by drag. The
 * media library shows it only inside a folder, where it says something.
 */
const props = withDefaults(
  defineProps<{
    trail: readonly AssetFolder[]
    canDrop?: (folderId: string | null) => boolean
  }>(),
  { canDrop: () => false },
)

const emit = defineEmits<{ open: [folderId: string | null]; drop: [folderId: string | null] }>()
const { t } = useI18n()
/** The step something is dragged over: a folder ID, `''` for the root. */
const over = ref<string | null>(null)

function key(folderId: string | null): string {
  return folderId ?? ''
}

function dragOver(event: DragEvent, folderId: string | null): void {
  if (!props.canDrop(folderId)) return

  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
  over.value = key(folderId)
}

function drop(event: DragEvent, folderId: string | null): void {
  over.value = null

  if (!props.canDrop(folderId)) return

  event.preventDefault()
  emit('drop', folderId)
}
</script>

<template>
  <nav class="folder-breadcrumb" :aria-label="t('panel.media.folders.breadcrumb')">
    <ol class="folder-breadcrumb__list">
      <li
        v-for="(step, index) in [null, ...trail]"
        :key="key(step?.id ?? null)"
        class="folder-breadcrumb__step"
      >
        <AppIcon v-if="index > 0" class="folder-breadcrumb__separator" :icon="ChevronRight" />
        <span v-if="index === trail.length" class="folder-breadcrumb__current" aria-current="page">
          {{ step?.name ?? t('panel.media.folders.root') }}
        </span>
        <button
          v-else
          type="button"
          class="folder-breadcrumb__link"
          :class="{ 'folder-breadcrumb__link--over': over === key(step?.id ?? null) }"
          @click="emit('open', step?.id ?? null)"
          @dragover="dragOver($event, step?.id ?? null)"
          @dragleave="over = null"
          @drop="drop($event, step?.id ?? null)"
        >
          {{ step?.name ?? t('panel.media.folders.root') }}
        </button>
      </li>
    </ol>
  </nav>
</template>

<style lang="scss" scoped>
.folder-breadcrumb {
  min-width: 0;

  &__list {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
    align-items: center;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__step {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    min-width: 0;
    font-size: var(--text-s);
  }

  &__separator {
    color: var(--color-faint);
  }

  &__current {
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__link {
    padding: 0.125rem var(--space-2xs);
    font: inherit;
    color: var(--color-accent-text);
    background: none;
    border: 1px dashed transparent;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      text-decoration: underline;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }

    &--over {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }
  }
}
</style>
