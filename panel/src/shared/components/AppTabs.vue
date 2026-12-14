<script setup lang="ts" generic="T extends string">
import { TabsContent, TabsList, TabsRoot, TabsTrigger } from 'reka-ui'
import { nextTick, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Compact underlined tabs over panels of content, such as the tabs of a
 * form or of the field dialog. Reka UI handles the roles and the keyboard:
 * arrow keys move between tabs, Tab moves into the panel. A tab whose panel
 * holds an error shows a red dot, or else one holding unsaved changes an
 * accent dot, and says so to screen readers; the accent dot also marks one
 * with news to look at, which `notice` puts in words. Each panel is the slot named
 * after its tab's value. From 768 px the tab list sticks to the top of
 * its scroll container, below any row `useStickyTabsOffset` clears, and
 * tells what sticks inside its panels, such as an open block's header, to
 * stick below it (`--sticky-blocks-top`). With
 * `hideSingleTab`, a single tab shows its panel without the list, for forms
 * whose other tabs come and go. Tabs that switch a whole screen, rather than
 * a form's parts, stick on narrow screens too (`stickyOnNarrow`): they are
 * the way between its panels, however far down the page is read. A row
 * wider than its room scrolls, and keeps the active tab in view, such as
 * on a page opened at one of its last tabs. With `keepMounted`, hidden
 * panels stay mounted, so a panel holding its own unsaved form keeps it
 * when another tab shows. A panel is outlined when the keyboard moves the
 * focus into it, not when a click in its empty space does.
 */
defineProps<{
  tabs: { value: T; label: string; invalid?: boolean; changed?: boolean; notice?: string }[]
  /** Names the tab list for screen readers. */
  label: string
  hideSingleTab?: boolean
  stickyOnNarrow?: boolean
  keepMounted?: boolean
}>()

const active = defineModel<T>({ required: true })
const { t } = useI18n()
const list = useTemplateRef<{ $el: HTMLElement }>('list')

/** The panel the keyboard moved the focus to. */
const outlined = ref<T | null>(null)

/**
 * Decides as the focus arrives: a browser also shows the focus of a clicked
 * panel once any key is pressed, such as a shortcut.
 */
function outline(panel: T, event: FocusEvent): void {
  outlined.value =
    event.target instanceof HTMLElement && event.target.matches(':focus-visible') ? panel : null
}

/** Scrolls the row, when it scrolls, to show the active tab whole. */
function revealActive(): void {
  const row = list.value?.$el
  const tab = row?.querySelector<HTMLElement>('[data-state="active"]')

  if (!row || !tab) return

  const rowBox = row.getBoundingClientRect()
  const tabBox = tab.getBoundingClientRect()

  if (tabBox.left >= rowBox.left && tabBox.right <= rowBox.right) return

  row.scrollLeft += tabBox.left - rowBox.left - (rowBox.width - tabBox.width) / 2
}

onMounted(revealActive)
watch(active, () => void nextTick(revealActive))
</script>

<template>
  <TabsRoot
    v-model="active"
    :unmount-on-hide="!keepMounted"
    class="app-tabs"
    :class="{ 'app-tabs--sticky-on-narrow': stickyOnNarrow }"
  >
    <TabsList
      v-if="!hideSingleTab || tabs.length > 1"
      ref="list"
      class="app-tabs__list"
      :aria-label="label"
    >
      <TabsTrigger v-for="tab in tabs" :key="tab.value" class="app-tabs__tab" :value="tab.value">
        {{ tab.label }}
        <template v-if="tab.invalid">
          <span class="app-tabs__error" aria-hidden="true" />
          <span class="visually-hidden">{{ t('panel.common.hasErrors') }}</span>
        </template>
        <template v-else-if="tab.changed || tab.notice">
          <span class="app-tabs__changed" aria-hidden="true" />
          <span class="visually-hidden">
            {{ tab.changed ? t('panel.common.hasChanges') : tab.notice }}
          </span>
        </template>
      </TabsTrigger>
    </TabsList>
    <TabsContent
      v-for="tab in tabs"
      :key="tab.value"
      class="app-tabs__panel"
      :class="{
        'app-tabs__panel--below-list': !hideSingleTab || tabs.length > 1,
        'app-tabs__panel--outlined': outlined === tab.value,
      }"
      :value="tab.value"
      @focus="outline(tab.value, $event)"
      @blur="outlined = null"
    >
      <slot :name="tab.value" />
    </TabsContent>
  </TabsRoot>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.app-tabs {
  display: grid;
  gap: var(--space-m);
  min-width: 0;

  &__list {
    // Below a sticky row above the form, such as a record's languages.
    @include tabs.tab-list($offset: var(--sticky-tabs-top, 0px));

    // On a narrow screen the row runs to the screen's edges, past the
    // page's gutter or a dialog's padding (`--tabs-bleed`), so tabs that do
    // not fit scroll from edge to edge; the first still starts in line
    // with the content.
    @media (width < 48rem) {
      margin-inline: calc(var(--tabs-bleed, var(--page-gutter)) * -1);
      padding-inline: var(--tabs-bleed, var(--page-gutter));
      scroll-padding-inline: var(--tabs-bleed, var(--page-gutter));
    }
  }

  &--sticky-on-narrow &__list {
    position: sticky;
    top: calc(var(--sticky-inset, 0px) + var(--sticky-tabs-top, 0px));
    z-index: 1;
  }

  &__tab {
    @include tabs.tab;
  }

  &__error {
    @include tabs.tab-error;
  }

  &__changed {
    @include tabs.tab-changed;
  }

  &__panel {
    display: grid;
    gap: var(--space-m);
    min-width: 0;

    &[hidden] {
      display: none;
    }

    &--below-list {
      @include tabs.where-sticky {
        --sticky-blocks-top: calc(
          var(--sticky-inset, 0px) + var(--sticky-tabs-top, 0px) + #{tabs.$compact-row-height}
        );
      }
    }

    &:focus-visible {
      outline: none;
    }

    &--outlined:focus-visible {
      border-radius: var(--radius-s);
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }
}
</style>
