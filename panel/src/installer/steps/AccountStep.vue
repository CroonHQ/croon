<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import ChoiceList from '../ChoiceList.vue'
import { useFieldError, useInstallerContext } from '../context'
import InstallStep from '../InstallStep.vue'
import ProjectNotice from '../ProjectNotice.vue'

const installer = useInstallerContext()
const form = installer.form
const fieldError = useFieldError(installer)
const { t } = useI18n()

const environments = computed(() =>
  (installer.status.value?.environments ?? []).map((environment) => ({
    value: environment,
    label: t(`install.account.environments.${environment}.label`),
    help: t(`install.account.environments.${environment}.help`),
  })),
)

const schemaEditingOptions = computed(() =>
  (['open', 'locked'] as const).map((editing) => ({
    value: editing,
    label: t(`install.account.schemaEditingOptions.${editing}.label`),
    help: t(`install.account.schemaEditingOptions.${editing}.help`),
  })),
)
</script>

<template>
  <InstallStep
    :title="t('install.steps.account')"
    :intro="t('install.account.intro')"
    @submit="installer.install()"
  >
    <p v-if="installer.errors.value.form" class="account__alert" role="alert">
      {{ t('install.errors.unexpected') }}
    </p>

    <ProjectNotice />

    <ChoiceList
      v-model="form.environment"
      name="environment"
      :legend="t('install.account.environment')"
      :hint="t('install.account.settingsHint')"
      :options="environments"
    />

    <ChoiceList
      v-model="form.schemaEditing"
      name="schema-editing"
      :legend="t('install.account.schemaEditing')"
      :hint="t('install.account.settingsHint')"
      :options="schemaEditingOptions"
    />

    <FormField
      id="admin-name"
      v-slot="{ describedBy }"
      :label="t('install.account.name')"
      :error="fieldError('admin.name')"
    >
      <input
        id="admin-name"
        v-model.trim="form.admin.name"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('admin.name'))"
        autocomplete="name"
        required
      />
    </FormField>
    <FormField
      id="admin-email"
      v-slot="{ describedBy }"
      :label="t('install.account.email')"
      :error="fieldError('admin.email')"
    >
      <input
        id="admin-email"
        v-model.trim="form.admin.email"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('admin.email'))"
        type="email"
        autocomplete="email"
        required
      />
    </FormField>
    <FormField
      id="admin-password"
      v-slot="{ describedBy }"
      :label="t('install.account.password')"
      :hint="
        t('install.account.passwordHint', { min: installer.status.value?.passwordMinLength ?? 0 })
      "
      :error="fieldError('admin.password')"
    >
      <input
        id="admin-password"
        v-model="form.admin.password"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('admin.password'))"
        type="password"
        autocomplete="new-password"
        :minlength="installer.status.value?.passwordMinLength"
        required
      />
    </FormField>

    <template #actions>
      <AppButton variant="secondary" @click="installer.move(-1)">
        {{ t('install.back') }}
      </AppButton>
      <AppButton type="submit" :busy="installer.submitting.value">
        {{ t('install.account.submit') }}
      </AppButton>
    </template>
  </InstallStep>
</template>

<style lang="scss" scoped>
.account__alert {
  margin: 0;
  color: var(--color-danger);
}
</style>
