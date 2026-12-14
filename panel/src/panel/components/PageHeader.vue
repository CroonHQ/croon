<script setup lang="ts">
import { ArrowLeft, ExternalLink } from '@lucide/vue'
import { useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import type { RouteLocationRaw } from 'vue-router'
import AppIcon from '../../shared/components/AppIcon.vue'
import { docsUrl, type DocsTopic } from '../docs'

/**
 * The heading of a screen: the title, a line about it (`description` or
 * the `meta` slot), and the screen's main actions, which wrap below the
 * title when they do not fit beside it, and take their own row on a
 * phone, with the main action at its end. It sits inside the screen's
 * `PageColumn`, so the actions end where the content does. With a `docs` topic it also
 * links to that page of the documentation on croon.dev, so people need
 * not search the website for it. A screen below another may lead back to
 * it with `back`, a link above the title named after that screen.
 */
defineProps<{
  title: string
  description?: string
  docs?: DocsTopic
  /** The screen above this one, linked above the title. */
  back?: { label: string; to: RouteLocationRaw }
}>()

defineSlots<{
  meta?: () => unknown
  actions?: () => unknown
}>()

const { t } = useI18n()
const heading = useTemplateRef('heading')

/** Moves focus to the title, for example after the item in focus was removed. */
function focus(): void {
  heading.value?.focus()
}

defineExpose({ focus })
</script>

<template>
  <header class="page-header">
    <div class="page-header__text">
      <RouterLink v-if="back" class="page-header__back" :to="back.to">
        <AppIcon :icon="ArrowLeft" :size="14" />
        {{ back.label }}
      </RouterLink>
      <h1 ref="heading" class="page-header__title" tabindex="-1">{{ title }}</h1>
      <p v-if="$slots.meta || description" class="page-header__description">
        <slot name="meta">{{ description }}</slot>
      </p>
    </div>
    <div v-if="$slots.actions || docs" class="page-header__end">
      <div v-if="$slots.actions" class="page-header__actions">
        <slot name="actions" />
      </div>
      <a
        v-if="docs"
        class="page-header__docs"
        :href="docsUrl(docs)"
        target="_blank"
        rel="noopener noreferrer"
        :aria-label="`${t('panel.docs.link')} ${t('panel.common.newTab')}`"
      >
        {{ t('panel.docs.link') }}
        <AppIcon :icon="ExternalLink" :size="14" />
      </a>
    </div>
  </header>
</template>

<style lang="scss" scoped>
.page-header {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-s);
  align-items: flex-start;
  padding: var(--page-header-top) 0 var(--space-l);

  // The title lines up with the content below it, at the column's start.
  &__text {
    flex: 1 1 12rem;
    min-width: 0;
  }

  &__back {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    margin-bottom: var(--space-xs);
    font-size: var(--text-s);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  &__title {
    margin: 0;
    font-size: var(--text-2xl);
    line-height: 1.25;
    letter-spacing: -0.015em;

    &:focus {
      outline: none;
    }
  }

  // A comfortable line length, however wide the page is.
  &__description {
    max-width: 65ch;
    margin: var(--space-2xs) 0 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__end {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
    margin-left: auto;
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  &__docs {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    font-size: var(--text-s);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  // On a phone the link to the documentation sits beside the title, and
  // the description and the actions take whole rows below.
  @container page (width < 40rem) {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    row-gap: 0;

    &__text,
    &__end {
      display: contents;
    }

    // The line about the screen takes the whole width, below the link too.
    &__description {
      grid-column: 1 / -1;
    }

    &__docs {
      grid-row: 1;
      grid-column: 2;
      min-height: calc(var(--text-2xl) * 1.25);
    }

    // The actions start the row, where the title and the content do; the
    // main action, and whatever follows it, sit at its end.
    &__actions {
      grid-column: 1 / -1;
      margin-top: var(--space-s);

      > :slotted(.app-button--primary) {
        margin-left: auto;
      }
    }
  }
}
</style>
