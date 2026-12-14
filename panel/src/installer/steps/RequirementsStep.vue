<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import { config } from '../../shared/config'
import { useInstallerContext } from '../context'
import InstallStep from '../InstallStep.vue'
import { nginxRules } from '../nginx'

const installer = useInstallerContext()
const { t } = useI18n()

/** The rules for this installation's folder, from the domain root or a subfolder. */
const rules = nginxRules(new URL(`${config.baseUrl}/`, window.location.href).pathname)
const copied = ref(false)

async function copyRules(): Promise<void> {
  try {
    await navigator.clipboard.writeText(rules)
    copied.value = true
    window.setTimeout(() => {
      copied.value = false
    }, 2000)
  } catch {
    // Without clipboard access the rules stay selectable on the page.
    copied.value = false
  }
}

const items = computed(() =>
  (installer.status.value?.requirements ?? []).map((requirement) => ({
    ...requirement,
    label: t(`install.requirements.items.${requirement.id}.label`),
    help: t(`install.requirements.items.${requirement.id}.help`, { value: requirement.value }),
    state: requirement.passed ? 'passed' : requirement.required ? 'failed' : 'warning',
  })),
)

const privacy = computed(() => {
  const exposed = installer.exposedPaths.value

  if (exposed === null) return { state: 'checking', help: '' }

  return exposed.length === 0
    ? { state: 'passed', help: '' }
    : {
        state: 'failed',
        help: t('install.requirements.privacy.help', { paths: exposed.join(', ') }),
      }
})
</script>

<template>
  <InstallStep
    :title="t('install.steps.requirements')"
    :intro="t('install.requirements.intro')"
    @submit="installer.goTo('database')"
  >
    <p v-if="installer.errors.value.requirements" class="requirements__alert" role="alert">
      {{ t('install.errors.not_met') }}
    </p>
    <ul class="requirements" aria-live="polite">
      <li
        v-for="item in items"
        :key="item.id"
        class="requirements__item"
        :class="`requirements__item--${item.state}`"
      >
        <span class="requirements__label">
          {{ item.label }}
          <span class="requirements__kind">
            {{
              item.required
                ? t('install.requirements.required')
                : t('install.requirements.recommended')
            }}
          </span>
        </span>
        <span class="requirements__state">
          {{ item.passed ? t('install.requirements.passed') : t('install.requirements.failed') }}
        </span>
        <span v-if="!item.passed" class="requirements__help">{{ item.help }}</span>
      </li>
      <li class="requirements__item" :class="`requirements__item--${privacy.state}`">
        <span class="requirements__label">
          {{ t('install.requirements.privacy.label') }}
          <span class="requirements__kind">{{ t('install.requirements.required') }}</span>
        </span>
        <span class="requirements__state">
          <template v-if="privacy.state === 'checking'">
            {{ t('install.requirements.privacy.checking') }}
          </template>
          <template v-else-if="privacy.state === 'passed'">{{
            t('install.requirements.passed')
          }}</template>
          <template v-else>{{ t('install.requirements.failed') }}</template>
        </span>
        <span v-if="privacy.help" class="requirements__help">{{ privacy.help }}</span>
      </li>
    </ul>

    <section
      v-if="privacy.state === 'failed'"
      class="server-rules"
      aria-labelledby="server-rules-title"
    >
      <h3 id="server-rules-title" class="server-rules__title">
        {{ t('install.requirements.server.title') }}
      </h3>
      <p class="server-rules__text">{{ t('install.requirements.server.apache') }}</p>
      <p class="server-rules__text">{{ t('install.requirements.server.nginx') }}</p>
      <div class="server-rules__code">
        <pre tabindex="0"><code>{{ rules }}</code></pre>
        <AppButton class="server-rules__copy" variant="secondary" @click="copyRules">
          {{
            copied ? t('install.requirements.server.copied') : t('install.requirements.server.copy')
          }}
        </AppButton>
      </div>
      <p class="server-rules__text">{{ t('install.requirements.server.bodySize') }}</p>
      <p class="server-rules__text">{{ t('install.requirements.server.guide') }}</p>
    </section>

    <template #actions>
      <AppButton variant="secondary" @click="installer.load()">
        {{ t('install.requirements.recheck') }}
      </AppButton>
      <AppButton type="submit" :disabled="!installer.requirementsMet.value">
        {{ t('install.continue') }}
      </AppButton>
    </template>
  </InstallStep>
</template>

<style lang="scss" scoped>
.requirements {
  display: grid;
  margin: 0;
  padding: 0;
  list-style: none;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);

  &__alert {
    margin: 0;
    color: var(--color-danger);
  }

  &__item {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: var(--space-2xs) var(--space-m);
    align-items: center;
    padding: var(--space-s) var(--space-m);
    font-size: var(--text-s);

    & + & {
      border-top: 1px solid var(--color-border);
    }
  }

  &__kind {
    margin-left: var(--space-xs);
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__state {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;
    padding: 0.0625rem var(--space-xs) 0.0625rem 0.375rem;
    font-size: var(--text-xs);
    font-weight: 500;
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
  }

  &__item--passed &__state {
    color: var(--color-success);
    background: var(--color-success-soft);
  }

  &__item--warning &__state {
    color: var(--color-warning);
    background: var(--color-warning-soft);
  }

  &__item--failed &__state {
    color: var(--color-danger);
    background: var(--color-danger-soft);
  }

  &__help {
    grid-column: 1 / -1;
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}

.server-rules {
  display: grid;
  gap: var(--space-xs);
  min-width: 0;

  &__title {
    margin: 0;
    font-size: var(--text-m);
  }

  &__text {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__code {
    position: relative;
    min-width: 0;

    pre {
      max-height: 18rem;
      margin: 0;
      padding: var(--space-s) var(--space-m);
      overflow: auto;
      font-size: var(--text-xs);
      line-height: 1.5;
      background: var(--color-surface);
      border: 1px solid var(--color-border);
      border-radius: var(--radius-l);

      &:focus-visible {
        outline: 2px solid var(--color-accent);
        outline-offset: 2px;
      }
    }
  }

  &__copy {
    position: absolute;
    top: var(--space-xs);
    right: var(--space-xs);
  }
}
</style>
