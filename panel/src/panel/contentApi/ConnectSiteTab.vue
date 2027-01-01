<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { config } from '../../shared/config'
import { useSession } from '../auth/session'
import GuideStep from '../components/GuideStep.vue'
import GuideSteps from '../components/GuideSteps.vue'
import TabIntro from '../components/TabIntro.vue'
import { useSchema } from '../schema/useSchema'
import CodeBlock from './CodeBlock.vue'
import { languageOfFile } from './codeLanguage'
import { queryParameters, startingQueries } from './contentQuery'
import { EXAMPLE_LANGUAGES, exampleCode } from './examples'
import {
  agentPrompt,
  environmentFile,
  ISR_HOSTS,
  NUXT_RECIPES,
  previewFiles,
  recipeFiles,
  SITE_FRAMEWORKS,
  type IsrHost,
  type NuxtRecipe,
  type SiteChoice,
  type SiteFramework,
} from './siteRecipes'
import SiteTokenStep from './SiteTokenStep.vue'
import SiteTypesStep from './SiteTypesStep.vue'

/**
 * Settings › Integrations › Site guide: numbered steps from nothing
 * to a site reading this installation. Choose the framework, copy the
 * address, create a read token, try a first query, add the types of the
 * content, follow a recipe, or hand it all to an agent. Showing drafts on the site (previews) follows the
 * routes, with its files for Nuxt. Everything is built from this installation's models
 * (`siteRecipes.ts`); a new token's secret shows only in the environment
 * file, and never in the prompt.
 */
const { t } = useI18n()
const session = useSession()
const schema = useSchema()

const framework = ref<SiteFramework | null>('next')
const recipe = ref<NuxtRecipe>('static')
const host = ref<IsrHost | null>('vercel')
const chosenModel = ref('')
const secret = ref('')
/** The token `secret` belongs to, whose secret goes when it is revoked. */
let secretToken = ''

const baseUrl = `${window.location.origin}${config.baseUrl}`

function remember(value: string, id: string): void {
  secret.value = value
  secretToken = id
}

function forget(id: string): void {
  if (id === secretToken) secret.value = ''
}

const models = computed(() => schema.contentModels.value)
const locales = computed(() => schema.schema.value?.locales ?? [])
const collections = computed(() => models.value.filter((model) => model.kind === 'collection'))
const model = computed(
  () =>
    models.value.find((item) => item.id === chosenModel.value) ??
    collections.value[0] ??
    models.value[0],
)
/** Recipes list records, so a singleton leaves them on the first collection. */
const recipeModel = computed(() =>
  model.value?.kind === 'collection' ? model.value : collections.value[0],
)
const choice = computed<SiteChoice>(() => ({
  framework: framework.value ?? 'next',
  recipe: recipe.value,
  host: host.value ?? 'vercel',
}))
const isNuxt = computed(() => choice.value.framework === 'nuxt')
const isIsr = computed(() => isNuxt.value && recipe.value === 'isr')
/** The recipe's key under `panel.connectSite.recipes`. */
const recipeKey = computed(() => (isNuxt.value ? recipe.value : choice.value.framework))

