<script setup lang="ts">
import { PanelTop, Plus } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import type { Section } from '../schema/types'
import { useLayoutBuilder } from './context'
import ItemMenu from './ItemMenu.vue'
import LayoutList from './LayoutList.vue'

/**
 * A tab of a model's layout in the builder, shown as a section with all its
 * fields and groups, so the whole form is visible at once (the record editor
 * still shows tabs as tabs). Its header names it as a tab, drags it among
 * the other tabs by its handle (which also moves it from the keyboard), and
 * has Add field and a "⋯" menu.
 */
const props = defineProps<{
  tab: Section & { id: string }
}>()

const { t } = useI18n()
const builder = useLayoutBuilder()

const name = computed(() => t('panel.layout.tab', { name: props.tab.label }))
const headingId = computed(() => `layout-tab-${props.tab.id}`)
</script>

<template>
  <section
    class="layout-tab"
    :class="{ 'layout-tab--picked': builder.reorder.picked.value === tab.id }"
    :data-item-id="tab.id"
    :aria-labelledby="headingId"
  >
    <header class="layout-tab__header">
      <DragHandle
        v-if="builder.editable.value"
        class="layout-tab__handle"
        :item="tab.id"
        :name="name"
        :picked="builder.reorder.picked.value === tab.id"
        @keydown="builder.reorder.onKeydown($event, tab.id)"
        @blur="builder.reorder.onBlur(tab.id)"
      />
      <AppIcon class="layout-tab__icon" :icon="PanelTop" :size="15" />
      <h2 :id="headingId" class="layout-tab__label">{{ tab.label }}</h2>
      <span class="layout-tab__badge" aria-hidden="true">{{ t('panel.layout.tabBadge') }}</span>
      <span v-if="builder.editable.value" class="layout-tab__actions">
        <AppTooltip :text="t('panel.fields.addTo', { name: tab.label })">
          <AppButton
            variant="ghost"
            :aria-label="t('panel.fields.addTo', { name: tab.label })"
            @click="builder.addField(tab.id)"
          >
            <AppIcon :icon="Plus" />
            {{ t('panel.fields.add') }}
          </AppButton>
        </AppTooltip>
        <ItemMenu
          :item="tab.id"
          :name="name"
          :can-move-up="builder.canMove(tab.id, -1)"
          :can-move-down="builder.canMove(tab.id, 1)"
          :places="[]"
          :disabled="builder.busy.value"
          @move-up="builder.move(tab.id, tab.label, -1)"
          @move-down="builder.move(tab.id, tab.label, 1)"
          @edit="builder.editSection(tab)"
          @remove="void builder.remove(tab)"
        />
      </span>
    </header>
    <div class="layout-tab__body">
      <LayoutList :items="tab.items" :container="tab.id" kind="tab" />
    </div>
  </section>
</template>

<style lang="scss" scoped>
.layout-tab {
  background: var(--color-background);
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-l);

  // Set by SortableJS on the tab being dragged and on its floating copy.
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
    min-height: 2.75rem;
    padding: var(--space-2xs) var(--space-xs);
    // A hint of the accent sets tabs apart from groups, which are neutral.
    background: color-mix(in srgb, var(--color-accent) 7%, var(--color-background));
    border-bottom: 1px solid var(--color-border-strong);
    border-radius: calc(var(--radius-l) - 1px) calc(var(--radius-l) - 1px) 0 0;
  }

  &__icon {
    color: var(--color-accent);
  }

  &__label {
    min-width: 0;
    margin: 0;
    overflow: hidden;
    font-size: var(--text-m);
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__badge {
    flex: none;
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    font-weight: 500;
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: 999px;
  }

  &__actions {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    margin-left: auto;
  }

  &__body {
    padding: var(--space-s);
  }
}
</style>
