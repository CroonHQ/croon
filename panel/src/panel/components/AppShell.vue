<script setup lang="ts">
import { ChevronRight, Lock, PanelLeft, Plus, Settings } from '@lucide/vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, type RouteLocationRaw } from 'vue-router'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { shortcutAria, shortcutLabel, useShortcut } from '../../shared/shortcuts'
import { useMediaQuery } from '../../shared/useMediaQuery'
import { useSession } from '../auth/session'
import { listRoute } from '../content/listReturn'
import DeploySiteButton from '../deploys/DeploySiteButton.vue'
import { providePageCover } from '../pageCover'
import PendingChangesLink from '../pending/PendingChangesLink.vue'
import ContentMenu from '../menu/ContentMenu.vue'
import NavPill from './NavPill.vue'
import { useFolderState } from '../menu/folderState'
import {
  FORMS_KEY,
  MEDIA_KEY,
  removeKey,
  withFormsEntry,
  type MenuItem,
  type VisibleMenu,
} from '../menu/menu'
import AccountMenu from './AccountMenu.vue'
import ProjectBrand from './ProjectBrand.vue'
import ToastRegion from './ToastRegion.vue'
import { schemaChangesBadge, updatesBadge, useUpdateBadge, type NavBadge } from '../navBadges'
import {
  isCurrent,
  NAV_AREAS,
  navEntry,
  navParent,
  visibleGroups,
  type NavArea,
} from '../navigation'
import { usePageTitle } from '../pageTitle'
import { usePreferences } from '../preferences/usePreferences'
import { useProject } from '../project/useProject'
import { registries } from '../registries'
import { kindScreen } from '../schema/modelKinds'
import { useSchema } from '../schema/useSchema'
import { nextTheme, THEME_ICONS, useTheme } from '../useTheme'
import { useToasts } from '../toasts'
import { useTeamPresence } from '../users/teamPresence'
import { useStoredFlag } from '../useStoredFlag'

/**
 * The panel's frame for signed-in people: a sidebar with one of its areas
 * at a time (`navigation.ts`): Content (the media library and the models
 * they read, and the forms they manage, arranged and named by the
 * editorial menu, as the breadcrumbs name them too), Schema, and Settings
 * (the screens their permissions open, by group). A switcher at its top
 * picks the area, for those with more than one, and going to a screen
 * shows that screen's area; an area holding something waiting (a pill on
 * one of its items) marks its switch while another area shows. Next to
 * it, an inset panel with a top bar (breadcrumbs, how many records await
 * publishing for those who publish, "Deploy site" for those who run the
 * site's deploys, the environment, and a lock when the structure is
 * locked) over the current screen. Without models, Content says so in a
 * quiet line: a link to create the first one for those who change the
 * schema, a note for others. Below 768 px the sidebar opens as a modal
 * overlay: the content behind it is inert until it closes.
 */
const { t } = useI18n()
const route = useRoute()
const session = useSession()
const schema = useSchema()
const toasts = useToasts()
const pageTitle = usePageTitle()
const preferences = usePreferences()
const project = useProject()
const { theme } = useTheme()
/** Notices packages show above every screen, such as Pro's on an uncovered domain. */
const notices = registries.notices.all()
/** Names the theme shown and the one a click switches to. */
const themeLabel = computed(() =>
  t('panel.theme.label', {
    theme: t(`panel.theme.${theme.value}`),
    next: t(`panel.theme.${nextTheme(theme.value)}`),
  }),
)

/** The quick switch changes the person's stored theme; a failed save shows the theme they had. */
function switchTheme(): void {
  preferences.update({ theme: nextTheme(theme.value) }).catch(() => {
    toasts.show(t('panel.toasts.preferencesFailed'), 'error')
  })
}

/** The Content screen of the forms, while a package offers them (Pro). */
const formsScreen = kindScreen('form')