const frameworks = computed(() =>
  SITE_FRAMEWORKS.map((value) => ({ value, label: t(`panel.connectSite.frameworks.${value}`) })),
)
const hosts = computed(() =>
  ISR_HOSTS.map((value) => ({ value, label: t(`panel.connectSite.hosts.${value}`) })),
)
const environment = computed(() => environmentFile(baseUrl, choice.value, secret.value))
/** Another framework reads with plain `fetch`, which every one of them has. */
const queryFormat = computed(() =>
  choice.value.framework === 'other' ? 'fetch' : choice.value.framework,
)
const firstQuery = computed(() => {
  const current = model.value
  const start = current ? startingQueries(current, locales.value)[0] : undefined

  if (!current || !start) return ''

  // The first query filters by no day, so any time zone gives the same.
  const parameters = queryParameters(start.query, current, locales.value, 'UTC')

  return exampleCode(parameters, current, queryFormat.value, baseUrl) ?? ''
})
const files = computed(() => recipeFiles(choice.value, recipeModel.value))
const previewRoutes = previewFiles()
const PREVIEW_STEPS = ['entry', 'verify', 'cookie', 'fetch', 'exit', 'static'] as const
/** How a site turns a record's model and slugs into addresses, in any framework. */
const ROUTES_EXAMPLE = `const SITE = 'https://example.com'
const ROUTES: Record<string, Record<string, string>> = {
  article: { ca: '/articles', es: '/es/articulos' },
}

export function recordPath(model: string, slug: string, locale: string) {
  return \`\${ROUTES[model]?.[locale]}/\${slug}\`
}

/** A record's canonical and hreflang links; the SEO field's canonical wins. */
export function pageLinks(
  model: string,
  slugs: Record<string, string>,
  locale: string,
  manualCanonical?: string | null,
) {
  const href = (code: string, slug: string) => SITE + recordPath(model, slug, code)
  const own = slugs[locale]
  const canonical = manualCanonical ?? (own ? href(locale, own) : null)

  return [
    ...(canonical ? [{ rel: 'canonical', href: canonical }] : []),
    ...Object.entries(slugs).map(([code, slug]) => ({
      rel: 'alternate',
      hreflang: code,
      href: href(code, slug),
    })),
  ]
}`
const prompt = computed(() =>
  agentPrompt(baseUrl, choice.value, models.value, locales.value, recipeModel.value),
)
</script>

<template>
  <div class="connect-site">
    <TabIntro :description="t('panel.connectSite.intro')" />

    <GuideSteps>
      <GuideStep :title="t('panel.connectSite.framework.title')">
        <SegmentedControl
          v-model="framework"
          class="connect-site__choice"
          name="connect-framework"
          :options="frameworks"
          :label="t('panel.connectSite.framework.title')"
        />
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.address.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.address.text') }}</p>
        <CodeBlock :code="baseUrl" :label="t('panel.connectSite.address.title')" />
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.token.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.token.text') }}</p>
        <SiteTokenStep @created="remember" @revoked="forget" />
        <p v-if="secret" class="connect-site__once" role="status">
          {{ t('panel.connectSite.token.once') }}
        </p>
        <section class="connect-site__file" :aria-label="t('panel.connectSite.environment')">
          <h3 class="connect-site__subtitle">{{ t('panel.connectSite.environment') }}</h3>
          <CodeBlock
            :code="environment"
            :label="t('panel.connectSite.environment')"
            language="shell"
          />
        </section>
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.query.title')">
        <template v-if="model">
          <FormField
            id="connect-site-model"
            class="connect-site__model"
            :label="t('panel.connectSite.query.model')"
          >
            <select
              id="connect-site-model"
              :value="model.id"
              @change="chosenModel = ($event.target as HTMLSelectElement).value"
            >
              <option v-for="item in models" :key="item.id" :value="item.id">
                {{ item.label }}
              </option>
            </select>
          </FormField>
          <CodeBlock
            :code="firstQuery"
            :label="t('panel.connectSite.query.title')"
            :language="EXAMPLE_LANGUAGES[queryFormat]"
          />
        </template>
        <p v-else class="connect-site__text">{{ t('panel.connectSite.query.noModels') }}</p>
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.types.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.types.text') }}</p>
        <SiteTypesStep />
      </GuideStep>

      <GuideStep
        :title="t(`panel.connectSite.recipe.${files.length > 0 ? 'title' : 'titleOther'}`)"
      >
        <fieldset v-if="isNuxt" class="connect-site__recipes">
          <legend class="visually-hidden">{{ t('panel.connectSite.recipe.title') }}</legend>
          <label
            v-for="value in NUXT_RECIPES"
            :key="value"
            class="connect-site__recipe"
            :class="{ 'connect-site__recipe--chosen': recipe === value }"
          >
            <input v-model="recipe" type="radio" name="connect-recipe" :value="value" />
            <span class="connect-site__recipe-text">
              <strong>{{ t(`panel.connectSite.recipes.${value}.name`) }}</strong>
              <span>{{ t(`panel.connectSite.recipes.${value}.when`) }}</span>
            </span>
          </label>
        </fieldset>
        <p v-else class="connect-site__text">
          {{ t(`panel.connectSite.recipes.${recipeKey}.when`) }}
        </p>
        <SegmentedControl
          v-if="isIsr"
          v-model="host"
          class="connect-site__choice"
          name="connect-host"
          :options="hosts"
          :label="t('panel.connectSite.recipe.host')"
        />
        <p v-if="!recipeModel && files.length > 0" class="connect-site__text">
          {{ t('panel.connectSite.recipe.sample') }}
        </p>
        <article v-for="file in files" :key="file.path" class="connect-site__file">
          <h3 class="connect-site__path">{{ file.path }}</h3>
          <CodeBlock :code="file.code" :label="file.path" :language="languageOfFile(file.path)" />
        </article>
        <p class="connect-site__text">
          {{ t(`panel.connectSite.recipes.${recipeKey}.after`) }}
          <template v-if="isIsr">
            {{ t(`panel.connectSite.recipes.isr.${choice.host}`) }}
          </template>
        </p>
        <RouterLink
          v-if="session.can('project.manage')"
          class="connect-site__link"
          :to="{ name: 'integrations', query: { tab: 'webhooks' } }"
        >
          {{ t('panel.connectSite.recipe.webhooks') }}
        </RouterLink>
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.routes.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.routes.text') }}</p>
        <CodeBlock
          :code="ROUTES_EXAMPLE"
          :label="t('panel.connectSite.routes.title')"
          language="typescript"
        />
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.previews.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.previews.text') }}</p>
        <ul class="connect-site__list" role="list">
          <li v-for="item in PREVIEW_STEPS" :key="item">
            {{ t(`panel.connectSite.previews.${item}`) }}
          </li>
        </ul>
        <template v-if="isNuxt">
          <p class="connect-site__text">{{ t('panel.connectSite.previews.nuxt') }}</p>
          <article v-for="file in previewRoutes" :key="file.path" class="connect-site__file">
            <h3 class="connect-site__path">{{ file.path }}</h3>
            <CodeBlock :code="file.code" :label="file.path" :language="languageOfFile(file.path)" />
          </article>
        </template>
        <RouterLink
          v-if="session.can('project.manage')"
          class="connect-site__link"
          :to="{ name: 'integrations', query: { tab: 'previews' } }"
        >
          {{ t('panel.connectSite.previews.go') }}
        </RouterLink>
      </GuideStep>

      <GuideStep :title="t('panel.connectSite.agent.title')">
        <p class="connect-site__text">{{ t('panel.connectSite.agent.text') }}</p>
        <section class="connect-site__file" :aria-label="t('panel.connectSite.agent.title')">
          <CodeBlock
            class="connect-site__prompt"
            :code="prompt"
            :label="t('panel.connectSite.agent.title')"
          />
        </section>
      </GuideStep>
    </GuideSteps>
  </div>
