<script setup lang="ts">
import { Check, Copy } from '@lucide/vue'
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { config } from '../../shared/config'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'

/**
 * Settings › Integrations › Scheduler, for admins: the address a host's
 * cron job or an uptime monitor calls every minute so scheduled publishing
 * is punctual, when the scheduler last ran, and how many schedules are late.
 */
const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()

interface Scheduler {
  path: string
  lastRunAt: string | null
  overdue: number
}

const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const scheduler = ref<Scheduler | null>(null)
const copied = ref(false)
const address = computed(() =>
  scheduler.value ? `${window.location.origin}${config.baseUrl}${scheduler.value.path}` : '',
)

async function load(): Promise<void> {
  try {
    scheduler.value = await operation<Scheduler>('scheduler.get')
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(address.value)
    copied.value = true
  } catch {
    toasts.show(t('panel.scheduler.copyFailed'), 'error')
  }
}

onMounted(load)
</script>

<template>
  <div class="scheduler" :aria-busy="loadState === 'loading'">
    <p v-if="loadState === 'failed'" class="scheduler__error" role="alert">
      {{ t('panel.scheduler.loadFailed') }}
    </p>
    <section v-if="scheduler" class="scheduler__card" aria-labelledby="scheduler-address">
      <p class="scheduler__hint">{{ t('panel.scheduler.intro') }}</p>
      <h2 id="scheduler-address" class="scheduler__label">{{ t('panel.scheduler.address') }}</h2>
      <div class="scheduler__address">
        <code class="scheduler__endpoint" data-testid="scheduler-address">{{ address }}</code>
        <AppTooltip :text="t('panel.scheduler.copy')">
          <AppButton
            variant="ghost"
            size="icon"
            :aria-label="t('panel.scheduler.copy')"
            @click="copy"
          >
            <AppIcon :icon="copied ? Check : Copy" :size="14" />
          </AppButton>
        </AppTooltip>
        <span class="visually-hidden" role="status">{{
          copied ? t('panel.scheduler.copied') : ''
        }}</span>
      </div>
      <p class="scheduler__hint">{{ t('panel.scheduler.secret') }}</p>
      <dl class="scheduler__meta">
        <dt>{{ t('panel.scheduler.lastRun') }}</dt>
        <dd>
          {{
            scheduler.lastRunAt ? dates.dateTime(scheduler.lastRunAt) : t('panel.scheduler.never')
          }}
        </dd>
      </dl>
      <p :class="{ scheduler__late: scheduler.overdue > 0 }">
        {{ t('panel.scheduler.overdue', scheduler.overdue) }}
      </p>
    </section>
  </div>
</template>

<style lang="scss" scoped>
.scheduler {
  padding-bottom: var(--space-xl);

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__card {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-s);
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);

    p {
      margin: 0;
    }
  }

  &__hint {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__label {
    margin: 0;
    font-size: var(--text-m);
    font-weight: 600;
  }

  &__address {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
  }

  &__endpoint {
    flex: 1;
    min-width: 0;
    padding: var(--space-xs) var(--space-s);
    overflow-wrap: anywhere;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__meta {
    display: grid;
    grid-template-columns: auto 1fr;
    gap: var(--space-2xs) var(--space-s);
    margin: 0;

    dt {
      color: var(--color-muted);
    }

    dd {
      margin: 0;
    }
  }

  &__late {
    color: var(--color-warning);
  }
}
</style>