/**
 * The Content section as the editorial menu arranges it for the person
 * (`navigation.get`); until it loads, or without it, the media library and
 * every collection and singleton they read. The forms show while a
 * package offers them to those who manage them, after the media library
 * unless the menu places or hides them.
 */
const contentMenu = computed<VisibleMenu>(() => {
  const menu = schema.menu.value ?? {
    items: session.can('content.manage')
      ? [
          { kind: 'media' },
          ...schema.contentModels.value
            .filter((model) => session.canContent(model.id, 'read'))
            .map((model): MenuItem => ({ kind: 'model', model: model.id })),
        ]
      : [],
  }

  return formsScreen && session.can('forms.manage')
    ? withFormsEntry(menu)
    : removeKey(menu, FORMS_KEY)
})
/** Whether the menu holds the forms, so a role that manages forms alone has a Content section. */
const showsForms = computed(() =>
  contentMenu.value.items.some((item) =>
    (item.kind === 'folder' ? item.items : [item]).some((entry) => entry.kind === 'forms'),
  ),
)
/** Whether the section shows no content to edit, the media library and the forms aside. */
const menuEmpty = computed(() =>
  contentMenu.value.items.every((item) => item.kind === 'media' || item.kind === 'forms'),
)
/** The menu's open folders, remembered per person in this browser. */
const folders = useFolderState(() =>
  session.actor.value ? `croon.menuFolders.${session.actor.value.id}` : null,
)
const sidebar = useTemplateRef('sidebar')
const toggle = useTemplateRef('toggle')

/** Collapsed on wide screens by choice, remembered by this browser. */
const collapsed = useStoredFlag('croon.sidebarCollapsed', false)
/** On narrow screens the sidebar is hidden and opens over the content. */
const narrow = useMediaQuery('(width < 48rem)')
const overlayOpen = ref(false)
const overlay = computed(() => narrow.value && overlayOpen.value)
/** Raised by a screen while a modal layer of its own covers the page. */
const pageCovered = providePageCover()
const sidebarVisible = computed(() => (narrow.value ? overlayOpen.value : !collapsed.value))

watch(narrow, () => {
  overlayOpen.value = false
})

async function toggleSidebar(): Promise<void> {
  const hiding = sidebarVisible.value
  const focusWasInside = sidebar.value?.contains(document.activeElement) === true

  if (narrow.value) {
    overlayOpen.value = !overlayOpen.value
  } else {
    collapsed.value = !collapsed.value
  }

  await nextTick()

  if (hiding && focusWasInside) {
    toggle.value?.$el.focus()
  } else if (!hiding && narrow.value) {
    sidebar.value?.querySelector<HTMLElement>('a, button')?.focus()
  }
}

/** Closes the overlay and, once the content is no longer inert, returns focus to its toggle. */
async function closeOverlay(): Promise<void> {
  if (!overlayOpen.value) return

  overlayOpen.value = false
  await nextTick()
  toggle.value?.$el.focus()
}

useShortcut('\\', () => void toggleSidebar())

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && overlay.value) void closeOverlay()
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))

watch(
  () => route.fullPath,
  () => {
    overlayOpen.value = false
  },
)

const sidebarLabel = computed(() =>
  t(sidebarVisible.value ? 'panel.nav.hideSidebar' : 'panel.nav.showSidebar'),
)

/**
 * Where the page sits: the area (as the switcher names it), then the items
 * below it, the last one current.
 */
const breadcrumb = computed(() => crumbs().filter((item) => item.label !== ''))

