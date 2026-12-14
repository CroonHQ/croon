<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import ChoiceList from '../ChoiceList.vue'
import { useFieldError, useInstallerContext } from '../context'
import InstallStep from '../InstallStep.vue'

const installer = useInstallerContext()
const database = installer.form.database
const fieldError = useFieldError(installer)
const { t } = useI18n()

const drivers = computed(() =>
  (installer.status.value?.drivers ?? []).map((driver) => ({
    value: driver,
    label: t(`install.database.drivers.${driver}.label`),
    help: t(`install.database.drivers.${driver}.help`),
  })),
)
</script>

<template>
  <InstallStep
    :title="t('install.steps.database')"
    :intro="t('install.database.intro')"
    @submit="installer.goTo('package')"
  >
    <p v-if="fieldError('database')" class="database__alert" role="alert">
      {{ fieldError('database') }}
    </p>

    <ChoiceList
      v-model="database.driver"
      name="driver"
      :legend="t('install.database.driver')"
      :options="drivers"
    />

    <template v-if="database.driver === 'mysql'">
      <div class="database__server">
        <FormField
          id="database-host"
          v-slot="{ describedBy }"
          :label="t('install.database.host')"
          :error="fieldError('database.host')"
        >
          <input
            id="database-host"
            v-model.trim="database.host"
            :aria-describedby="describedBy"
            :aria-invalid="Boolean(fieldError('database.host'))"
            autocomplete="off"
            required
          />
        </FormField>
        <FormField
          id="database-port"
          v-slot="{ describedBy }"
          :label="t('install.database.port')"
          :error="fieldError('database.port')"
        >
          <input
            id="database-port"
            v-model.number="database.port"
            :aria-describedby="describedBy"
            :aria-invalid="Boolean(fieldError('database.port'))"
            type="number"
            min="1"
            max="65535"
          />
        </FormField>
      </div>
      <FormField
        id="database-name"
        v-slot="{ describedBy }"
        :label="t('install.database.name')"
        :error="fieldError('database.name')"
      >
        <input
          id="database-name"
          v-model.trim="database.name"
          :aria-describedby="describedBy"
          :aria-invalid="Boolean(fieldError('database.name'))"
          autocomplete="off"
          required
        />
      </FormField>
      <FormField
        id="database-user"
        v-slot="{ describedBy }"
        :label="t('install.database.user')"
        :error="fieldError('database.user')"
      >
        <input
          id="database-user"
          v-model.trim="database.user"
          :aria-describedby="describedBy"
          :aria-invalid="Boolean(fieldError('database.user'))"
          autocomplete="off"
          required
        />
      </FormField>
      <FormField id="database-password" :label="t('install.database.password')">
        <input
          id="database-password"
          v-model="database.password"
          type="password"
          autocomplete="off"
        />
      </FormField>
    </template>

    <FormField
      id="database-prefix"
      v-slot="{ describedBy }"
      :label="t('install.database.prefix')"
      :hint="t('install.database.prefixHint')"
      :error="fieldError('database.prefix')"
    >
      <input
        id="database-prefix"
        v-model.trim="database.prefix"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('database.prefix'))"
        autocomplete="off"
        spellcheck="false"
      />
    </FormField>

    <template #actions>
      <AppButton variant="secondary" @click="installer.goTo('requirements')">
        {{ t('install.back') }}
      </AppButton>
      <AppButton type="submit">{{ t('install.continue') }}</AppButton>
    </template>
  </InstallStep>
</template>

<style lang="scss" scoped>
.database {
  &__alert {
    margin: 0;
    color: var(--color-danger);
  }

  &__server {
    display: grid;
    grid-template-columns: 1fr 7rem;
    gap: var(--space-m);
  }
}
</style>
