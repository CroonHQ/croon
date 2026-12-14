<script setup lang="ts">
import { ChevronRight } from '@lucide/vue'
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import AppIcon from '../../shared/components/AppIcon.vue'
import { kindScreen } from '../schema/modelKinds'
import type { Model } from '../schema/types'
import ContentMenuEntry from './ContentMenuEntry.vue'
import type { useFolderState } from './folderState'
import { menuIcon } from './icons'
import { isCurrentEntry, keyOf, type MenuEntry, type VisibleMenu } from './menu'

/**
 * The Content section of the sidebar as the editorial menu arranges it:
 * folders that open and close (remembered by `folders`), models, links,
 * the media library, and the forms. A closed folder holding the current
 * page is marked. The menu editor shows it as a preview (`preview`), where
 * nothing navigates.
 */
const props = withDefaults(
  defineProps<{
    menu: VisibleMenu
    models: readonly Model[]
    folders: ReturnType<typeof useFolderState>
    preview?: boolean
  }>(),
  { preview: false },
)

const { t } = useI18n()
const route = useRoute()
const idPrefix = useId()
const formsRoutes = kindScreen('form')?.routes

interface Group {
  id: string
  label: string
  icon?: string
  collapsed: boolean
  entries: MenuEntry[]
}

type Row = { group: Group } | { entry: MenuEntry }

/** Whether `entry` opens the page shown; never in the preview. */
function isCurrent(entry: MenuEntry): boolean {
  if (props.preview) return false

  return isCurrentEntry(
    entry,
    {
      name: String(route.name ?? ''),
      path: route.path,
      model: typeof route.params.model === 'string' ? route.params.model : undefined,
    },
    (id) => props.models.find((candidate) => candidate.id === id)?.apiKey,
    formsRoutes,
  )
}

const rows = computed<Row[]>(() =>
  props.menu.items.map((item): Row =>
    item.kind === 'folder'
      ? {
          group: {
            id: item.id,
            label: item.label,
            icon: item.icon,
            collapsed: item.collapsed,
            entries: item.items,
          },
        }
      : { entry: item },
  ),
)

function rowKey(row: Row): string {
  return 'group' in row ? row.group.id : keyOf(row.entry)
}

/** Whether a folder holds the page shown. */
function holdsCurrent(group: Group): boolean {
  return group.entries.some(isCurrent)
}
</script>

<template>
  <ul class="content-menu">
    <li v-for="row in rows" :key="rowKey(row)">
      <template v-if="'group' in row">
        <button
          type="button"
          class="content-menu__folder"
          :class="{
            'content-menu__folder--current':
              !folders.isOpen(row.group.id, row.group.collapsed) && holdsCurrent(row.group),
          }"
          :aria-expanded="folders.isOpen(row.group.id, row.group.collapsed)"
          :aria-controls="`${idPrefix}-${row.group.id}`"
          @click="folders.toggle(row.group.id, row.group.collapsed)"
        >
          <AppIcon :icon="menuIcon({ kind: 'folder', icon: row.group.icon })" />
          <span class="content-menu__text">{{ row.group.label }}</span>
          <span
            v-if="!folders.isOpen(row.group.id, row.group.collapsed) && holdsCurrent(row.group)"
            class="visually-hidden"
            >{{ t('panel.menu.holdsCurrent') }}</span
          >
          <AppIcon class="content-menu__chevron" :icon="ChevronRight" :size="14" />
        </button>
        <ul
          v-show="folders.isOpen(row.group.id, row.group.collapsed)"
          :id="`${idPrefix}-${row.group.id}`"
          class="content-menu content-menu--nested"
        >
          <li v-for="entry in row.group.entries" :key="keyOf(entry)">
            <ContentMenuEntry :entry="entry" :models="models" :preview="preview" />
          </li>
        </ul>
      </template>
      <ContentMenuEntry v-else :entry="row.entry" :models="models" :preview="preview" />
    </li>
  </ul>
</template>

<style lang="scss" scoped>
.content-menu {
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;

  &--nested {
    margin-left: 1.0625rem;
    padding-left: 0.375rem;
    border-left: 1px solid var(--color-border);
  }

  &__folder {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    width: 100%;
    min-height: 1.875rem;
    padding: 0.3125rem var(--space-xs);
    font: inherit;
    font-size: 0.84375rem;
    color: var(--color-muted);
    text-align: left;
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &--current {
      font-weight: 500;
      color: var(--color-text);
    }
  }

  &__text {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__chevron {
    color: var(--color-faint);
    transition: transform 0.12s ease-out;
  }

  &__folder[aria-expanded='true'] &__chevron {
    transform: rotate(90deg);
  }
}
</style>