function crumbs(): { label: string; to?: RouteLocationRaw }[] {
  const model =
    typeof route.params.model === 'string'
      ? schema.modelByApiKey(route.params.model)
      : typeof route.params.id === 'string' &&
          ['model', 'block', 'form'].includes(String(route.name))
        ? schema.modelById(route.params.id)
        : undefined

  switch (route.name) {
    case 'dashboard':
      return [{ label: t('panel.dashboard.title') }]
    case 'media':
      return [
        { label: t('panel.nav.content') },
        { label: schema.menuLabel(MEDIA_KEY, t('panel.nav.media')) },
      ]
    case 'records':
      return [
        { label: t('panel.nav.content') },
        { label: model ? schema.menuLabel(model.id, model.label) : '' },
      ]
    case 'record':
    case 'record-new':
      if (!model || model.kind === 'singleton') {
        return [
          { label: t('panel.nav.content') },
          { label: model ? schema.menuLabel(model.id, model.label) : '' },
        ]
      }

      return [
        {
          label: schema.menuLabel(model.id, model.label),
          to: listRoute(model.apiKey),
        },
        { label: pageTitle.value },
      ]
    case 'model':
      return [
        { label: t('panel.nav.models'), to: { name: 'models' } },
        { label: model?.label ?? '' },
      ]
    case 'block':
      return [
        { label: t('panel.nav.blocks'), to: { name: 'blocks' } },
        { label: model?.label ?? '' },
      ]
    case 'form':
      return [{ label: t('panel.nav.forms'), to: { name: 'forms' } }, { label: model?.label ?? '' }]
    case 'role':
    case 'role-new':
      return [
        { label: t('panel.nav.areas.settings') },
        { label: t('panel.nav.team'), to: { name: 'team', query: { tab: 'roles' } } },
        { label: pageTitle.value },
      ]
    case 'pending':
      return [{ label: t('panel.nav.content') }, { label: t('panel.pending.title') }]
    case 'account':
      return [{ label: t('panel.account.title') }]
    case 'preferences':
      return [{ label: t('panel.preferences.title') }]
    default: {
      const name = String(route.name ?? '')

      // The forms' screen, named as the menu names it; a screen below it
      // (one form, one submission) links back to it.
      if (formsScreen?.routes.includes(name)) {
        const forms = schema.menuLabel(FORMS_KEY, t('panel.nav.forms'))

        return name === formsScreen.route
          ? [{ label: t('panel.nav.content') }, { label: forms }]
          : [
              { label: t('panel.nav.content') },
              { label: forms, to: { name: formsScreen.route } },
              ...(pageTitle.value ? [{ label: pageTitle.value }] : []),
            ]
      }

      const entry = navEntry(name)

      if (entry) {
        return [{ label: t(`panel.nav.areas.${entry.group.area}`) }, { label: t(entry.item.label) }]
      }

      // A screen below an item (such as one model or a package's): the item
      // links back, and the screen's own title, when it gives one, ends them.
      const parent = navParent(name)

      return parent
        ? [
            { label: t(`panel.nav.areas.${parent.group.area}`) },
            { label: t(parent.item.label), to: { name: parent.item.route } },
            ...(pageTitle.value ? [{ label: pageTitle.value }] : []),
          ]
        : []
    }
  }
}

/**
 * Where the installation runs, and whether its structure is locked: always
 * visible to those who manage the schema.
 */
const environment = computed(() => schema.status.value?.environment)
const structureLocked = computed(() => schema.status.value?.schemaEditing === 'locked')

/**
 * Pills on the items whose screens hold something waiting: pending schema
 * changes, and an update or an update stopped halfway.
 */
const updates = useUpdateBadge()
const teamPresence = useTeamPresence()
const badges = computed<Partial<Record<string, NavBadge>>>(() => ({
  'schema-changes': schemaChangesBadge(schema.status.value, schema.pending.value) ?? undefined,
  updates: updatesBadge(updates.status.value) ?? undefined,
}))

onMounted(() => {
  if (session.can('project.manage')) void updates.load()
  if (session.can('users.manage')) void teamPresence.load()
})

/**
 * The groups past the content, with the screens the person's permissions
 * open; Settings › Team only once it has someone to manage besides the
 * administrator, or a team to build (`showsTeam`).
 */
