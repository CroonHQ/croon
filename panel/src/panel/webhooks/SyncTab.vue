<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { config } from '../../shared/config'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'

/**
 * Settings › Integrations › Sync API, for admins: the address sites
 * read changes from, and how long the sync API keeps them.
 */
const { t } = useI18n()
const toasts = useToasts()

const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const retention = ref(30)
const errors = useFormErrors(['retentionDays'])
const saving = ref(false)
const syncUrl = `${window.location.origin}${config.apiBase}/sync`

async function load(): Promise<void> {
  try {
    const sync = await operation<{ retentionDays: number }>('sync.settings.get')
    retention.value = sync.retentionDays
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function save(): Promise<void> {
  saving.value = true
  errors.clear()

  try {
    await operation('sync.settings.update', { retentionDays: retention.value })
    toasts.show(t('panel.webhooks.retentionSaved'))
  } catch (error) {
    errors.capture(error)
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="sync" :aria-busy="loadState === 'loading'">
    <p v-if="loadState === 'failed'" class="sync__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <form v-if="loadState === 'ready'" class="sync__card" novalidate @submit.prevent="save">
      <p class="sync__hint">{{ t('panel.webhooks.syncIntro') }}</p>
      <p class="sync__endpoint">{{ syncUrl }}</p>
      <p v-if="errors.message.value" class="sync__error" role="alert">
        {{ errors.message.value }}
      </p>
      <FormField
        id="sync-retention"
        v-slot="{ describedBy }"
        :label="t('panel.webhooks.retention')"
        :hint="t('panel.webhooks.retentionHint')"
        :error="errors.fieldError('retentionDays')"
      >
        <input
          id="sync-retention"
          v-model.number="retention"
          type="number"
          min="1"
          max="365"
          class="sync__number"
          :aria-describedby="describedBy"
        />
      </FormField>
      <div>
        <AppButton type="submit" :busy="saving">
          {{ t('panel.common.save') }}
        </AppButton>
      </div>
    </form>
  </div>
</template>

<style lang="scss" scoped>
.sync {
  padding-bottom: var(--space-xl);

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  // As wide as the column, like the tables; its controls keep the measure
  // of a settings form.
  &__card {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-s);
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__endpoint {
    margin: 0;
    padding: var(--space-xs) var(--space-s);
    overflow-wrap: anywhere;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__number {
    width: 8rem;
  }
}
</style>
