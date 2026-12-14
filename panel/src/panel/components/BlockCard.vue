<script setup lang="ts">
import { ChevronRight, Copy, Trash2 } from '@lucide/vue'
import { computed, inject, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import { blockFormKey, blockSummary, hasErrorsInside } from '../content/blocks'
import { hiddenIds, withFailingShown } from '../content/conditions'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { BlockValue, Field, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import ActionMenu from './ActionMenu.vue'
import RecordField from './RecordField.vue'
import RecordFields from './RecordFields.vue'

/**
 * One block of a field that holds blocks, such as modular content, as a card:
 * a header with its block model's icon and name, a summary of its values,
 * and a "⋯" menu (duplicate, delete after confirming), which opens and
 * closes the block's fields below it. The fields are the record editor's
 * own, so blocks inside blocks work the same way. Errors inside the block
 * (keyed below `path`, such as `sections.0.title`) show on its fields and,
 * while it is closed, as a dot on its header. A block whose model is
 * gone, or that the field no longer accepts, says so and offers only to be
 * deleted, which saving needs. Fields its conditions hide, by the block's
 * own values, are left out unless they hold an error, so its header's
 * error mark always points at a field that shows. The `handle` slot holds the drag handle of a
 * list that reorders its cards. An open block stands apart from closed
 * ones (an accent border and a tinted header), and its header sticks to
 * the top of what scrolls, below any sticky row above the form, while its
 * fields scroll past; only the outermost open block sticks, so a block
 * inside it never fights for the same place.
 */
const props = withDefaults(
  defineProps<{
    model: Model | undefined
    /** The error key of the block, such as `sections.0`; its fields' keys follow it. */
    path: string
    /** Prefixes the IDs of its controls. */
    idPrefix: string
    /** Read-only blocks stay open and offer no actions. */
    readonly?: boolean
    /** Whether the field still accepts blocks of this model; one it no longer does is only deleted. */
    allowed?: boolean
  }>(),
  { readonly: false, allowed: true },
)
const { schema } = useSchema()

const block = defineModel<BlockValue>('block', { required: true })
const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{
  duplicate: []
  remove: []
  /** A value inside the block its editor cannot send yet, or null once it can. */
  unreadable: [code: string | null]
}>()

const { t } = useI18n()
const context = inject(blockFormKey, null)
const confirming = ref(false)

const label = computed(() => props.model?.label ?? t('panel.blockEditor.missing'))
const summary = computed(() => blockSummary(block.value, props.model))
const name = computed(() => summary.value || label.value)
const invalid = computed(() => hasErrorsInside(context?.errors() ?? {}, props.path))
const bodyId = computed(() => `${props.idPrefix}-body`)
const usable = computed(() => props.model !== undefined && props.allowed)
const actions = computed(() => [
  ...(usable.value
    ? [{ key: 'duplicate' as const, label: t('panel.blockEditor.duplicate'), icon: Copy }]
    : []),
  { key: 'remove' as const, label: t('panel.blockEditor.remove'), icon: Trash2, danger: true },
])
const shown = computed(() => open.value || props.readonly)
const hidden = computed(() => {
  if (!props.model) return new Set<string>()

  const prefix = `${props.path}.`
  const errorKeys = Object.keys(context?.errors() ?? {})
    .filter((key) => key.startsWith(prefix))
    .map((key) => key.slice(prefix.length))

  return withFailingShown(
    props.model,
    hiddenIds(props.model, block.value.values, null, schema.value?.missingTypes),
    errorKeys,
  )
})

function errorOf(field: Field): string | undefined {
  const key = `${props.path}.${field.apiKey}`
  const description = field.validations.pattern?.description

  return context?.errors()[key] === 'pattern' && description
    ? description
    : context?.fieldError(key)
}

function setValue(field: Field, value: unknown): void {
  block.value = { ...block.value, values: { ...block.value.values, [field.apiKey]: value } }
}

function act(action: 'duplicate' | 'remove'): void {
  if (action === 'duplicate') emit('duplicate')
  else confirming.value = true
}

function remove(): void {
  confirming.value = false
  emit('remove')
}
</script>

<template>
  <article
    class="block-card"
    :class="{ 'block-card--open': shown, 'block-card--invalid': invalid }"
  >
    <header class="block-card__header">
      <slot name="handle" />
      <button
        type="button"
        class="block-card__toggle"
        :aria-expanded="shown"
        :aria-controls="bodyId"
        :disabled="readonly"
        @click="open = !open"
      >
        <AppIcon class="block-card__chevron" :icon="ChevronRight" :size="14" />
        <span class="block-card__icon" aria-hidden="true">
          <AppIcon :icon="MODEL_KIND_ICONS.block" :size="14" />
        </span>
        <span class="block-card__label">{{ label }}</span>
        <span v-if="summary" class="block-card__summary">{{ summary }}</span>
        <template v-if="invalid && !shown">
          <span class="block-card__error" aria-hidden="true" />
          <span class="visually-hidden">{{ t('panel.common.hasErrors') }}</span>
        </template>
      </button>
      <ActionMenu
        v-if="!readonly"
        :label="t('panel.blockEditor.actions', { name })"
        :items="actions"
        @select="act"
      />
    </header>
    <div v-if="shown" :id="bodyId" class="block-card__body">
      <p v-if="!model" class="block-card__missing">{{ t('panel.blockEditor.missingText') }}</p>
      <p v-else-if="!allowed" class="block-card__missing">
        {{ t('panel.blockEditor.notAllowedText', { model: model.label }) }}
      </p>
      <RecordFields
        v-else
        :items="model.fields.map((field) => field.id)"
        :fields="model.fields"
        :hidden="hidden"
        :open-groups="new Set()"
        :invalid-groups="new Set()"
        :changed-groups="new Set()"
      >
        <template #field="{ field }">
          <RecordField
            :field="field"
            :id-prefix="idPrefix"
            :path="`${path}.${field.apiKey}`"
            :model-value="block.values[field.apiKey] ?? null"
            :code="context?.showCodes() ? field.apiKey : undefined"
            :error="errorOf(field)"
            :readonly="readonly"
            @update:model-value="setValue(field, $event)"
            @unreadable="emit('unreadable', $event)"
          />
        </template>
      </RecordFields>
    </div>
    <ConfirmDialog
      v-model:open="confirming"
      :title="t('panel.blockEditor.removeTitle', { name })"
      :action="t('panel.blockEditor.remove')"
      @confirm="remove"
    >
      {{ t('panel.blockEditor.removeText') }}
    </ConfirmDialog>
  </article>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.block-card {
  // The header's height, which a control focused in the body scrolls clear of.
  --block-card-header-height: 2.5rem;

  display: grid;
  // One column of the card's width: a long summary in the header is cut
  // short instead of widening the card's fields past its border.
  grid-template-columns: minmax(0, 1fr);
  min-width: 0;
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-m);

  &--open {
    background: var(--color-surface-open);
  }

  &--invalid {
    border-color: var(--color-danger);
  }

  &__header {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    min-height: var(--block-card-header-height);
    padding: var(--space-2xs) var(--space-2xs) var(--space-2xs) var(--space-xs);
    border-radius: calc(var(--radius-m) - 1px);
  }

  // Opaque, so the fields scrolling under it never show through; above the
  // "+" between cards (`BlocksInput`), below the form's sticky tabs.
  &--open > &__header {
    position: sticky;
    top: var(--sticky-blocks-top, calc(var(--sticky-inset, 0px) + var(--sticky-tabs-top, 0px)));
    z-index: 2;
    background: color-mix(in srgb, var(--color-accent) 6%, var(--color-surface-raised));
    border-bottom: 1px solid var(--color-border);
    border-radius: calc(var(--radius-m) - 1px) calc(var(--radius-m) - 1px) 0 0;
  }

  // One level only: a block open inside an open block scrolls with it.
  &--open &--open > &__header {
    position: static;
  }

  // A control reached by focus in the body stays clear of the sticky header.
  &--open > &__body :deep(*) {
    scroll-margin-top: calc(
      var(--sticky-tabs-top, 0px) + var(--block-card-header-height) + var(--space-xs)
    );
  }

  &__toggle {
    display: flex;
    flex: 1;
    gap: var(--space-xs);
    align-items: center;
    min-width: 0;
    padding: var(--space-2xs);
    font: inherit;
    font-size: var(--text-s);
    color: inherit;
    text-align: left;
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover:not(:disabled) {
      background: var(--color-hover);
    }

    &:disabled {
      cursor: default;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 0;
    }
  }

  &__chevron {
    flex: none;
    color: var(--color-faint);
    transition: transform 0.15s;

    .block-card--open & {
      transform: rotate(90deg);
    }
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.5rem;
    height: 1.5rem;
    color: var(--color-type-indigo);
    background: color-mix(in srgb, var(--color-type-indigo) 14%, transparent);
    border-radius: var(--radius-s);
  }

  &__label {
    flex: none;
    font-weight: 600;
  }

  &__summary {
    overflow: hidden;
    color: var(--color-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__error {
    @include tabs.tab-error;

    flex: none;
  }

  &__body {
    padding: var(--space-s) var(--space-m) var(--space-m);
  }

  &__missing {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}

@media (prefers-reduced-motion: reduce) {
  .block-card__chevron {
    transition: none;
  }
}
</style>
