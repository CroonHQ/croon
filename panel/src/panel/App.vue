<script setup lang="ts">
import { useRoute } from 'vue-router'
import { useSession } from './auth/session'
import AppShell from './components/AppShell.vue'

/**
 * The panel's root: signed-out screens, such as the sign-in form and the
 * pages of one-time account links, and the page where an agent asks to be
 * connected, render alone; everything else inside
 * the panel's frame.
 */
const route = useRoute()
const session = useSession()
</script>

<template>
  <RouterView v-if="!session.actor.value || route.meta.public || route.meta.standalone" />
  <AppShell v-else />
</template>
