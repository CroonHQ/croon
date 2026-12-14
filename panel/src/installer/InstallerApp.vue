<script setup lang="ts">
import { computed, onMounted, provide } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../shared/components/AppButton.vue'
import LanguageSwitcher from '../shared/components/LanguageSwitcher.vue'
import { config } from '../shared/config'
import AccountStep from './steps/AccountStep.vue'
import DatabaseStep from './steps/DatabaseStep.vue'
import DoneStep from './steps/DoneStep.vue'
import PackageStep from './steps/PackageStep.vue'
import RequirementsStep from './steps/RequirementsStep.vue'
import RestoreStep from './steps/RestoreStep.vue'
import { INSTALL_STEPS, installerKey, useInstaller } from './useInstaller'

const installer = useInstaller()
provide(installerKey, installer)

const { t } = useI18n()
const { loadState, step } = installer
const adminUrl = `${config.baseUrl}/admin/`

const progress = computed(() => {
  const current = step.value

  if (current === 'done' || current === 'restore') return ''

  return t('install.progress', {
    current: INSTALL_STEPS.indexOf(current) + 1,
    total: INSTALL_STEPS.length,
    name: t(`install.steps.${current}`),
  })
})

onMounted(() => installer.load())
</script>

<template>
  <main class="installer">
    <div class="installer__card">
      <div class="installer__brand">
        <span class="installer__logo" aria-hidden="true">C</span>
        <h1 class="installer__title">{{ t('install.title') }}</h1>
      </div>

      <p v-if="loadState === 'loading'" class="installer__message" aria-live="polite">
        {{ t('install.loading') }}
      </p>

      <div v-else-if="loadState === 'failed'" class="installer__message" role="alert">
        <p>{{ t('install.loadFailed') }}</p>
        <AppButton @click="installer.load()">{{ t('install.retry') }}</AppButton>
      </div>

      <div v-else-if="loadState === 'installed'" class="installer__message">
        <h2 class="installer__subtitle">{{ t('install.alreadyInstalled.title') }}</h2>
        <a :href="adminUrl">{{ t('install.alreadyInstalled.link') }}</a>
      </div>

      <template v-else>
        <p v-if="progress" class="installer__progress">{{ progress }}</p>
        <RequirementsStep v-if="step === 'requirements'" />
        <DatabaseStep v-else-if="step === 'database'" />
        <PackageStep v-else-if="step === 'package'" />
        <AccountStep v-else-if="step === 'account'" />
        <RestoreStep v-else-if="step === 'restore'" />
        <DoneStep v-else />
      </template>
    </div>
    <div class="installer__language">
      <LanguageSwitcher :label="t('install.language')" />
    </div>
  </main>
</template>

<style lang="scss" scoped>
.installer {
  min-height: 100vh;
  min-height: 100dvh;
  padding: var(--space-xl) var(--space-m);
  background: var(--color-surface);

  &__card {
    display: grid;
    gap: var(--space-l);
    max-width: 36rem;
    margin: 0 auto;
    padding: 2rem;
    background: var(--color-background);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow);
  }

  &__language {
    display: flex;
    justify-content: center;
    margin-top: var(--space-m);
  }

  &__brand {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__logo {
    display: grid;
    flex: none;
    place-items: center;
    width: 2rem;
    height: 2rem;
    font-weight: 600;
    color: var(--color-on-accent);
    background: var(--color-accent);
    border-radius: var(--radius-m);
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
  }

  &__subtitle {
    margin: 0 0 var(--space-s);
    font-size: var(--text-l);
  }

  &__message {
    margin: 0;

    a {
      color: var(--color-accent);
    }
  }

  &__progress {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 500;
    color: var(--color-faint);
  }
}

@media (width < 40rem) {
  .installer__card {
    padding: var(--space-l) var(--space-m);
  }
}
</style>
