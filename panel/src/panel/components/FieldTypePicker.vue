<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import { useRovingFocus } from '../../shared/rovingFocus'
import { useSchema } from '../schema/useSchema'
import {
  fieldFamilies,
  fieldVariants,
  searchFamilies,
  variantText,
  type FieldVariant,
} from '../schema/fieldVariants'
import SearchBox from './SearchBox.vue'
import TypeOriginPill from './TypeOriginPill.vue'

/**
 * The first step of adding a field: the variants of every family, as
 * buttons; with `variants`, only those (the types a field can be converted
 * to), and only the families that have one. With `searchable`, a search
 * above them keeps the variants whose name or description, in the panel's
 * language, or type (`boolean`) match, without case or accents. Down arrow moves from it
 * to the variants, and Enter chooses the first one shown once something is
 * typed. The variants are one stop for Tab; arrow keys, Home, and End move
 * between them, and Enter, Space, or a click chooses one. A variant whose
 * type comes from a package shows which (`TypeOriginPill`). `notes` adds a
 * line under a variant's description, by variant name, such as what
 * converting to it does to existing values.
 */
const props = defineProps<{
  variants?: readonly FieldVariant[]
  searchable?: boolean
  notes?: Readonly<Record<string, string>>
}>()
const emit = defineEmits<{ choose: [variant: FieldVariant] }>()

const { t } = useI18n()
const schema = useSchema()
const roving = useRovingFocus('both')
const query = ref('')
const results = useTemplateRef('results')

const offered = computed(() =>
  fieldVariants().filter((variant) => props.variants?.includes(variant) ?? true),
)
const families = computed(() =>
  searchFamilies(
    fieldFamilies().map((family) => ({
      ...family,
      variants: family.variants.filter((variant) => offered.value.includes(variant)),
    })),
    query.value,
    (variant) => [t(variantText(variant, 'label')), t(variantText(variant, 'hint')), variant.type],
  ),
)
/** The variants shown, in order: what the arrow keys move through. */
const shown = computed(() => families.value.flatMap((family) => family.variants))

// The variant Tab reaches stays one that is shown.
watch(query, () => roving.focused(0))

function indexOf(variant: FieldVariant): number {
  return shown.value.indexOf(variant)
}

/** Enter chooses the first variant shown, once something is searched and not while composing it. */
function chooseFirst(event: KeyboardEvent): void {
  const first = shown.value[0]

  if (event.isComposing || query.value.trim() === '' || !first) return

  event.preventDefault()
  emit('choose', first)
}

/** The option's description: its hint, its note, and the package its type comes from, if any. */
function describedBy(variant: FieldVariant): string {
  return [
    `variant-${variant.name}-hint`,
    props.notes?.[variant.name] ? `variant-${variant.name}-note` : null,
    schema.typeOrigin(variant.type) ? `variant-${variant.name}-origin` : null,
  ]
    .filter((id) => id !== null)
    .join(' ')
}

function toVariants(): void {
  results.value?.querySelector<HTMLElement>('[data-roving]')?.focus()
}
</script>

<template>
  <div class="type-picker">
    <SearchBox
      v-if="searchable"
      v-model="query"
      :label="t('panel.fields.searchTypes')"
      aria-controls="type-picker-results"
      spellcheck="false"
      @keydown.enter="chooseFirst"
      @keydown.down.prevent="toVariants"
    />
    <div
      id="type-picker-results"
      ref="results"
      class="type-picker__results"
      @keydown="roving.onKeydown"
    >
      <p class="type-picker__status" role="status">
        <template v-if="shown.length === 0">{{ t('panel.fields.noTypeMatch') }}</template>
      </p>
      <section
        v-for="family in families"
        :key="family.name"
        class="type-picker__family"
        :aria-labelledby="`family-${family.name}`"
      >
        <h3 :id="`family-${family.name}`" class="type-picker__family-name">
          {{ t(`panel.fieldFamilies.${family.name}`) }}
        </h3>
        <button
          v-for="variant in family.variants"
          :key="variant.name"
          type="button"
          class="type-picker__option"
          data-roving
          :tabindex="roving.tabindex(indexOf(variant))"
          :aria-labelledby="`variant-${variant.name}`"
          :aria-describedby="describedBy(variant)"
          @focus="roving.focused(indexOf(variant))"
          @click="emit('choose', variant)"
        >
          <span class="type-picker__icon" :class="`type-picker__icon--${family.color}`">
            <AppIcon :icon="variant.icon" :size="15" />
          </span>
          <span class="type-picker__text">
            <strong :id="`variant-${variant.name}`">{{ t(variantText(variant, 'label')) }}</strong>
            <small :id="`variant-${variant.name}-hint`">{{
              t(variantText(variant, 'hint'))
            }}</small>
            <small
              v-if="notes?.[variant.name]"
              :id="`variant-${variant.name}-note`"
              class="type-picker__note"
              >{{ notes[variant.name] }}</small
            >
          </span>
          <TypeOriginPill :id="`variant-${variant.name}-origin`" :type="variant.type" />
        </button>
      </section>
    </div>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.type-picker {
  display: grid;
  gap: var(--space-m);

  &__results {
    display: grid;
    gap: var(--space-m);
  }

  // Always there, so screen readers hear when nothing matches; empty, it
  // takes no room in the grid.
  &__status {
    margin: 0;
    padding: var(--space-l) 0;
    font-size: var(--text-s);
    color: var(--color-muted);
    text-align: center;

    &:empty {
      position: absolute;
      padding: 0;
    }
  }

  // Three columns in the wide dialog, fewer as it narrows.
  &__family {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(15rem, 1fr));
    gap: var(--space-xs);
  }

  &__family-name {
    grid-column: 1 / -1;
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  &__option {
    display: flex;
    width: 100%;
    font: inherit;
    color: inherit;
    text-align: left;
    background: none;
    gap: var(--space-s);
    align-items: flex-start;
    padding: var(--space-s);
    border: 1px solid var(--color-border);
    border-radius: 9px;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      background: var(--color-hover);
      border-color: var(--color-border-strong);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: -1px;
    }

    strong {
      display: block;
      font-weight: 500;
    }

    small {
      @include option-description;
    }

    // What choosing the variant does, set apart from what the variant is.
    .type-picker__note {
      margin-top: var(--space-2xs);
      color: var(--color-text);
    }
  }

  &__text {
    flex: 1;
    min-width: 0;
  }

  &__icon {
    @include type-tile;
  }
}
</style>
