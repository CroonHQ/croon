<script setup lang="ts">
import { LogOut, SlidersHorizontal, UserRound } from '@lucide/vue'
import {
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuPortal,
  DropdownMenuRoot,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from 'reka-ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import AppIcon from '../../shared/components/AppIcon.vue'
import { avatarColor, initials } from '../../shared/format'
import { useSession } from '../auth/session'
import { usePreferences } from '../preferences/usePreferences'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'

/**
 * The signed-in person at the foot of the sidebar: their initials and name,
 * a button that opens their menu (My account, Preferences, and Sign out).
 * Reka UI handles the menu roles, arrow keys, typeahead, and focus return.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const preferences = usePreferences()
const toasts = useToasts()

const name = computed(() => session.actor.value?.name ?? '')
/** Marks the trigger while one of the menu's own pages is shown. */
const current = computed(() => route.name === 'account' || route.name === 'preferences')

async function signOut(): Promise<void> {
  try {
    await session.signOut()
  } finally {
    schema.reset()
    preferences.reset()
    toasts.clear()
    await router.replace({ name: 'login' })
  }
}
</script>

<template>
  <DropdownMenuRoot :modal="false">
    <DropdownMenuTrigger
      class="account-menu-trigger"
      :class="{ 'account-menu-trigger--current': current }"
      :aria-label="t('panel.nav.accountMenu', { name })"
    >
      <span
        class="account-menu-trigger__avatar"
        :style="{ background: avatarColor(name) }"
        aria-hidden="true"
        >{{ initials(name) }}</span
      >
      <span class="account-menu-trigger__name">{{ name }}</span>
    </DropdownMenuTrigger>
    <DropdownMenuPortal>
      <DropdownMenuContent class="account-menu" side="top" align="start" :side-offset="4">
        <DropdownMenuItem class="account-menu__item" @select="router.push({ name: 'account' })">
          <AppIcon :icon="UserRound" />
          {{ t('panel.account.title') }}
        </DropdownMenuItem>
        <DropdownMenuItem class="account-menu__item" @select="router.push({ name: 'preferences' })">
          <AppIcon :icon="SlidersHorizontal" />
          {{ t('panel.preferences.title') }}
        </DropdownMenuItem>
        <DropdownMenuSeparator class="account-menu__separator" />
        <DropdownMenuItem class="account-menu__item" @select="signOut">
          <AppIcon :icon="LogOut" />
          {{ t('panel.nav.signOut') }}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenuPortal>
  </DropdownMenuRoot>
</template>

<style lang="scss" scoped>
.account-menu-trigger {
  display: flex;
  flex: 1;
  gap: var(--space-xs);
  align-items: center;
  min-width: 0;
  margin-left: calc(-1 * var(--space-2xs));
  padding: var(--space-2xs);
  font: inherit;
  color: inherit;
  text-align: left;
  background: none;
  border: 0;
  border-radius: var(--radius-s);
  cursor: pointer;

  &:hover,
  &[data-state='open'],
  &--current {
    background: var(--color-hover);
  }

  &:focus-visible {
    outline: 2px solid var(--color-accent);
    outline-offset: 1px;
  }

  &__avatar {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.375rem;
    height: 1.375rem;
    font-size: var(--text-2xs);
    font-weight: 600;
    color: #fff;
    background: var(--color-muted);
    border-radius: 50%;
  }

  &__name {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-s);
    color: var(--color-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>

<!-- Not scoped: the menu renders in a portal at the end of <body>. -->
<style lang="scss">
.account-menu {
  z-index: 60;
  min-width: 13rem;
  padding: var(--space-2xs);
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);
  box-shadow: var(--shadow-overlay);

  &__item {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: 1.875rem;
    padding: 0 var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-text);
    border-radius: var(--radius-s);
    outline: none;
    cursor: pointer;
    user-select: none;

    .app-icon {
      color: var(--color-muted);
    }

    &[data-highlighted] {
      background: var(--color-hover);
    }
  }

  &__separator {
    height: 1px;
    margin: var(--space-2xs) calc(var(--space-2xs) * -1);
    background: var(--color-border);
  }
}
</style>
