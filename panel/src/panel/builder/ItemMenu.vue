<script setup lang="ts">
import {
  ArrowDown,
  ArrowUp,
  ChevronRight,
  Ellipsis,
  FolderInput,
  Pencil,
  Trash2,
} from '@lucide/vue'
import {
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuPortal,
  DropdownMenuRoot,
  DropdownMenuSeparator,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
  DropdownMenuTrigger,
} from 'reka-ui'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import type { Place } from './context'

/**
 * The "⋯" menu of a field, group, or tab in the model builder, and of an
 * entry of the editorial menu: move it up or down, move it to another
 * place, edit it, or delete it (items that cannot be edited or deleted
 * leave those out; a model in the menu is edited but never deleted). It is
 * the keyboard alternative to dragging, and keeps the rows free of buttons. Reka UI
 * handles the menu roles, arrow keys, typeahead, and focus return.
 */
withDefaults(
  defineProps<{
    /** The item's ID, set on the trigger as `data-item-menu` to focus it again after a move. */
    item: string
    /** What the menu acts on, to name its trigger. */
    name: string
    canMoveUp: boolean
    canMoveDown: boolean
    /** The other places it may move to; none for a tab. */
    places: Place[]
    disabled?: boolean
    editable?: boolean
    removable?: boolean
  }>(),
  { disabled: false, editable: true, removable: true },
)

const emit = defineEmits<{
  moveUp: []
  moveDown: []
  moveTo: [container: string | null]
  edit: []
  remove: []
}>()

const { t } = useI18n()
</script>

<template>
  <DropdownMenuRoot :modal="false">
    <AppTooltip :text="t('panel.layout.actions', { name })">
      <DropdownMenuTrigger
        :data-item-menu="item"
        class="item-menu__trigger"
        :disabled="disabled"
        :aria-label="t('panel.layout.actions', { name })"
      >
        <AppIcon :icon="Ellipsis" />
      </DropdownMenuTrigger>
    </AppTooltip>
    <DropdownMenuPortal>
      <DropdownMenuContent class="item-menu" align="end" :side-offset="4">
        <DropdownMenuItem class="item-menu__item" :disabled="!canMoveUp" @select="emit('moveUp')">
          <AppIcon :icon="ArrowUp" />
          {{ t('panel.layout.moveUp') }}
        </DropdownMenuItem>
        <DropdownMenuItem
          class="item-menu__item"
          :disabled="!canMoveDown"
          @select="emit('moveDown')"
        >
          <AppIcon :icon="ArrowDown" />
          {{ t('panel.layout.moveDown') }}
        </DropdownMenuItem>
        <DropdownMenuSub v-if="places.length > 0">
          <DropdownMenuSubTrigger class="item-menu__item">
            <AppIcon :icon="FolderInput" />
            {{ t('panel.layout.moveTo') }}
            <AppIcon class="item-menu__chevron" :icon="ChevronRight" />
          </DropdownMenuSubTrigger>
          <DropdownMenuPortal>
            <DropdownMenuSubContent class="item-menu" :side-offset="4">
              <DropdownMenuItem
                v-for="place in places"
                :key="place.container ?? ''"
                class="item-menu__item"
                @select="emit('moveTo', place.container)"
              >
                {{ place.label }}
              </DropdownMenuItem>
            </DropdownMenuSubContent>
          </DropdownMenuPortal>
        </DropdownMenuSub>
        <DropdownMenuSeparator v-if="editable || removable" class="item-menu__separator" />
        <DropdownMenuItem v-if="editable" class="item-menu__item" @select="emit('edit')">
          <AppIcon :icon="Pencil" />
          {{ t('panel.layout.edit') }}
        </DropdownMenuItem>
        <DropdownMenuItem
          v-if="removable"
          class="item-menu__item item-menu__item--danger"
          @select="emit('remove')"
        >
          <AppIcon :icon="Trash2" />
          {{ t('panel.common.delete') }}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>

<!-- Not scoped: the menu renders in a portal at the end of <body>. -->
<style lang="scss">
.item-menu {
  z-index: 60;
  min-width: 11rem;
  padding: var(--space-2xs);
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);
  box-shadow: var(--shadow-overlay);

  &__trigger {
    display: grid;
    flex: none;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    padding: 0;
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover:not(:disabled),
    &[data-state='open'] {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:disabled {
      cursor: not-allowed;
      opacity: 0.55;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }
  }

  &__item {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 1.875rem;
    padding: 0 var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-text);
    border-radius: var(--radius-s);
    outline: none;
    cursor: pointer;
    user-select: none;

    .app-icon {
      color: var(--color-muted);
    }

    &[data-highlighted] {
      background: var(--color-hover);
    }

    &[data-disabled] {
      cursor: default;
      opacity: 0.45;
    }

    &--danger,
    &--danger .app-icon {
      color: var(--color-danger);
    }
  }

  &__chevron {
    margin-left: auto;
  }

  &__separator {
    height: 1px;
    margin: var(--space-2xs) calc(var(--space-2xs) * -1);
    background: var(--color-border);
  }
}
</style>
