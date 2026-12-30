<script setup lang="ts">
import { Images, Inbox } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import AppIcon from '../../shared/components/AppIcon.vue'
import NavPill from '../components/NavPill.vue'
import { menuListRoute } from '../content/listReturn'
import { kindScreen, MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { Model } from '../schema/types'
import { menuIcon, ownIcon } from './icons'
import { isCurrentEntry, isExternal, type MenuEntry } from './menu'

/**
 * A model, a link, the media library, or the forms in the sidebar's menu,
 * named and drawn by the entry's own label and icon when the menu gives it
 * them. A model opens its record list (a singleton's list opens its
 * record), as it was left when coming from one of its records, and shows
 * the icon of its kind; the forms open the screen the form kind registers
 * (`kindScreen`), with the pill it gives them, such as the submissions
 * nobody has read; a link to a panel path opens in place and an address
 * outside the panel in a new tab. In the menu editor's preview it is plain
 * text.
 */
const props = withDefaults(
  defineProps<{
    entry: MenuEntry
    models: readonly Model[]
    preview?: boolean
  }>(),
  { preview: false },
)

const { t } = useI18n()
const route = useRoute()
const forms = kindScreen('form')

const model = computed(() => {
  const entry = props.entry

  return entry.kind === 'model'
    ? props.models.find((candidate) => candidate.id === entry.model)
    : undefined
})
const label = computed(() => {
  if (props.entry.kind === 'link') return props.entry.label
  if (props.entry.kind === 'media') return props.entry.label || t('panel.nav.media')
  if (props.entry.kind === 'forms') return props.entry.label || t('panel.nav.forms')

  return props.entry.label || model.value?.label || ''
})
const icon = computed(() => {
  if (props.entry.kind === 'link') return menuIcon(props.entry)
  if (props.entry.kind === 'media') return ownIcon(props.entry.icon) ?? Images
  if (props.entry.kind === 'forms') return ownIcon(props.entry.icon) ?? Inbox

  return ownIcon(props.entry.icon) ?? MODEL_KIND_ICONS[model.value?.kind ?? 'collection']
})
const badge = computed(() => (props.entry.kind === 'forms' ? (forms?.badge() ?? null) : null))
const external = computed(() => props.entry.kind === 'link' && isExternal(props.entry.url))
const target = computed(() => {
  if (props.entry.kind === 'link') return props.entry.url
  if (props.entry.kind === 'media') return { name: 'media' }
  if (props.entry.kind === 'forms') return { name: forms?.route }

  return menuListRoute(model.value?.apiKey ?? '', route)
})
const current = computed(
  () =>
    !props.preview &&
    isCurrentEntry(
      props.entry,
      {
        name: String(route.name ?? ''),
        path: route.path,
        model: typeof route.params.model === 'string' ? route.params.model : undefined,
      },
      (id) => props.models.find((candidate) => candidate.id === id)?.apiKey,
      forms?.routes,
    ),
)
</script>

<template>
  <span
    v-if="preview || (entry.kind === 'model' && !model) || (entry.kind === 'forms' && !forms)"
    class="content-menu-entry"
  >
    <AppIcon :icon="icon" />
    <span class="content-menu-entry__text">{{ label }}</span>
  </span>
  <a
    v-else-if="entry.kind === 'link' && external"
    class="content-menu-entry"
    :href="entry.url"
    target="_blank"
    rel="noopener noreferrer"
  >
    <AppIcon :icon="icon" />
    <span class="content-menu-entry__text">{{ label }}</span>
    <span class="visually-hidden">{{ t('panel.common.newTab') }}</span>
  </a>
  <RouterLink
    v-else
    class="content-menu-entry"
    :aria-current="current ? 'page' : undefined"
    :to="target"
  >
    <AppIcon :icon="icon" />
    <span class="content-menu-entry__text">{{ label }}</span>
    <NavPill v-if="badge" :badge="badge" />
  </RouterLink>
</template>

<style lang="scss" scoped>
// The same look as the sidebar's other links (`AppShell`).
.content-menu-entry {
  display: flex;
  gap: 0.625rem;
  align-items: center;
  min-height: 1.875rem;
  padding: 0.3125rem var(--space-xs);
  font-size: 0.84375rem;
  color: var(--color-muted);
  text-decoration: none;
  border-radius: var(--radius-s);

  &:is(a):hover {
    color: var(--color-text);
    background: var(--color-hover);
  }

  &[aria-current='page'] {
    font-weight: 600;
    color: var(--color-text);
    background: var(--color-accent-soft);
    :deep(svg) {
      color: var(--color-accent);
    }
  }

  &__text {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
