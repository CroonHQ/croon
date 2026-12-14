<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue'
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import AppNotice from '../../shared/components/AppNotice.vue'
import { useSession } from '../auth/session'
import { useTeamPresence } from './teamPresence'

/**
 * The notice above every screen, for people who manage the team, while
 * someone is suspended: Croon Community lets only its administrator sign
 * in, so the others wait for Croon Pro or to be deleted, with a link to
 * Settings › Team. It counts again after someone is deleted, and is never
 * shown to anyone else.
 */
const { t } = useI18n()
const session = useSession()
const { load, suspended } = useTeamPresence()

onMounted(() => {
  if (session.can('users.manage')) void load()
})
</script>

<template>
  <div v-if="suspended > 0" class="suspended-notice">
    <AppNotice tone="warning" :icon="TriangleAlert">
      <span class="suspended-notice__text">
        {{ t('panel.users.suspendedNotice', suspended) }}
        <RouterLink :to="{ name: 'team' }">{{ t('panel.users.suspendedNoticeLink') }}</RouterLink>
      </span>
    </AppNotice>
  </div>
</template>

<style lang="scss" scoped>
.suspended-notice {
  padding: var(--space-m) var(--page-gutter) 0;

  // A shorter line reads more easily across the full width of the screen.
  &__text {
    display: block;
    max-width: 80%;
  }
}
</style>
