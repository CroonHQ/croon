<script setup lang="ts">
import { computed, onMounted, reactive, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import { useInstallerContext } from '../context'
import PackageChoice from '../PackageChoice.vue'
import { restorePercent, restoreStage } from '../restore'

const installer = useInstallerContext()
const restore = installer.restore
const { t, te } = useI18n()
const heading = useTemplateRef('heading')

const signIn = reactive({ email: '', password: '' })
const password = ref('')
const chosen = ref<string | null>(null)

const job = computed(() => restore.state.value?.job ?? null)
const packages = computed(() => restore.state.value?.packages ?? [])
const percent = computed(() => (job.value === null ? null : restorePercent(job.value)))

/** Why the restore stopped: the last request that failed, or the restore's own error. */
const problem = computed(() => {
  const reason = restore.failure.value ?? job.value?.error ?? null

  if (reason === null) return null

  const key = `install.restore.errors.${reason}`

  return te(key)
    ? t(key, { count: job.value?.report.problemCount ?? 0 })
    : t('install.restore.errors.unexpected')
})

function fieldError(field: string): string | undefined {
  const code = restore.errors.value[field]

  if (code === undefined) return undefined

  const key = `install.fieldErrors.${field}.${code}`

  return te(key) ? t(key) : t('install.errors.unexpected')
}

async function submitSignIn(): Promise<void> {
  await restore.signIn(signIn.email, signIn.password)
  signIn.password = ''
}

async function submitPassword(): Promise<void> {
  await restore.confirm(password.value)
  password.value = ''
}

async function submitChoice(): Promise<void> {
  if (chosen.value === null) return

  await restore.start(chosen.value, password.value)
  password.value = ''
}

onMounted(() => heading.value?.focus())
</script>

<template>
  <section class="restore" :aria-busy="restore.busy.value">
    <h2 ref="heading" class="restore__title" tabindex="-1">{{ t('install.restore.title') }}</h2>

    <form
      v-if="restore.needsSignIn.value"
      class="restore__form"
      novalidate
      @submit.prevent="submitSignIn"
    >
      <p class="restore__text">{{ t('install.restore.signIn.intro') }}</p>
      <p v-if="restore.failure.value" class="restore__alert" role="alert">
        {{ t('install.restore.signIn.failed') }}
      </p>
      <FormField id="restore-email" :label="t('install.account.email')">
        <input
          id="restore-email"
          v-model.trim="signIn.email"
          type="email"
          autocomplete="email"
          required
        />
      </FormField>
      <FormField id="restore-password" :label="t('install.account.password')">
        <input
          id="restore-password"
          v-model="signIn.password"
          type="password"
          autocomplete="current-password"
          required
        />
      </FormField>
      <div class="restore__actions">
        <AppButton type="submit" :busy="restore.busy.value">
          {{ t('install.restore.signIn.submit') }}
        </AppButton>
      </div>
    </form>

    <form
      v-else-if="
        restore.step.value === 'confirm' &&
        (restore.askPassword.value || restore.failure.value !== null)
      "
      class="restore__form"
      novalidate
      @submit.prevent="submitPassword"
    >
      <p class="restore__text">{{ t('install.restore.passwordIntro') }}</p>
      <FormField
        id="restore-package-password"
        v-slot="{ describedBy }"
        :label="t('install.package.password')"
        :hint="t('install.package.passwordHint')"
        :error="restore.failure.value ? (problem ?? undefined) : undefined"
      >
        <input
          id="restore-package-password"
          v-model="password"
          :aria-describedby="describedBy"
          :aria-invalid="Boolean(restore.failure.value)"
          type="password"
          autocomplete="off"
        />
      </FormField>
      <div class="restore__actions">
        <AppButton variant="secondary" :busy="restore.busy.value" @click="restore.cancel()">
          {{ t('install.restore.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="restore.busy.value">{{ t('install.continue') }}</AppButton>
      </div>
    </form>

    <template v-else-if="restore.step.value !== 'choose' && restore.step.value !== 'done'">
      <p v-if="job" class="restore__text" aria-live="polite">
        {{ t(`install.restore.stages.${restoreStage(job)}`) }}
      </p>
      <progress
        class="restore__progress"
        :value="percent ?? undefined"
        max="100"
        :aria-label="t('install.restore.progress')"
      />
      <p class="restore__hint">{{ t('install.restore.keepOpen') }}</p>
      <p v-if="problem" class="restore__alert" role="alert">{{ problem }}</p>
      <div v-if="problem" class="restore__actions">
        <AppButton variant="secondary" :busy="restore.busy.value" @click="restore.cancel()">
          {{ t('install.restore.cancel') }}
        </AppButton>
        <AppButton :busy="restore.busy.value" @click="restore.retry()">
          {{ t('install.retry') }}
        </AppButton>
      </div>
    </template>

    <form
      v-else-if="restore.step.value === 'choose'"
      class="restore__form"
      novalidate
      @submit.prevent="submitChoice"
    >
      <p v-if="problem" class="restore__alert" role="alert">{{ problem }}</p>
      <p class="restore__text">{{ t('install.restore.chooseIntro') }}</p>
      <PackageChoice
        v-model="chosen"
        name="restore-package"
        :legend="t('install.package.legend')"
        :packages="packages"
      />
      <FormField
        v-if="chosen !== null"
        id="restore-choice-password"
        v-slot="{ describedBy }"
        :label="t('install.package.password')"
        :hint="t('install.package.passwordHint')"
        :error="fieldError('packagePassword')"
      >
        <input
          id="restore-choice-password"
          v-model="password"
          :aria-describedby="describedBy"
          :aria-invalid="Boolean(fieldError('packagePassword'))"
          type="password"
          autocomplete="off"
        />
      </FormField>
      <p v-if="fieldError('package')" class="restore__alert" role="alert">
        {{ fieldError('package') }}
      </p>
      <div class="restore__actions">
        <AppButton variant="secondary" :busy="restore.busy.value" @click="restore.finish()">
          {{ t('install.restore.finish') }}
        </AppButton>
        <AppButton type="submit" :busy="restore.busy.value" :disabled="chosen === null">
          {{ t('install.restore.start') }}
        </AppButton>
      </div>
    </form>
  </section>
</template>

<style lang="scss" scoped>
.restore {
  display: grid;
  gap: var(--space-m);

  &__title {
    margin: 0;
    font-size: var(--text-l);

    &:focus {
      outline: none;
    }
  }

  &__form {
    display: grid;
    gap: var(--space-m);
  }

  &__text {
    margin: 0;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__alert {
    margin: 0;
    color: var(--color-danger);
  }

  &__progress {
    width: 100%;
    height: 0.5rem;
    accent-color: var(--color-accent);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    justify-content: flex-end;
  }
}
</style>
