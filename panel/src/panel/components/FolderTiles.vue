<script setup lang="ts">
import { Folder, FolderInput, Pencil, Trash2 } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import type { AssetFolder } from '../media/types'
import ActionMenu, { type ActionMenuItem } from './ActionMenu.vue'

export type FolderAction = 'rename' | 'move' | 'delete'

/**
 * The folders inside the one open, as tiles above its files: a tile opens
 * its folder (`open`). With `manage`, each tile has a menu to rename, move,
 * or delete it, can be dragged onto another folder (`drag`; the list item
 * drags, not the button, which some browsers never let start a drag), and
 * takes what is dropped on it when `canDrop` accepts it (`drop`), so files
 * and folders move by drag as well as with Move to….
 */
const props = withDefaults(
  defineProps<{
    folders: readonly AssetFolder[]
    manage?: boolean
    canDrop?: (folderId: string) => boolean
  }>(),
  { manage: false, canDrop: () => false },
)

const emit = defineEmits<{
  open: [folder: AssetFolder]
  action: [folder: AssetFolder, action: FolderAction]
  drag: [folder: AssetFolder, event: DragEvent]
  dragEnd: []
  drop: [folderId: string]
}>()

const { t } = useI18n()
const over = ref<string | null>(null)
const actions = computed<ActionMenuItem<FolderAction>[]>(() => [
  { key: 'rename', label: t('panel.media.folders.rename'), icon: Pencil },
  { key: 'move', label: t('panel.media.folders.moveTo'), icon: FolderInput },
  { key: 'delete', label: t('panel.media.folders.delete'), icon: Trash2, danger: true },
])

function dragOver(event: DragEvent, folder: AssetFolder): void {
  if (!props.canDrop(folder.id)) return

  event.preventDefault()
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'move'
  over.value = folder.id
}

function dragLeave(event: DragEvent, folder: AssetFolder): void {
  if (
    over.value === folder.id &&
    !(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)
  ) {
    over.value = null
  }
}

function drop(event: DragEvent, folder: AssetFolder): void {
  over.value = null

  if (!props.canDrop(folder.id)) return

  event.preventDefault()
  emit('drop', folder.id)
}
</script>

<template>
  <ul class="folder-tiles" role="list" :aria-label="t('panel.media.folders.label')">
    <li
      v-for="folder in folders"
      :key="folder.id"
      class="folder-tiles__item"
      :class="{ 'folder-tiles__item--over': over === folder.id }"
      :draggable="manage"
      @dragstart="manage && emit('drag', folder, $event)"
      @dragend="manage && emit('dragEnd')"
      @dragover="dragOver($event, folder)"
      @dragleave="dragLeave($event, folder)"
      @drop="drop($event, folder)"
    >
      <button type="button" class="folder-tiles__tile" @click="emit('open', folder)">
        <AppIcon class="folder-tiles__icon" :icon="Folder" />
        <span class="folder-tiles__name">{{ folder.name }}</span>
        <span class="folder-tiles__meta">
          {{ t('panel.media.folders.count', folder.assets + folder.folders) }}
        </span>
      </button>
      <ActionMenu
        v-if="manage"
        class="folder-tiles__menu"
        :label="t('panel.media.folders.actions', { name: folder.name })"
        :items="actions"
        @select="(action) => emit('action', folder, action)"
      />
    </li>
  </ul>
</template>

<style lang="scss" scoped>
.folder-tiles {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
  gap: var(--space-xs);
  margin: 0;
  padding: 0;
  list-style: none;

  &__item {
    position: relative;
    display: flex;
    align-items: center;
    min-width: 0;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);

    &:hover {
      border-color: var(--color-border-strong);
    }

    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }

    &--over {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
      box-shadow: 0 0 0 1px var(--color-accent);
    }
  }

  &__tile {
    display: grid;
    flex: 1;
    grid-template-columns: auto minmax(0, 1fr);
    column-gap: var(--space-xs);
    align-items: center;
    min-width: 0;
    padding: var(--space-xs) var(--space-s);
    font: inherit;
    color: inherit;
    text-align: left;
    background: none;
    border: 0;
    border-radius: inherit;
    cursor: pointer;

    &:focus-visible {
      outline: none;
    }
  }

  &__icon {
    grid-row: span 2;
    color: var(--color-muted);
  }

  &__name {
    overflow: hidden;
    font-size: var(--text-s);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__meta {
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__menu {
    margin-right: var(--space-2xs);
  }
}
</style>