const groups = computed(() =>
  visibleGroups(
    (permission) => session.can(permission),
    (name) => name !== 'team' || teamPresence.shown.value,
  ),
)
const currentRoute = computed(() => String(route.name ?? ''))
const showsContent = computed(() => session.can('content.manage') || showsForms.value)

/** The areas that hold something for the person, in order. */
const shownAreas = computed<NavArea[]>(() =>
  NAV_AREAS.filter((area) =>
    area === 'content' ? showsContent.value : groups.value.some((group) => group.area === area),
  ),
)

/** The switches that carry their name; Settings is the icon after them. */
const namedAreas = computed(() => shownAreas.value.filter((area) => area !== 'settings'))

/** The screens of the Content area besides the forms': the media library, records, and pending. */
const CONTENT_ROUTES = ['media', 'records', 'record', 'record-new', 'pending']

/** The area of the current screen; none for the dashboard and the person's own screens. */
const routeArea = computed<NavArea | undefined>(() => {
  const name = currentRoute.value
  const group = groups.value.find((candidate) =>
    candidate.items.some((item) => isCurrent(item, name)),
  )

  if (group) return group.area

  return CONTENT_ROUTES.includes(name) || formsScreen?.routes.includes(name) ? 'content' : undefined
})

/** The area last picked or gone to; a screen of no area keeps it. */
const chosenArea = ref<NavArea>('content')

// Every navigation shows its screen's area, also between screens of one
// area after another area was picked.
watch(
  [() => route.fullPath, routeArea],
  ([, area]) => {
    if (area) chosenArea.value = area
  },
  { immediate: true },
)

const shownArea = computed<NavArea | undefined>(() =>
  shownAreas.value.includes(chosenArea.value) ? chosenArea.value : shownAreas.value[0],
)
const areaGroups = computed(() => groups.value.filter((group) => group.area === shownArea.value))

/** A switch's name: the area's, and whether something waits in it. */
function areaSwitchLabel(area: NavArea): string {
  const name = t(`panel.nav.areas.${area}`)

  return areaWaits(area) ? `${name}, ${t('panel.nav.areas.waiting')}` : name
}

/**
 * Whether an area, while another shows, has an item with a pill: in
 * Content the forms' entry (unread submissions), elsewhere a screen.
 */
function areaWaits(area: NavArea): boolean {
  if (area === shownArea.value) return false

  if (area === 'content') return showsForms.value && formsScreen?.badge() != null

  return groups.value.some(
    (group) => group.area === area && group.items.some((item) => badges.value[item.route]),
  )
}
</script>

