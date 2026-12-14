<script setup lang="ts">
import type { Component } from 'vue'
import { useI18n } from 'vue-i18n'
import DragHandle from '../../shared/components/DragHandle.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import type { Place } from '../builder/context'
import ItemMenu from '../builder/ItemMenu.vue'

/**
 * One row of the menu editor: a folder's header, a model, or a link, with
 * its drag handle (which also moves it from the keyboard where the list
 * has an order), its icon, its
 * name and details (a link's address, a model's kind), badges (the roles
 * it shows to, a collapsed folder), an error the server reported, and its
 * "⋯" menu, which also edits the label and icon a model or the media
 * library has in the menu. Without `editable` (a locked structure) it only
 * shows.
 */
const props = withDefaults(
  defineProps<{
    itemKey: string
    name: string
    /** The name in what is announced and in the handle's label, such as "Folder Blog". */
    spokenName: string
    icon: Component
    detail?: string
    badges?: string[]
    error?: string
    editable: boolean
    picked?: boolean
    canMoveUp?: boolean
    canMoveDown?: boolean
    places?: Place[]
    /** Whether it has an edit dialog and can be deleted, as folders and links do. */
    ownItem?: boolean
    /** Whether its label and icon can change, as models' and the media library's in the menu can. */
    lookEditable?: boolean
    /**
     * Whether its handle also moves it from the keyboard. In lists without
     * an order (Hidden) it only drags, and the "⋯" menu moves it.
     */
    keyboard?: boolean
  }>(),
  {
    detail: undefined,
    badges: () => [],
    error: undefined,
    picked: false,
    canMoveUp: false,
    canMoveDown: false,
    places: () => [],
    ownItem: false,
    lookEditable: false,
    keyboard: true,
  },
)

const emit = defineEmits<{
  handleKeydown: [event: KeyboardEvent]
  handleBlur: []
  moveUp: []
  moveDown: []
  moveTo: [container: string | null]
  edit: []
  remove: []
}>()

const { t } = useI18n()
</script>

<template>
  <div class="menu-row" :class="{ 'menu-row--picked': picked, 'menu-row--invalid': error }">
    <DragHandle
      v-if="editable"
      class="menu-row__handle"
      :item="itemKey"
      :name="spokenName"
      :picked="picked"
      :title="keyboard ? undefined : t('panel.menu.dragOnly')"
      :tabindex="keyboard ? undefined : -1"
      @keydown="keyboard && emit('handleKeydown', $event)"
      @blur="keyboard && emit('handleBlur')"
    />
    <AppIcon class="menu-row__icon" :icon="icon" />
    <span class="menu-row__text">
      <span class="visually-hidden">{{ spokenName }}</span>
      <span class="menu-row__name" aria-hidden="true">{{ name }}</span>
      <span v-if="detail" class="menu-row__detail">{{ detail }}</span>
      <span v-if="error" class="menu-row__error">{{ error }}</span>
    </span>
    <span v-for="badge in badges" :key="badge" class="menu-row__badge">{{ badge }}</span>
    <ItemMenu
      v-if="editable"
      :item="itemKey"
      :name="spokenName"
      :can-move-up="canMoveUp"
      :can-move-down="canMoveDown"
      :places="places"
      :editable="props.ownItem || props.lookEditable"
      :removable="props.ownItem"
      @move-up="emit('moveUp')"
      @move-down="emit('moveDown')"
      @move-to="emit('moveTo', $event)"
      @edit="emit('edit')"
      @remove="emit('remove')"
    />
    <span v-else class="visually-hidden">{{ t('panel.menu.readOnly') }}</span>
  </div>
</template>

<style lang="scss" scoped>
.menu-row {
  display: flex;
  gap: var(--space-xs);
  align-items: center;
  min-height: 2.75rem;
  padding: 0 var(--space-xs) 0 var(--space-s);
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);

  &:has(.menu-row__handle) {
    padding-left: var(--space-2xs);
  }

  &--picked {
    border-color: var(--color-accent);
    box-shadow: var(--shadow-overlay);
  }

  &--invalid {
    border-color: var(--color-danger);
  }

  &__icon {
    flex: none;
    color: var(--color-faint);
  }

  &__text {
    display: flex;
    flex: 1;
    gap: var(--space-xs);
    align-items: baseline;
    min-width: 0;
  }

  &__name {
    overflow: hidden;
    font-size: var(--text-s);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__detail {
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__error {
    font-size: var(--text-xs);
    color: var(--color-danger);
  }

  &__badge {
    flex: none;
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
    white-space: nowrap;
    border: 1px solid var(--color-border);
    border-radius: 999px;
  }
}
</style>
