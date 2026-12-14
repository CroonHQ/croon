<script setup lang="ts">
import { Languages, Lock } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import TypeOriginPill from '../components/TypeOriginPill.vue'
import { familyColor, variantOf, variantText } from '../schema/fieldVariants'
import type { Field } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useLayoutBuilder } from './context'
import ItemMenu from './ItemMenu.vue'
import { needsValue } from '../schema/fieldTypes'

/**
 * A field in the model builder: a card that opens the field dialog, drags by
 * its handle (which also moves it from the keyboard), and has a "⋯" menu to move it (up, down, or to another tab or
 * group), edit it, or delete it, for the keyboard and screen readers. A
 * field whose type is missing is locked: it says so (a tooltip on its lock
 * says why), and it can still be
 * moved or deleted, but not edited. A field whose type comes from a package
 * shows which (`TypeOriginPill`).
 */
const props = defineProps<{
  field: Field
}>()

const { t } = useI18n()
const builder = useLayoutBuilder()
const schema = useSchema()

const locked = computed(() => schema.isLocked(props.field))

const isTitle = computed(() => builder.model.value.titleField === props.field.id)
const variant = computed(() => variantOf(props.field.type, props.field.settings))
</script>

<template>
  <li
    class="field-card"
    :class="{ 'field-card--picked': builder.reorder.picked.value === field.id }"
    :data-item-id="field.id"
  >
    <DragHandle
      v-if="builder.editable.value"
      class="layout-handle"
      :item="field.id"
      :name="field.label"
      :picked="builder.reorder.picked.value === field.id"
      @keydown="builder.reorder.onKeydown($event, field.id)"
      @blur="builder.reorder.onBlur(field.id)"
    />
    <AppTooltip
      v-if="locked"
      v-slot="{ id }"
      :text="t('panel.fields.typeMissingLocked', { type: field.type })"
      align="start"
    >
      <span
        class="field-card__type field-card__type--locked"
        role="img"
        tabindex="0"
        :aria-label="t('panel.fields.typeMissing')"
        :aria-describedby="id"
      >
        <AppIcon :icon="Lock" :size="15" />
      </span>
    </AppTooltip>
    <span v-else class="field-card__type" :class="`field-card__type--${familyColor(variant)}`">
      <AppIcon :icon="variant.icon" :size="15" />
    </span>
    <button
      type="button"
      class="field-card__main"
      :disabled="!builder.editable.value || locked"
      @click="builder.editField(field)"
    >
      <span class="field-card__label">
        {{ field.label }}
        <AppIcon
          v-if="field.localized"
          class="field-card__translated"
          :icon="Languages"
          :size="13"
        />
        <span v-if="field.localized" class="visually-hidden">{{
          t('panel.fields.localizedBadge')
        }}</span>
        <span v-if="needsValue(field) || field.validations.accepted" class="visually-hidden">{{
          t('panel.fields.requiredBadge')
        }}</span>
      </span>
      <span class="field-card__detail">
        {{ locked ? t('panel.fields.typeMissing') : t(variantText(variant, 'label')) }}
        · <code>{{ field.apiKey }}</code>
      </span>
    </button>
    <span class="field-card__pills">
      <TypeOriginPill :type="field.type" />
      <span v-if="isTitle" class="field-card__pill">{{ t('panel.fields.titleBadge') }}</span>
      <span
        v-if="needsValue(field) || field.validations.accepted"
        class="field-card__pill"
        aria-hidden="true"
        >{{ t('panel.fields.requiredBadge') }}</span
      >
      <span class="field-card__pill">{{
        t('panel.fields.widthBadge', { width: field.presentation.width })
      }}</span>
    </span>
    <ItemMenu
      v-if="builder.editable.value"
      :item="field.id"
      :name="field.label"
      :can-move-up="builder.canMove(field.id, -1)"
      :can-move-down="builder.canMove(field.id, 1)"
      :places="builder.placesFor(field.id)"
      :disabled="builder.busy.value"
      :editable="!locked"
      @move-up="builder.move(field.id, field.label, -1)"
      @move-down="builder.move(field.id, field.label, 1)"
      @move-to="builder.moveTo(field.id, field.label, $event)"
      @edit="builder.editField(field)"
      @remove="void builder.remove(field)"
    />
  </li>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.field-card {
  display: flex;
  gap: var(--space-s);
  align-items: center;
  min-height: 3.25rem;
  padding: 0 var(--space-xs) 0 0.375rem;
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: 9px;

  &:hover {
    border-color: var(--color-border-strong);
  }

  // Set by SortableJS on the card being dragged and on its floating copy.
  &.layout-ghost {
    background: var(--color-accent-soft);
    border-color: var(--color-accent);
    border-style: dashed;
    opacity: 0.6;
  }

  &--picked {
    border-color: var(--color-accent);
    box-shadow: var(--shadow-overlay);
  }

  &.layout-dragging {
    border-color: var(--color-accent);
    box-shadow: var(--shadow-overlay);
    transform: rotate(-0.4deg);
  }

  &__type {
    @include type-tile;

    &--locked {
      color: var(--color-muted);
      background: var(--color-neutral-soft);
    }
  }

  &__main {
    display: grid;
    flex: 1;
    align-self: stretch;
    align-content: center;
    min-width: 0;
    padding: 0;
    font: inherit;
    color: inherit;
    text-align: left;
    background: none;
    border: 0;
    cursor: pointer;

    &:disabled {
      cursor: default;
    }

    &:focus-visible {
      outline-offset: -2px;
    }
  }

  &__label {
    display: flex;
    gap: 0.375rem;
    align-items: center;
    font-size: 0.84375rem;
    font-weight: 500;
  }

  &__translated {
    color: var(--color-faint);
  }

  &__detail {
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__pills {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
    justify-content: flex-end;
  }

  &__pill {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
    white-space: nowrap;
    border: 1px solid var(--color-border);
    border-radius: 999px;
  }
}
</style>