<template>
  <div
    class="app-shell"
    :class="{ 'app-shell--collapsed': !narrow && collapsed, 'app-shell--narrow': narrow }"
  >
    <div v-if="overlay" class="app-shell__backdrop" @click="closeOverlay" />
    <aside
      id="app-sidebar"
      ref="sidebar"
      class="app-shell__sidebar"
      :hidden="!sidebarVisible"
      :role="narrow ? 'dialog' : undefined"
      :aria-modal="narrow ? 'true' : undefined"
      :aria-label="narrow ? t('panel.nav.menu') : undefined"
    >
      <RouterLink class="app-shell__project" :to="{ name: 'dashboard' }">
        <ProjectBrand :brand="project.brand.value" />
      </RouterLink>
      <nav class="app-shell__nav" :aria-label="t('panel.nav.label')">
        <div
          v-if="shownAreas.length > 1"
          class="app-shell__areas"
          role="group"
          :aria-label="t('panel.nav.areas.label')"
        >
          <button
            v-for="area in namedAreas"
            :key="area"
            type="button"
            class="app-shell__area-switch"
            :aria-pressed="area === shownArea"
            :aria-label="areaSwitchLabel(area)"
            @click="chosenArea = area"
          >
            {{ t(`panel.nav.areas.${area}`) }}
            <span v-if="areaWaits(area)" class="app-shell__area-dot" />
          </button>
          <AppTooltip v-if="shownAreas.includes('settings')" :text="t('panel.nav.areas.settings')">
            <button
              type="button"
              class="app-shell__area-switch app-shell__area-switch--icon"
              :aria-pressed="shownArea === 'settings'"
              :aria-label="areaSwitchLabel('settings')"
              @click="chosenArea = 'settings'"
            >
              <AppIcon :icon="Settings" :size="16" />
              <span v-if="areaWaits('settings')" class="app-shell__area-dot" />
            </button>
          </AppTooltip>
        </div>
        <div v-if="shownArea === 'content'" id="app-nav-content" class="app-shell__area">
          <ContentMenu
            :menu="contentMenu"
            :models="schema.contentModels.value"
            :folders="folders"
          />
          <template v-if="schema.schema.value && menuEmpty && session.can('content.manage')">
            <RouterLink
              v-if="session.can('schema.manage')"
              class="app-shell__empty app-shell__empty--link"
              :to="{ name: 'models', query: { new: '1' } }"
            >
              <AppIcon :icon="Plus" :size="14" />
              {{ t('panel.nav.createFirstModel') }}
            </RouterLink>
            <p v-else class="app-shell__empty">{{ t('panel.nav.noModels') }}</p>
          </template>
        </div>
        <template v-for="group in areaGroups" :key="group.name">
          <h2 v-if="areaGroups.length > 1" class="app-shell__section">{{ t(group.label) }}</h2>
          <div :id="`app-nav-${group.name}`" class="app-shell__area">
            <RouterLink
              v-for="item in group.items"
              :key="item.route"
              class="app-shell__link"
              :aria-current="isCurrent(item, currentRoute) ? 'page' : undefined"
              :to="{ name: item.route }"
            >
              <AppIcon :icon="item.icon" />
              <span class="app-shell__link-text">{{ t(item.label) }}</span>
              <NavPill v-if="badges[item.route]" :badge="badges[item.route]!" />
            </RouterLink>
          </div>
        </template>
      </nav>
      <div class="app-shell__account">
        <AccountMenu />
        <AppTooltip :text="themeLabel">
          <AppButton variant="ghost" size="icon" :aria-label="themeLabel" @click="switchTheme">
            <AppIcon :icon="THEME_ICONS[theme]" />
          </AppButton>
        </AppTooltip>
      </div>
    </aside>
    <div class="app-shell__page" :inert="overlay || pageCovered || undefined">
      <header class="app-shell__topbar">
        <AppTooltip :text="`${sidebarLabel} (${shortcutLabel('\\')})`" align="start">
          <AppButton
            ref="toggle"
            variant="ghost"
            size="icon"
            aria-controls="app-sidebar"
            :aria-expanded="sidebarVisible"
            :aria-label="sidebarLabel"
            :aria-keyshortcuts="shortcutAria('\\')"
            @click="toggleSidebar"
          >
            <AppIcon :icon="PanelLeft" />
          </AppButton>
        </AppTooltip>
        <ol
          v-if="breadcrumb.length"
          class="app-shell__breadcrumb"
          :aria-label="t('panel.nav.breadcrumb')"
        >
          <li v-for="(item, index) in breadcrumb" :key="index" class="app-shell__crumb">
            <AppIcon
              v-if="index > 0"
              class="app-shell__crumb-separator"
              :icon="ChevronRight"
              :size="14"
            />
            <RouterLink v-if="item.to" class="app-shell__crumb-link" :to="item.to">{{
              item.label
            }}</RouterLink>
            <span v-else :aria-current="index === breadcrumb.length - 1 ? 'page' : undefined">{{
              item.label
            }}</span>
          </li>
        </ol>
        <div class="app-shell__actions">
          <PendingChangesLink />
          <DeploySiteButton />
        </div>
        <p
          v-if="environment"
          class="app-shell__environment"
          :class="`app-shell__environment--${environment}`"
        >
          <span class="app-shell__environment-name">{{
            t(`panel.environments.${environment}`)
          }}</span>
          <span class="app-shell__environment-short" aria-hidden="true">{{
            t(`panel.environmentsShort.${environment}`)
          }}</span>
          <template v-if="structureLocked">
            <AppIcon :icon="Lock" :size="12" />
            <span class="visually-hidden">{{ t('panel.structureLocked') }}</span>
          </template>
        </p>
      </header>
      <div class="app-shell__notices">
        <component :is="notice.component" v-for="notice in notices" :key="notice.name" />
      </div>
      <main class="app-shell__main">
        <RouterView />
      </main>
    </div>
    <ToastRegion />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.app-shell {
  display: grid;
  grid-template-columns: var(--sidebar-width) minmax(0, 1fr);
  height: 100vh;
  height: 100dvh;
  background: var(--color-surface);

  &--collapsed,
  &--narrow {
    grid-template-columns: minmax(0, 1fr);
  }

  &__sidebar {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-height: 0;
    padding: var(--space-s) 0.625rem;
    overflow-y: auto;

    &[hidden] {
      display: none;
    }
  }

  &__project {
    display: flex;
    align-items: center;
    min-width: 0;
    padding: 0.375rem var(--space-xs) var(--space-s);
    font-weight: 600;
    color: inherit;
    text-decoration: none;
    border-radius: var(--radius-s);
  }

  &__nav {
    display: grid;
    gap: 2px;
    align-content: start;
  }

  // One switch per area: the areas' names, and Settings by its icon.
  &__areas {
    display: flex;
    gap: 2px;
    margin-bottom: var(--space-xs);
    padding: 2px;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__area-switch {
    position: relative;
    display: flex;
    flex: 1;
    justify-content: center;
    align-items: center;
    min-width: 0;
    padding: 0.3125rem var(--space-2xs);
    font: inherit;
    font-size: var(--text-xs);
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
    }

    // The area shown, in the project's accent colour.
    &[aria-pressed='true'] {
      font-weight: 600;
      color: var(--color-on-accent);
      background: var(--color-accent);
    }

    &--icon {
      flex: none;
      padding-inline: var(--space-xs);
    }
  }

  // Something waits in an area not shown, such as an update.
  &__area-dot {
    position: absolute;
    top: 0.25rem;
    right: 0.25rem;
    width: 0.375rem;
    height: 0.375rem;
    background: var(--color-accent);
    border-radius: 50%;
  }

  &__section {
    margin: var(--space-s) 0 0;
    padding: var(--space-2xs) var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 600;
    letter-spacing: 0;
    color: var(--color-faint);

    &:first-child {
      margin-top: 0;
    }
  }

  &__area {
    display: grid;
    gap: 2px;
  }

  &__link {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    min-height: 1.875rem;
    padding: 0.3125rem var(--space-xs);
    font-size: 0.84375rem;
    color: var(--color-muted);
    text-decoration: none;
    border-radius: var(--radius-s);

    &:hover {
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
  }

  &__link-text {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  // Without models, a quiet line where they would be: for those who may
  // make one, a link to the first; for others, a note.
  &__empty {
    display: flex;
    gap: 0.375rem;
    align-items: center;
    margin: 0;
    padding: var(--space-2xs) var(--space-xs);
    font-size: var(--text-xs);
    line-height: 1.4;
    color: var(--color-faint);

    &--link {
      text-decoration: none;
      border-radius: var(--radius-s);

      &:hover {
        color: var(--color-text);
        background: var(--color-hover);
      }
    }
  }

  &__account {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin-top: auto;
    padding: var(--space-xs) 0 0 var(--space-xs);
  }

  &__page {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    margin: var(--space-xs) var(--space-xs) var(--space-xs) 0;
    overflow: hidden;
    background: var(--color-background);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow);
  }

  &--collapsed &__page {
    margin-left: var(--space-xs);
  }

  &__topbar {
    display: flex;
    flex: none;
    gap: var(--space-xs);
    align-items: center;
    height: 3rem;
    padding: 0 var(--space-s) 0 0.625rem;
    border-bottom: 1px solid var(--color-border);
  }

  // On a phone the top bar has no room for them: each page names itself.
  &__breadcrumb {
    display: flex;
    gap: 0.375rem;
    align-items: center;
    min-width: 0;
    margin: 0;
    padding: 0;
    font-size: 0.84375rem;
    color: var(--color-muted);
    list-style: none;

    @media (width < 40rem) {
      display: none;
    }
  }

  &__crumb {
    display: flex;
    gap: 0.375rem;
    align-items: center;
    min-width: 0;
    white-space: nowrap;

    span,
    a {
      overflow: hidden;
      text-overflow: ellipsis;
    }

    &:last-child {
      font-weight: 500;
      color: var(--color-text);
    }
  }

  &__crumb-separator {
    color: var(--color-faint);
  }

  &__crumb-link {
    color: inherit;
    text-decoration: none;
    border-radius: var(--radius-s);

    &:hover {
      color: var(--color-text);
    }
  }

  // The top bar's end: pending changes and "Deploy site", then the environment.
  // Never narrower than what it holds, so it keeps its gap to the
  // environment at every width; the breadcrumbs give way instead.
  &__actions {
    display: flex;
    flex: none;
    gap: var(--space-xs);
    align-items: center;
    margin-left: auto;
  }

  &__actions + &__environment {
    margin-left: var(--space-xs);
  }

  &__environment {
    display: inline-flex;
    flex: none;
    gap: 0.375rem;
    align-items: center;
    margin: 0 0 0 auto;
    padding: 0.125rem var(--space-xs);
    font-size: var(--text-xs);
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 999px;

    &::before {
      width: 0.375rem;
      height: 0.375rem;
      background: currentcolor;
      border-radius: 50%;
      content: '';
    }

    &--development {
      color: var(--color-warning);
      background: var(--color-warning-soft);
    }

    &--staging {
      color: var(--color-accent);
      background: var(--color-accent-soft);
    }
  }

  // On a phone the environment shows its short name (dev, stage, prod);
  // its full name stays for screen readers.
  &__environment-name {
    @media (width < 40rem) {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
      white-space: nowrap;
    }
  }

  &__environment-short {
    @media (width >= 40rem) {
      display: none;
    }
  }

  // Above the scrolling screen, not in it: a screen that fills the height
  // left under the top bar (the record form) keeps fitting with a notice.
  // It keeps the screen's scroll bar room, so its text lines up with it.
  &__notices {
    flex: none;
    overflow: hidden;
    scrollbar-gutter: stable;
  }

  // Screens measure their column against it (`PageColumn`), and it keeps
  // the scroll bar's room whether or not a screen scrolls, so the column
  // never moves between screens.
  &__main {
    position: relative;
    flex: 1;
    min-height: 0;
    overflow: auto;
    scrollbar-gutter: stable;
    container: page / inline-size;

    @include tabs.where-sticky {
      scroll-padding-top: tabs.$row-clearance;
    }

    // A screen whose tabs stick at every width keeps focus clear of them on
    // narrow screens too.
    &:has(.app-tabs--sticky-on-narrow) {
      scroll-padding-top: tabs.$row-clearance;
    }
  }

  &__backdrop {
    position: fixed;
    inset: 0;
    z-index: 40;
    background: rgb(0 0 0 / 35%);
  }

  &--narrow &__sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 50;
    width: min(17rem, 85vw);
    background: var(--color-surface);
    box-shadow: var(--shadow-overlay);
    animation: app-sidebar-in 0.16s ease-out;
  }

  &--narrow &__page {
    margin: 0;
    border: 0;
    border-radius: 0;
  }
}

@keyframes app-sidebar-in {
  from {
    transform: translateX(-100%);
  }
}
</style>
