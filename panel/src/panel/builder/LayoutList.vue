<script setup lang="ts">
import { Plus, Rows3 } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { isSection } from '../schema/layout'
import type { Field, LayoutItem, Section } from '../schema/types'
import { useLayoutBuilder } from './context'
import ItemMenu from './ItemMenu.vue'
import LayoutFieldCard from './LayoutFieldCard.vue'

/**
 * The fields and groups of one container of a model's layout (the top level,
 * a tab, or a group), as a list that fields and groups can be dragged into
 * (groups only into the top level or a tab). The list carries its
 * container's ID and kind so the builder knows where an item was dropped.
 * Each group has a drag handle (which also moves it from the keyboard) and a
 * "⋯" menu, like fields.
 */
const props = defineProps<{
  items: readonly LayoutItem[]
  /** The section holding the items, or `null` for the top level. */
  container: string | null
  /** The kind of that section: groups cannot hold groups. */
  kind?: 'tab' | 'group'
}>()

const { t } = useI18n()
const builder = useLayoutBuilder()

type Entry = { key: string; field: Field } | { key: string; group: Section & { id: string } }

const entries = computed<Entry[]>(() =>
  props.items.flatMap((item): Entry[] => {
    if (isSection(item)) return item.id ? [{ key: item.id, group: { ...item, id: item.id } }] : []

    const field = builder.model.value.fields.find((candidate) => candidate.id === item)

    return field ? [{ key: field.id, field }] : []
  }),
)
</script>

<template>
  <ol class="layout-list" :data-container="container ?? ''" :data-kind="kind">
    <template v-for="entry in entries" :key="entry.key">
      <LayoutFieldCard v-if="'field' in entry" :field="entry.field" />
      <li
        v-else
        class="layout-group"
        :class="{ 'layout-group--picked': builder.reorder.picked.value === entry.group.id }"
        :data-item-id="entry.group.id"
      >
        <div class="layout-group__header">
          <DragHandle
            v-if="builder.editable.value"
            class="layout-handle"
            :item="entry.group.id"
            :name="t('panel.layout.group', { name: entry.group.label })"
            :picked="builder.reorder.picked.value === entry.group.id"
            @keydown="builder.reorder.onKeydown($event, entry.group.id)"
            @blur="builder.reorder.onBlur(entry.group.id)"
          />
          <AppIcon class="layout-group__icon" :icon="Rows3" :size="15" />
          <span class="layout-group__label">
            <span class="visually-hidden">{{
              t('panel.layout.group', { name: entry.group.label })
            }}</span>
            <span aria-hidden="true">{{ entry.group.label }}</span>
          </span>
          <span v-if="entry.group.collapsed" class="layout-group__pill">{{
            t('panel.layout.collapsedBadge')
          }}</span>
          <span v-if="builder.editable.value" class="layout-group__actions">
            <AppTooltip :text="t('panel.fields.addTo', { name: entry.group.label })">
              <AppButton
                variant="ghost"
                size="icon"
                :aria-label="t('panel.fields.addTo', { name: entry.group.label })"
                @click="builder.addField(entry.group.id)"
              >
                <AppIcon :icon="Plus" />
              </AppButton>
            </AppTooltip>
            <ItemMenu
              :item="entry.group.id"
              :name="t('panel.layout.group', { name: entry.group.label })"
              :can-move-up="builder.canMove(entry.group.id, -1)"
              :can-move-down="builder.canMove(entry.group.id, 1)"
              :places="builder.placesFor(entry.group.id)"
              :disabled="builder.busy.value"
              @move-up="builder.move(entry.group.id, entry.group.label, -1)"
              @move-down="builder.move(entry.group.id, entry.group.label, 1)"
              @move-to="builder.moveTo(entry.group.id, entry.group.label, $event)"
              @edit="builder.editSection(entry.group)"
              @remove="void builder.remove(entry.group)"
            />
          </span>
        </div>
        <LayoutList :items="entry.group.items" :container="entry.group.id" kind="group" />
      </li>
    </template>
    <li v-if="entries.length === 0 && container !== null" class="layout-list__empty">
      {{ t('panel.layout.empty') }}
    </li>
  </ol>
</template>

<style lang="scss" scoped>
.layout-list {
  display: grid;
  gap: 0.375rem;
  min-height: 2.5rem;
  margin: 0;
  padding: 0;
  list-style: none;

  &__empty {
    display: grid;
    place-items: center;
    min-height: 2.5rem;
    font-size: var(--text-s);
    color: var(--color-faint);
    border: 1px dashed var(--color-border-strong);
    border-radius: 9px;
  }
}

.layout-group {
  display: grid;
  gap: var(--space-xs);
  padding: var(--space-xs);
  background: var(--color-surface);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);

  // Set by SortableJS on the group being dragged and on its floating copy.
  &.layout-ghost {
    background: var(--color-accent-soft);
    border-color: var(--color-accent);
    border-style: dashed;
    opacity: 0.6;
  }

  &.layout-dragging,
  &--picked {
    border-color: var(--color-accent);
    box-shadow: var(--shadow-overlay);
  }

  &__header {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 2rem;
    padding-left: var(--space-2xs);
  }

  &__icon {
    color: var(--color-faint);
  }

  &__label {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-s);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__pill {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
    border: 1px solid var(--color-border);
    border-radius: 999px;
  }

  &__actions {
    display: flex;
  }
}
</style>