</template>

<style lang="scss" scoped>
.connect-site {
  display: grid;
  gap: var(--space-l);
  padding-bottom: var(--space-xl);

  &__subtitle,
  &__path {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__path {
    font-family: var(--font-mono);
    overflow-wrap: anywhere;
  }

  &__text,
  &__once {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__once {
    font-weight: 500;
    color: var(--color-warning);
  }

  &__choice {
    justify-self: start;
    max-width: 100%;
  }

  &__model {
    max-width: var(--form-width);
  }

  &__recipes {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
    gap: var(--space-xs);
    min-width: 0;
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__recipe {
    display: flex;
    gap: var(--space-xs);
    align-items: flex-start;
    padding: var(--space-s);
    cursor: pointer;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);

    &--chosen {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }
  }

  &__recipe-text {
    display: grid;
    gap: var(--space-2xs);
    font-size: var(--text-hint);
    color: var(--color-muted);

    strong {
      color: var(--color-text);
    }
  }

  &__file {
    display: grid;
    gap: var(--space-2xs);
    min-width: 0;
  }

  &__list {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding-left: 1.25rem;
    font-size: var(--text-hint);
    color: var(--color-muted);
    list-style: disc;
  }

  &__link {
    justify-self: start;
    font-size: var(--text-hint);
    color: var(--color-accent-text);
  }

  // A long prompt scrolls inside its block rather than filling the page.
  &__prompt :deep(.code-block__frame) {
    max-height: 22rem;
  }
}
</style>
