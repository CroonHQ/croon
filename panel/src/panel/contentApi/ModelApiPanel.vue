<script setup lang="ts">
import { Play } from '@lucide/vue'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import { config } from '../../shared/config'
import { useSession } from '../auth/session'
import { useDateFormat } from '../preferences/usePreferences'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import CodeBlock from './CodeBlock.vue'
import {
  queryParameters,
  startingQueries,
  type ContentQuery,
  type StartingQuery,
} from './contentQuery'
import {
  EXAMPLE_FORMATS,
  EXAMPLE_LANGUAGES,
  exampleCode,
  hasCode,
  queryString,
  TOKEN_VARIABLE,
  type ExampleFormat,
} from './examples'
import QueryBuilder from './QueryBuilder.vue'

/**
 * A model's API panel: a Content API query built with controls
 * (`QueryBuilder`), from a few to start with, and its code for this
 * installation's address in the format chosen. Try it runs that same query
 * through `contentApi.query`, so no content token reaches the browser, and
 * shows the response the site would get, errors included. Trying needs
 * read access to the model, which the server checks again. It needs only
 * the model, so any screen can hold it.
 */
const props = defineProps<{
  model: Model
}>()

/** What Try it got back: the status and body the Content API answers with. */
interface Tried {
  status: number
  body: string
}

const { t } = useI18n()
const session = useSession()
const schema = useSchema()
const dates = useDateFormat()

const format = ref<ExampleFormat>('curl')
const tried = ref<Tried | null>(null)
const trying = ref(false)
const failed = ref(false)

const baseUrl = `${window.location.origin}${config.baseUrl}`
const locales = computed(() => schema.schema.value?.locales ?? [])
const starts = computed(() => startingQueries(props.model, locales.value))
const query = ref<ContentQuery | undefined>(starts.value[0]?.query)
const canTry = computed(() => session.canContent(props.model.id, 'read'))
/** Browser formats have no code for models that are not public. */
const showsCode = computed(() => hasCode(props.model, format.value))
const parameters = computed(() => (query.value ? parametersOf(query.value) : []))
const text = computed(() => queryString(parameters.value))
const code = computed(() => exampleCode(parameters.value, props.model, format.value, baseUrl) ?? '')

watch(
  () => props.model.id,
  () => {
    query.value = starts.value[0]?.query
  },
)

// A response belongs to the query it answered.
watch([() => props.model.id, text], () => {
  tried.value = null
  failed.value = false
})

function parametersOf(source: ContentQuery) {
  return queryParameters(source, props.model, locales.value, dates.display.value.timeZone)
}

/** The starting query shown, until a control changes it. */
const start = computed(
  () =>
    starts.value.find(({ query: source }) => queryString(parametersOf(source)) === text.value)
      ?.kind ?? '',
)

function startFrom(event: Event): void {
  const kind = (event.target as HTMLSelectElement).value

  query.value = starts.value.find((item) => item.kind === kind)?.query
}

function title({ kind, field, query: source }: StartingQuery): string {
  const name = field?.label ?? ''

  if (kind !== 'sort') return t(`panel.apiExamples.${kind}.title`, { name })

  const language = locales.value.find((locale) => locale.code === source.locale)?.name
  // In the primary language, the query asks for none.
  const key = `${field ? 'title' : 'newest'}${language ? '' : 'AnyLanguage'}`

  return t(`panel.apiExamples.sort.${key}`, { name, language })
}

async function tryQuery(): Promise<void> {
  const model = props.model.apiKey
  const sent = text.value
  const isCurrent = () => model === props.model.apiKey && sent === text.value
  trying.value = true
  failed.value = false

  try {
    const body = await operation<unknown>('contentApi.query', { model, query: sent })

    if (isCurrent()) tried.value = { status: 200, body: JSON.stringify(body, null, 2) }
  } catch (error) {
    if (!isCurrent()) return

    tried.value =
      error instanceof ApiError
        ? { status: error.status, body: JSON.stringify(error.details, null, 2) }
        : null
    failed.value = tried.value === null
  } finally {
    trying.value = false
  }
}
</script>

