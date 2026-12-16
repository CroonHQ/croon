<script setup lang="ts">
import { onMounted, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useInstallerContext } from '../context'
import ProjectNotice from '../ProjectNotice.vue'

const installer = useInstallerContext()
const { t } = useI18n()
const heading = useTemplateRef('heading')

onMounted(() => heading.value?.focus())
</script>

<template>
  <section class="done">
    <h2 ref="heading" class="done__title" tabindex="-1">{{ t('install.done.title') }}</h2>
    <p class="done__text">{{ t('install.done.text') }}</p>
    <ProjectNotice />
    <a class="done__link" :href="installer.adminUrl.value">{{ t('install.done.link') }}</a>
  </section>
</template>

<style lang="scss" scoped>
.done {
  display: grid;
  gap: var(--space-m);

  &__title {
    margin: 0;
    font-size: var(--text-l);

    &:focus {
      outline: none;
    }
  }

  &__text {
    margin: 0;
  }

  &__link {
    display: inline-flex;
    align-items: center;
    justify-self: start;
    height: var(--control-height);
    padding: 0 var(--space-s);
    font-size: var(--text-s);
    font-weight: 500;
    color: var(--color-on-accent);
    text-decoration: none;
    background: var(--color-accent);
    border-radius: var(--radius);

    &:hover {
      background: var(--color-accent-hover);
    }
  }
}
</style>
