<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import { recordTitle } from '../content/recordTitle'
import type { EditorRecord } from '../content/types'
import type { Locale, LocaleCheck, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'

/**
 * Asks before making languages public while published records have
 * required fields empty in them: those records stay published, and sites
 * read the primary language's value where one is empty until it is filled.
 * A language that also becomes the primary one has nothing to fall back
 * on, so its empty values show as empty until filled. Each language lists
 * its models with links to sample records, named as the record list names
 * them once loaded.
 */
const props = defineProps<{
  /** The checks of the languages being made public that have such records. */
  checks: LocaleCheck[]
  /** The languages as they will be saved, the primary one first. */
  locales: Locale[]
}>()

const emit = defineEmits<{ confirm: [] }>()
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const router = useRouter()
const schema = useSchema()
/** Titles of the sampled records, by ID, once loaded. */
const titles = ref<Record<string, string>>({})

const title = computed(() =>
  props.checks.length === 1
    ? t('panel.languages.makePublic.title', { name: languageName(props.checks[0]?.code ?? '') })
    : t('panel.languages.makePublic.titleMany'),
)

/** Each check with its models as the schema has them; a model deleted since stays unnamed. */
const rows = computed(() =>
  props.checks.map((check) => ({
    check,
    models: check.models.map((entry) => ({ ...entry, model: modelOf(entry.modelId) })),
  })),
)

watch(open, async (isOpen) => {
  if (!isOpen) return

  titles.value = {}
  await loadTitles()
})

function languageName(code: string): string {
  return props.locales.find((locale) => locale.code === code)?.name ?? code
}

function modelOf(id: string): Model | undefined {
  return schema.modelById(id)
}

/** Names the samples model by model; their IDs stay the fallback. */
async function loadTitles(): Promise<void> {
  const primary = schema.localeCodes.value[0] ?? 'en'
  const samples = new Map<string, Set<string>>()

  for (const check of props.checks) {
    for (const entry of check.models) {
      const ids = samples.get(entry.modelId) ?? new Set<string>()
      entry.samples.forEach((id) => ids.add(id))
      samples.set(entry.modelId, ids)
    }
  }

  await Promise.all(
    [...samples].map(async ([modelId, ids]) => {
      const model = modelOf(modelId)

      if (!model) return

      try {
        const { records } = await operation<{ records: EditorRecord[] }>('records.list', {
          modelId,
          ids: [...ids],
          limit: 100,
        })
        titles.value = {
          ...titles.value,
          ...Object.fromEntries(
            records.map((record) => [record.id, recordTitle(record, model, primary)]),
          ),
        }
      } catch {
        // Without titles the samples show their IDs.
      }
    }),
  )
}

function sampleLabel(id: string): string {
  return titles.value[id] || id.slice(-8)
}

function recordHref(model: Model, id: string): string {
  return router.resolve({ name: 'record', params: { model: model.apiKey, id } }).href
}

/** The message of a language, which has no fallback once it is the primary one. */
function summary(check: LocaleCheck): string {
  const key = props.locales[0]?.code === check.code ? 'summaryPrimary' : 'summary'

  return t(
    `panel.languages.makePublic.${key}`,
    { n: check.total, name: languageName(check.code) },
    check.total,
  )
}

function confirm(): void {
  open.value = false
  emit('confirm')
}
</script>

<template>
  <AppDialog v-model:open="open" :title="title">
    <div class="make-public">
      <section v-for="{ check, models } in rows" :key="check.code" class="make-public__language">
        <p class="make-public__summary">{{ summary(check) }}</p>
        <ul class="make-public__models">
          <li v-for="entry in models" :key="entry.modelId" class="make-public__model">
            <strong>{{
              t(
                'panel.languages.makePublic.model',
                { name: entry.model?.label ?? entry.modelId, n: entry.count },
                entry.count,
              )
            }}</strong>
            <span class="make-public__samples">
              <template v-for="id in entry.samples" :key="id">
                <a
                  v-if="entry.model"
                  class="make-public__sample"
                  :href="recordHref(entry.model, id)"
                  :aria-label="t('panel.conversion.openRecord', { name: sampleLabel(id) })"
                  target="_blank"
                  rel="noopener"
                  >{{ sampleLabel(id) }}</a
                >
                <span v-else class="make-public__sample make-public__sample--plain">{{
                  sampleLabel(id)
                }}</span>
              </template>
            </span>
          </li>
        </ul>
      </section>
      <footer class="make-public__actions">
        <AppButton variant="secondary" @click="open = false">{{
          t('panel.common.cancel')
        }}</AppButton>
        <AppButton @click="confirm">{{ t('panel.languages.makePublic.confirm') }}</AppButton>
      </footer>
    </div>
  </AppDialog>
</template>

<style lang="scss" scoped>
.make-public {
  display: grid;
  gap: var(--space-m);

  &__language {
    display: grid;
    gap: var(--space-xs);
  }

  &__summary {
    margin: 0;
  }

  &__models {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__model {
    display: grid;
    gap: var(--space-2xs);
    padding: var(--space-s);
    border: 1px solid var(--color-border);
    border-left: 3px solid var(--color-warning-fill);
    border-radius: var(--radius);

    strong {
      font-weight: 500;
    }
  }

  &__samples {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-xs);
  }

  &__sample {
    font-size: var(--text-s);
    color: var(--color-accent);

    &--plain {
      color: var(--color-muted);
    }
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
