<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import ChoiceList from '../ChoiceList.vue'
import FormField from '../../shared/components/FormField.vue'
import { useFieldError, useInstallerContext } from '../context'
import InstallStep from '../InstallStep.vue'
import PackageChoice from '../PackageChoice.vue'

const installer = useInstallerContext()
const form = installer.form
const fieldError = useFieldError(installer)
const { t } = useI18n()
const checking = ref(false)
const opening = ref(false)
/** Going on with the package was tried without its password. */
const missing = ref(false)
const passwordError = computed(
  () =>
    fieldError('packagePassword') ??
    (missing.value ? t('install.fieldErrors.packagePassword.required') : undefined),
)

const count = computed(() => installer.status.value?.packageCount ?? 0)
const packages = computed(() => installer.packages.value ?? [])
/** Packages wait in the folder, and no password has opened them yet. */
const locked = computed(() => count.value > 0 && installer.packages.value === null)
/**
 * With packages waiting: whether to go on with them, which needs the
 * password they were made with, or without them, empty or with the example.
 * Going on with them comes first, since uploading one says so.
 */
const start = ref<'package' | 'without'>('package')
const withPackage = computed(() => locked.value && start.value === 'package')
const startOptions = computed(() => [
  {
    value: 'package' as const,
    label: t('install.package.with.label', count.value),
    help: t('install.package.with.help', count.value),
  },
  {
    value: 'without' as const,
    label: t('install.package.without.label', count.value),
    help: t('install.package.without.help', count.value),
  },
])

/** Looks for packages again, after one was uploaded by FTP, and goes on with them when found. */
async function checkAgain(): Promise<void> {
  checking.value = true

  try {
    await installer.load()

    if (installer.packages.value !== null) await installer.loadPackages()

    if (locked.value) start.value = 'package'
  } finally {
    checking.value = false
  }
}

/**
 * Goes on to the account. Going on with the packages waiting, it first
 * opens them with the password typed: when the password opens one, that one is
 * chosen and the step goes on; when it opens several, they are listed here
 * to choose from.
 */
async function next(): Promise<void> {
  if (!withPackage.value) {
    installer.goTo('account')

    return
  }

  missing.value = form.packagePassword === ''

  if (missing.value) return

  opening.value = true

  try {
    await installer.loadPackages()
  } finally {
    opening.value = false
  }

  if (form.package !== null) installer.goTo('account')
}
</script>

<template>
  <InstallStep
    :title="t('install.steps.package')"
    :intro="t('install.package.intro')"
    @submit="next"
  >
    <p v-if="fieldError('package')" class="package-step__alert" role="alert">
      {{ fieldError('package') }}
    </p>
    <p v-if="fieldError('example')" class="package-step__alert" role="alert">
      {{ fieldError('example') }}
    </p>

    <template v-if="locked">
      <ChoiceList
        v-model="start"
        name="start"
        :legend="t('install.package.found', { count }, count)"
        :options="startOptions"
      />
      <FormField
        v-if="start === 'package'"
        id="package-password"
        v-slot="{ describedBy }"
        :label="t('install.package.password')"
        :hint="t('install.package.passwordHint')"
        :error="passwordError"
      >
        <input
          id="package-password"
          v-model="form.packagePassword"
          :aria-describedby="describedBy"
          :aria-invalid="Boolean(passwordError)"
          type="password"
          autocomplete="off"
          @input="missing = false"
        />
      </FormField>
    </template>

    <PackageChoice
      v-if="!withPackage"
      v-model="form.package"
      v-model:example="form.example"
      name="package"
      :legend="t('install.package.legend')"
      :packages="packages"
      :empty-label="t('install.package.empty.label')"
      :empty-help="t('install.package.empty.help')"
      :example-label="t('install.package.example.label')"
      :example-help="t('install.package.example.help')"
      :example-refusal="
        installer.status.value?.example === false ? t('install.package.example.refusal') : undefined
      "
    />

    <p v-if="!locked" class="package-step__hint">
      {{ t('install.package.upload') }}
      <AppButton variant="secondary" :busy="checking" @click="checkAgain">
        {{ t('install.requirements.recheck') }}
      </AppButton>
    </p>

    <template #actions>
      <AppButton variant="secondary" @click="installer.goTo('database')">
        {{ t('install.back') }}
      </AppButton>
      <AppButton type="submit" :busy="opening">{{ t('install.continue') }}</AppButton>
    </template>
  </InstallStep>
</template>

<style lang="scss" scoped>
.package-step {
  &__alert {
    margin: 0;
    color: var(--color-danger);
  }

  &__hint {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }
}
</style>
