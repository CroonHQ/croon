<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import TabIntro from '../components/TabIntro.vue'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { usePreviews } from './usePreviews'

/**
 * Settings › Integrations › Previews, for admins: the address of the
 * site's preview route, where the editor's "Open preview" sends people to
 * see their saved draft. An empty address turns previews off.
 */
const { t } = useI18n()
const toasts = useToasts()
const previews = usePreviews()

const EXAMPLE_ADDRESS = 'https://example.com/api/preview'
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const entryUrl = ref('')
const errors = useFormErrors(['entryUrl'])
const saving = ref(false)

async function load(): Promise<void> {
  try {
    const settings = await operation<{ entryUrl: string | null }>('previews.settings.get')

    entryUrl.value = settings.entryUrl ?? ''
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function save(): Promise<void> {
  saving.value = true
  errors.clear()

  try {
    const saved = await operation<{ entryUrl: string | null }>('previews.settings.update', {
      entryUrl: entryUrl.value.trim(),
    })

    entryUrl.value = saved.entryUrl ?? ''
    previews.set(saved.entryUrl)
    toasts.show(t(saved.entryUrl === null ? 'panel.previews.turnedOff' : 'panel.previews.saved'))
  } catch (error) {
    errors.capture(error)
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="previews" :aria-busy="loadState === 'loading'">
    <TabIntro :description="t('panel.previews.intro')" />
    <p v-if="loadState === 'failed'" class="previews__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <form v-if="loadState === 'ready'" class="previews__card" novalidate @submit.prevent="save">
      <p v-if="errors.message.value" class="previews__error" role="alert">
        {{ errors.message.value }}
      </p>
      <FormField
        id="previews-entry-url"
        v-slot="{ describedBy }"
        :label="t('panel.previews.entryUrl')"
        :hint="t('panel.previews.hint')"
        :error="
          errors.fieldError('entryUrl', {
            invalid: t('panel.previews.invalid'),
            too_long: t('panel.previews.tooLong'),
          })
        "
      >
        <input
          id="previews-entry-url"
          v-model="entryUrl"
          type="url"
          autocomplete="off"
          spellcheck="false"
          :placeholder="EXAMPLE_ADDRESS"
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
.previews {
  display: grid;
  gap: var(--space-l);
  padding-bottom: var(--space-xl);

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  // As wide as the column, like the tables; its field keeps the measure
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
}
</style>