<template>
  <div class="model-api">
    <p class="model-api__intro">
      {{ t('panel.apiExamples.intro') }}
      <template v-if="model.publicRead">{{ t('panel.apiExamples.public') }}</template>
      <template v-else>
        {{ t('panel.apiExamples.token', { variable: TOKEN_VARIABLE }) }}
      </template>
    </p>

    <div class="model-api__workspace">
      <section v-if="query" class="model-api__column" :aria-label="t('panel.apiExamples.query')">
        <header class="model-api__header">
          <h3 class="model-api__title">{{ t('panel.apiExamples.query') }}</h3>
          <select
            v-if="starts.length > 1"
            class="model-api__select"
            :aria-label="t('panel.apiExamples.startFrom')"
            :value="start"
            @change="startFrom"
          >
            <option v-if="start === ''" value="" disabled>
              {{ t('panel.apiExamples.custom') }}
            </option>
            <option v-for="item in starts" :key="item.kind" :value="item.kind">
              {{ title(item) }}
            </option>
          </select>
        </header>
        <QueryBuilder :key="model.id" v-model="query" :model="model" />
      </section>

      <section
        class="model-api__column model-api__column--code"
        :aria-label="t('panel.apiExamples.code')"
      >
        <header class="model-api__header">
          <h3 class="model-api__title">{{ t('panel.apiExamples.code') }}</h3>
          <select
            v-model="format"
            class="model-api__select"
            :aria-label="t('panel.apiExamples.format')"
          >
            <option v-for="item in EXAMPLE_FORMATS" :key="item" :value="item">
              {{ t(`panel.apiExamples.formats.${item}`) }}
            </option>
          </select>
        </header>
        <p v-if="!showsCode" class="model-api__browser" role="status">
          {{ t('panel.apiExamples.browserOnlyPublic') }}
        </p>
        <CodeBlock
          v-else
          :code="code"
          :label="t(`panel.apiExamples.formats.${format}`)"
          :language="EXAMPLE_LANGUAGES[format]"
        />
        <div class="model-api__actions">
          <AppButton variant="primary" :busy="trying" :disabled="!canTry" @click="tryQuery">
            <AppIcon :icon="Play" />
            {{ t('panel.apiExamples.try') }}
          </AppButton>
          <span v-if="!canTry" class="model-api__hint">
            {{ t('panel.apiExamples.cannotTry') }}
          </span>
        </div>
        <p v-if="failed" class="model-api__error" role="alert">
          {{ t('panel.errors.unexpected') }}
        </p>
        <section
          v-if="tried"
          class="model-api__response"
          :aria-label="t('panel.apiExamples.response')"
        >
          <p
            class="model-api__status"
            :class="{ 'model-api__status--error': tried.status >= 400 }"
            role="status"
          >
            {{ t('panel.apiExamples.status', { status: tried.status }) }}
          </p>
          <pre class="model-api__body" tabindex="0"><code>{{ tried.body }}</code></pre>
        </section>
      </section>
    </div>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.model-api {
  display: grid;
  gap: var(--space-l);
  padding-bottom: var(--space-xl);
  container-type: inline-size;

  &__intro,
  &__browser,
  &__title,
  &__status,
  &__error {
    margin: 0;
  }

  &__intro {
    max-width: 44rem;
    color: var(--color-muted);
  }

  &__hint {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  // The query beside its code, or above it where both do not fit.
  &__workspace {
    display: grid;
    gap: var(--space-xl);
    align-items: start;

    @container (width >= 44rem) {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  &__column {
    display: grid;
    gap: var(--space-m);
    min-width: 0;
  }

  // The code stays in sight while the rows beside it are changed.
  &__column--code {
    @container (width >= 44rem) {
      position: sticky;
      top: calc(var(--sticky-blocks-top, 0px) + var(--space-m));
    }
  }

  &__header {
    display: flex;
    gap: var(--space-m);
    align-items: center;
    justify-content: space-between;
    min-width: 0;
  }

  &__title {
    font-size: var(--text-l);
    font-weight: 600;
  }

  &__select {
    @include text-control;
    @include select-chevron;

    width: auto;
    min-width: 0;
    font-size: var(--text-s);
    text-overflow: ellipsis;
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__error {
    color: var(--color-danger);
  }

  &__response {
    display: grid;
    gap: var(--space-2xs);
    min-width: 0;
  }

  &__status {
    font-size: var(--text-s);
    font-weight: 600;
    color: var(--color-success);

    &--error {
      color: var(--color-danger);
    }
  }

  &__body {
    max-height: 24rem;
    margin: 0;
    padding: var(--space-s) var(--space-m);
    overflow: auto;
    font-family: var(--font-mono);
    font-size: var(--text-s);
    line-height: 1.5;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }
}
</style>
