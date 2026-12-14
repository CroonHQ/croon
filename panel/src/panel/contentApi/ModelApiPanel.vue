<script setup lang="ts">
import { Play } from '@lucide/vue'
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { config } from '../../shared/config'
import { useSession } from '../auth/session'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import CodeBlock from './CodeBlock.vue'
import {
  apiExamples,
  endpoint,
  EXAMPLE_FORMATS,
  EXAMPLE_LANGUAGES,
  exampleCode,
  hasCode,
  queryString,
  SAMPLE_SLUG,
  TOKEN_VARIABLE,
  type ApiExample,
  type ExampleFormat,
  type ExampleKind,
} from './examples'

/**
 * A model's API panel: copy-ready Content API requests built from its own
 * fields and API names (`examples.ts`), as curl, fetch, Vue, React, Svelte,
 * Angular, Next.js, Astro, Nuxt, or SvelteKit code for this installation's
 * address. Try it runs an example's query
 * through `contentApi.query`, so no content token reaches the browser,
 * and shows the response the site would get, errors included. Trying
 * needs read access to the model, which the server checks again.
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

const format = ref<ExampleFormat | null>('curl')
const tried = reactive(new Map<ExampleKind, Tried>())
const trying = ref<ExampleKind | null>(null)
const failed = ref<ExampleKind | null>(null)

const baseUrl = `${window.location.origin}${config.baseUrl}`
const examples = computed(() => apiExamples(props.model, schema.schema.value?.locales ?? []))
const address = computed(() => endpoint(baseUrl, props.model))
const canTry = computed(() => session.canContent(props.model.id, 'read'))
const shownFormat = computed(() => format.value ?? 'curl')
/** Browser formats have no code for models that are not public. */
const showsCode = computed(() => hasCode(props.model, shownFormat.value))
const formats = computed(() =>
  EXAMPLE_FORMATS.map((value) => ({ value, label: t(`panel.apiExamples.formats.${value}`) })),
)

// Responses belong to the model they were tried on.
watch(
  () => props.model.id,
  () => {
    tried.clear()
    failed.value = null
  },
)

function code(example: ApiExample): string {
  return exampleCode(example, props.model, shownFormat.value, baseUrl) ?? ''
}

function localeName(code: string | undefined): string {
  return schema.schema.value?.locales.find((locale) => locale.code === code)?.name ?? code ?? ''
}

function title(example: ApiExample): string {
  const name = example.field?.label ?? ''

  switch (example.kind) {
    case 'sort': {
      // Without a public language, the example asks for none.
      const key = `${example.field ? 'title' : 'newest'}${example.locale ? '' : 'AnyLanguage'}`

      return t(`panel.apiExamples.sort.${key}`, { name, language: localeName(example.locale) })
    }
    case 'filter':
    case 'slug':
      return t(`panel.apiExamples.${example.kind}.title`, { name })
    default:
      return t(`panel.apiExamples.${example.kind}.title`)
  }
}

function description(example: ApiExample): string {
  return t(`panel.apiExamples.${example.kind}.description`, { slug: SAMPLE_SLUG })
}

async function tryExample(example: ApiExample): Promise<void> {
  trying.value = example.kind
  failed.value = null

  try {
    const body = await operation<unknown>('contentApi.query', {
      model: props.model.apiKey,
      query: queryString(example.parameters),
    })
    tried.set(example.kind, { status: 200, body: JSON.stringify(body, null, 2) })
  } catch (error) {
    if (error instanceof ApiError) {
      tried.set(example.kind, {
        status: error.status,
        body: JSON.stringify(error.details, null, 2),
      })
    } else {
      tried.delete(example.kind)
      failed.value = example.kind
    }
  } finally {
    trying.value = null
  }
}
</script>

<template>
  <div class="model-api">
    <p class="model-api__intro">{{ t('panel.apiExamples.intro') }}</p>
    <p class="model-api__address">
      <code>{{ address }}</code>
    </p>
    <p class="model-api__access">
      <template v-if="model.publicRead">{{ t('panel.apiExamples.public') }}</template>
      <template v-else>
        {{ t('panel.apiExamples.token', { variable: TOKEN_VARIABLE }) }}
      </template>
    </p>
    <SegmentedControl
      v-model="format"
      class="model-api__formats"
      name="api-format"
      :options="formats"
      :label="t('panel.apiExamples.format')"
    />
    <p v-if="!showsCode" class="model-api__browser" role="status">
      {{ t('panel.apiExamples.browserOnlyPublic') }}
    </p>

    <article
      v-for="example in examples"
      :key="example.kind"
      class="model-api__example"
      :data-example="example.kind"
    >
      <h3 class="model-api__title">{{ title(example) }}</h3>
      <p class="model-api__description">{{ description(example) }}</p>
      <CodeBlock
        v-if="showsCode"
        :code="code(example)"
        :label="title(example)"
        :language="EXAMPLE_LANGUAGES[shownFormat]"
      />
      <div class="model-api__actions">
        <AppButton
          variant="primary"
          :busy="trying === example.kind"
          :disabled="!canTry"
          @click="tryExample(example)"
        >
          <AppIcon :icon="Play" />
          {{ t('panel.apiExamples.try') }}
        </AppButton>
        <span v-if="!canTry" class="model-api__hint">{{ t('panel.apiExamples.cannotTry') }}</span>
      </div>
      <p v-if="failed === example.kind" class="model-api__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <section
        v-if="tried.get(example.kind)"
        class="model-api__response"
        :aria-label="t('panel.apiExamples.response')"
      >
        <p
          class="model-api__status"
          :class="{ 'model-api__status--error': (tried.get(example.kind)?.status ?? 0) >= 400 }"
          role="status"
        >
          {{ t('panel.apiExamples.status', { status: tried.get(example.kind)?.status }) }}
        </p>
        <pre
          class="model-api__body"
          tabindex="0"
        ><code>{{ tried.get(example.kind)?.body }}</code></pre>
      </section>
    </article>
  </div>
</template>

<style lang="scss" scoped>
.model-api {
  display: grid;
  gap: var(--space-m);
  padding-bottom: var(--space-xl);

  &__intro,
  &__browser,
  &__access,
  &__address,
  &__description,
  &__title,
  &__status,
  &__error {
    margin: 0;
  }

  &__access,
  &__description,
  &__hint {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__address {
    overflow-wrap: anywhere;
  }

  &__formats {
    justify-self: start;
  }

  &__example {
    display: grid;
    gap: var(--space-xs);
    min-width: 0;
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__title {
    font-size: var(--text-l);
    font-weight: 600;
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
