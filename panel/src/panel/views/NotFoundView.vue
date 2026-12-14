<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'

/** Shown for addresses the panel does not know. */
const { t } = useI18n()
</script>

<template>
  <PageColumn class="not-found">
    <PageHeader :title="t('panel.notFound.title')" />
    <p class="not-found__text">
      <RouterLink :to="{ name: 'dashboard' }">{{ t('panel.notFound.back') }}</RouterLink>
    </p>
  </PageColumn>
</template>

<style lang="scss" scoped>
.not-found__text {
  margin: 0;

  a {
    color: var(--color-accent);
  }
}
</style>
