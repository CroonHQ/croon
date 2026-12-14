<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppTabs from '../../shared/components/AppTabs.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import MediaInput from '../components/MediaInput.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import type { Asset } from '../media/types'
import { useSchema } from '../schema/useSchema'
import {
  offersAppleTouchIcon,
  SHARING_IMAGE_REFUSED,
  type SeoDefaults,
  type SeoLocaleDefaults,
} from '../seo/seo'
import { useSeoDefaults } from '../seo/useSeoDefaults'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'
import { useRouteTab } from '../useRouteTab'

/**
 * The project's SEO defaults, for admins (Settings › SEO), in two tabs
 * kept in the address (`?tab=site`). Defaults: per content language, the
 * site's name, the suffix of page titles, and the title, description, and
 * sharing image of pages without their own. Site: its address, the
 * favicon (a PNG or an SVG), the iPhone icon (a PNG, shown only when the
 * favicon is an SVG or one is set), whether search engines may index it in production (outside
 * production it is always hidden), and its social accounts. One Save sends both tabs; a tab
 * holding unsaved changes or an error shows a dot. Sites read them from
 * `GET /api/content`. Leaving with unsaved changes asks first.
 */
type Indexing = 'index' | 'hide'
type SeoTab = 'defaults' | 'site'

const SEO_TABS: readonly SeoTab[] = ['defaults', 'site']

const LOCALE_PARTS = ['siteName', 'titleSuffix', 'title', 'description'] as const

/** Whether `key` is a language's value the form shows, such as `locales.ca.title`. */
function isLocalePartKey(key: string): boolean {
  const [root, , part, ...rest] = key.split('.')

  return root === 'locales' && rest.length === 0 && [...LOCALE_PARTS, 'image'].includes(part ?? '')
}

const { t } = useI18n()
const schema = useSchema()
const seo = useSeoDefaults()
const toasts = useToasts()
const { errors, message, capture, clear, fieldError } = useFormErrors(
  (key) =>
    ['siteUrl', 'noIndex', 'favicon', 'appleTouchIcon', 'twitter', 'facebookAppId'].includes(key) ||
    /^profiles(\.\d+)?$/.test(key) ||
    isLocalePartKey(key),
)

const locales = computed(() => schema.schema.value?.locales ?? [])
const primaryLocale = computed(() => locales.value[0]?.code ?? 'en')
const locale = ref<string | null>(null)
const shownLocale = computed(() => locale.value ?? primaryLocale.value)

function emptyForm() {
  return {
    locales: {} as Record<string, Required<Record<keyof SeoLocaleDefaults, string>>>,
    favicon: null as string | null,
    appleTouchIcon: null as string | null,
    siteUrl: '',
    indexing: 'index' as Indexing,
    twitter: '',
    facebookAppId: '',
    profiles: '',
  }
}

const form = reactive(emptyForm())
const saved = ref('')
const loaded = ref(false)
const saving = ref(false)

/** The form for these defaults, with every language of the project. */
function fill(defaults: SeoDefaults): void {
  const next = emptyForm()

  for (const { code } of locales.value) {
    const own = defaults.locales[code] ?? {}

    next.locales[code] = {
      siteName: own.siteName ?? '',
      titleSuffix: own.titleSuffix ?? '',
      title: own.title ?? '',
      description: own.description ?? '',
      image: own.image ?? '',
    }
  }

  next.favicon = defaults.favicon
  next.appleTouchIcon = defaults.appleTouchIcon
  savedAppleTouchIcon.value = defaults.appleTouchIcon
  appleTouchIconShown.value = false
  next.siteUrl = defaults.siteUrl ?? ''
  next.indexing = defaults.noIndex === true ? 'hide' : 'index'
  next.twitter = defaults.twitter ?? ''
  next.facebookAppId = defaults.facebookAppId ?? ''
  next.profiles = defaults.profiles.join('\n')
  Object.assign(form, next)
  saved.value = JSON.stringify(form)
}

const dirty = computed(() => loaded.value && JSON.stringify(form) !== saved.value)
const { asking, leave } = useLeaveGuard(() => dirty.value && !saving.value)
const tab = useRouteTab(() => SEO_TABS)

/** The tab holding each part of the form: the languages' defaults, or the rest. */
function tabOf(key: string): SeoTab {
  return key === 'locales' || key.startsWith('locales.') ? 'defaults' : 'site'
}

/** Tabs whose values differ from the saved ones. */
const changedTabs = computed(() => {
  const changed = new Set<SeoTab>()

  if (!dirty.value) return changed

  const before = JSON.parse(saved.value) as Record<string, unknown>

  for (const [key, value] of Object.entries(form)) {
    if (JSON.stringify(value) !== JSON.stringify(before[key])) changed.add(tabOf(key))
  }

  return changed
})
const invalidTabs = computed(() => new Set(Object.keys(errors.value).map(tabOf)))
const tabs = computed(() =>
  SEO_TABS.map((value) => ({
    value,
    label: t(`panel.seo.tabs.${value}`),
    invalid: invalidTabs.value.has(value),
    changed: changedTabs.value.has(value),
  })),
)

onMounted(async () => {
  try {
    await schema.load()
    fill((await seo.load()).defaults)
    loaded.value = true
  } catch (error) {
    capture(error)
  }
})

const indexingOptions = computed(() => [
  { value: 'index' as const, label: t('panel.seo.indexing.index') },
  { value: 'hide' as const, label: t('panel.seo.indexing.hide') },
])
const indexingHint = computed(() => {
  const environment = seo.answer.value?.environment ?? 'production'

  return t(environment === 'production' ? 'panel.seo.indexing.hint' : 'panel.seo.indexing.hidden', {
    environment: t(`panel.environments.${environment}`),
  })
})
const localeOptions = computed(() =>
  locales.value.map((item) => ({ value: item.code, label: item.name })),
)
const shown = computed(() => form.locales[shownLocale.value])
/** What a language leaves empty comes from the primary one: shown as placeholders. */
const fallback = computed(() =>
  shownLocale.value === primaryLocale.value ? null : form.locales[primaryLocale.value],
)

const localeImage = computed({
  get: () => shown.value?.image || null,
  set: (id: unknown) => {
    if (shown.value) shown.value.image = typeof id === 'string' ? id : ''
  },
})
const favicon = computed({
  get: () => form.favicon,
  set: (id: unknown) => {
    form.favicon = typeof id === 'string' ? id : null
  },
})

const appleTouchIcon = computed({
  get: () => form.appleTouchIcon,
  set: (id: unknown) => {
    form.appleTouchIcon = typeof id === 'string' ? id : null
  },
})

/** The favicon's media type, read from the library, to know whether the iPhone icon is offered. */
const faviconMime = ref<string | null>(null)
/** The saved iPhone icon; once the field has shown, it stays while its value differs, so removing the icon keeps it. */
const savedAppleTouchIcon = ref<string | null>(null)
const appleTouchIconShown = ref(false)
const showsAppleTouchIcon = computed(
  () =>
    offersAppleTouchIcon(faviconMime.value, form.appleTouchIcon) ||
    (appleTouchIconShown.value && form.appleTouchIcon !== savedAppleTouchIcon.value),
)

watch(showsAppleTouchIcon, (shown) => {
  if (shown) appleTouchIconShown.value = true
})

watch(
  () => form.favicon,
  async (id) => {
    faviconMime.value = null

    if (id === null) return

    try {
      const { assets } = await operation<{ assets: Asset[] }>('assets.list', {
        ids: [id],
        limit: 1,
      })

      // The favicon may have changed while the answer came.
      if (form.favicon === id) faviconMime.value = assets[0]?.mime ?? null
    } catch {
      faviconMime.value = null
    }
  },
)

/** How errors of an image chosen from the library read, shared by every image. */
const imageErrors = computed(() => ({
  invalid_reference: t('panel.seo.imageMissing'),
  kind_not_allowed: t('panel.seo.imageOnly'),
}))
const faviconErrors = computed(() => ({
  ...imageErrors.value,
  unsupported_type: t('panel.seo.faviconType'),
  not_square: t('panel.seo.iconSquare'),
}))
const appleTouchIconErrors = computed(() => ({
  ...imageErrors.value,
  unsupported_type: t('panel.seo.appleTouchIconType'),
  not_square: t('panel.seo.iconSquare'),
  too_small: t('panel.seo.appleTouchIconSmall'),
}))
const sharingImageErrors = computed(() => ({
  ...imageErrors.value,
  unsupported_type: t('panel.seo.imageNoSvg'),
}))

function localeError(part: string): string | undefined {
  return fieldError(`locales.${shownLocale.value}.${part}`, sharingImageErrors.value)
}

/** Languages other than the one shown holding an error, so the person finds them. */
const otherInvalid = computed(() =>
  locales.value.filter(
    (item) =>
      item.code !== shownLocale.value &&
      [...LOCALE_PARTS, 'image'].some((part) => fieldError(`locales.${item.code}.${part}`)),
  ),
)

/** The error of the profiles, or of the first one refused (`profiles.2`), counted from 1 for people. */
const profilesError = computed(() => {
  const key = Object.keys(errors.value).find((item) => /^profiles\.\d+$/.test(item))

  return (
    fieldError('profiles', { too_many: t('panel.seo.tooManyProfiles') }) ??
    (key ? t('panel.seo.profileError', { number: Number(key.split('.')[1]) + 1 }) : undefined)
  )
})

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    const answer = await seo.update({
      locales: Object.fromEntries(
        Object.entries(form.locales).map(([code, parts]) => [
          code,
          Object.fromEntries(
            Object.entries(parts).map(([key, part]) => [key, part === '' ? null : part]),
          ),
        ]),
      ),
      favicon: form.favicon,
      appleTouchIcon: form.appleTouchIcon,
      siteUrl: form.siteUrl.trim() || null,
      noIndex: form.indexing === 'hide',
      twitter: form.twitter.trim() || null,
      facebookAppId: form.facebookAppId.trim() || null,
      profiles: form.profiles
        .split('\n')
        .map((line) => line.trim())
        .filter((line) => line !== ''),
    })
    fill(answer.defaults)
    toasts.show(t('panel.toasts.seoSaved'))
  } catch (error) {
    capture(error)

    // A refused value in the other tab only: show that tab.
    const failing = SEO_TABS.find((value) => invalidTabs.value.has(value))

    if (failing && !invalidTabs.value.has(tab.value)) tab.value = failing
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageColumn class="seo">
    <PageHeader
      :title="t('panel.seo.settingsTitle')"
      :description="t('panel.seo.settingsDescription')"
      docs="seo"
    />
    <AppSkeleton v-if="!loaded && !message" class="seo__skeleton" />
    <form v-else-if="loaded" class="seo__form" novalidate @submit.prevent="save">
      <p v-if="message" class="seo__error" role="alert">{{ message }}</p>

      <AppTabs v-model="tab" :tabs="tabs" :label="t('panel.seo.tabs.label')" sticky-on-narrow>
        <template #defaults>
          <div class="seo__section">
            <p class="seo__hint">{{ t('panel.seo.byLanguageHint') }}</p>
            <SegmentedControl
              v-if="localeOptions.length > 1"
              :model-value="shownLocale"
              name="seo-locale"
              :options="localeOptions"
              :label="t('panel.seo.language')"
              @update:model-value="locale = $event"
            />
            <p v-if="otherInvalid.length > 0" class="seo__error" role="alert">
              {{
                t('panel.seo.otherLanguages', {
                  languages: otherInvalid.map((item) => item.name).join(', '),
                })
              }}
            </p>
            <template v-if="shown">
              <div class="seo__pair">
                <FormField
                  id="seo-site-name"
                  :label="t('panel.seo.siteName')"
                  :detail="localeOptions.length > 1 ? shownLocale : undefined"
                  :error="localeError('siteName')"
                >
                  <input
                    id="seo-site-name"
                    v-model="shown.siteName"
                    maxlength="100"
                    autocomplete="off"
                    :placeholder="fallback?.siteName"
                  />
                </FormField>
                <FormField
                  id="seo-title-suffix"
                  :label="t('panel.seo.titleSuffix')"
                  :detail="localeOptions.length > 1 ? shownLocale : undefined"
                  :hint="t('panel.seo.titleSuffixHint')"
                  :error="localeError('titleSuffix')"
                >
                  <template #default="{ describedBy }">
                    <input
                      id="seo-title-suffix"
                      v-model="shown.titleSuffix"
                      maxlength="60"
                      autocomplete="off"
                      :placeholder="fallback?.titleSuffix || ' · Northwind'"
                      :aria-describedby="describedBy"
                    />
                  </template>
                </FormField>
              </div>
              <FormField
                id="seo-title"
                :label="t('panel.seo.fallbackTitle')"
                :detail="localeOptions.length > 1 ? shownLocale : undefined"
                :hint="t('panel.seo.fallbackTitleHint')"
                :error="localeError('title')"
              >
                <template #default="{ describedBy }">
                  <input
                    id="seo-title"
                    v-model="shown.title"
                    maxlength="300"
                    autocomplete="off"
                    :placeholder="fallback?.title"
                    :aria-describedby="describedBy"
                  />
                </template>
              </FormField>
              <FormField
                id="seo-description"
                :label="t('panel.seo.fallbackDescription')"
                :detail="localeOptions.length > 1 ? shownLocale : undefined"
                :error="localeError('description')"
              >
                <textarea
                  id="seo-description"
                  v-model="shown.description"
                  rows="3"
                  maxlength="1000"
                  :placeholder="fallback?.description"
                />
              </FormField>
              <FormField
                id="seo-image"
                :label="t('panel.seo.fallbackImage')"
                :detail="localeOptions.length > 1 ? shownLocale : undefined"
                :hint="t('panel.seo.fallbackImageHint')"
                :error="localeError('image')"
                group
              >
                <template #default="{ describedBy }">
                  <MediaInput
                    :id="`seo-image-${shownLocale}`"
                    :key="shownLocale"
                    v-model="localeImage"
                    :label="t('panel.seo.fallbackImage')"
                    :refused-types="SHARING_IMAGE_REFUSED"
                    :described-by="describedBy"
                  />
                </template>
              </FormField>
            </template>
          </div>
        </template>

        <template #site>
          <div class="seo__section">
            <FormField
              id="seo-site-url"
              :label="t('panel.seo.siteUrl')"
              :hint="t('panel.seo.siteUrlHint')"
              :error="fieldError('siteUrl')"
            >
              <template #default="{ describedBy }">
                <input
                  id="seo-site-url"
                  v-model="form.siteUrl"
                  type="url"
                  :placeholder="t('panel.seo.siteUrlPlaceholder')"
                  autocomplete="off"
                  :aria-describedby="describedBy"
                />
              </template>
            </FormField>
            <FormField
              id="seo-indexing"
              :label="t('panel.seo.indexing.label')"
              :hint="indexingHint"
              :error="fieldError('noIndex')"
              group
            >
              <template #default="{ describedBy }">
                <SegmentedControl
                  v-model="form.indexing"
                  name="seo-indexing"
                  :options="indexingOptions"
                  labelledby="seo-indexing-label"
                  :described-by="describedBy"
                />
              </template>
            </FormField>
            <FormField
              id="seo-favicon"
              :label="t('panel.seo.favicon')"
              :hint="t('panel.seo.faviconHint')"
              :error="fieldError('favicon', faviconErrors)"
              group
            >
              <template #default="{ describedBy }">
                <MediaInput
                  id="seo-favicon"
                  v-model="favicon"
                  :label="t('panel.seo.favicon')"
                  :described-by="describedBy"
                />
              </template>
            </FormField>
            <FormField
              v-if="showsAppleTouchIcon"
              id="seo-apple-touch-icon"
              :label="t('panel.seo.appleTouchIcon')"
              :hint="t('panel.seo.appleTouchIconHint')"
              :error="fieldError('appleTouchIcon', appleTouchIconErrors)"
              group
            >
              <template #default="{ describedBy }">
                <MediaInput
                  id="seo-apple-touch-icon"
                  v-model="appleTouchIcon"
                  :label="t('panel.seo.appleTouchIcon')"
                  :described-by="describedBy"
                />
              </template>
            </FormField>
          </div>

          <section class="seo__section" aria-labelledby="seo-social">
            <h2 id="seo-social" class="seo__heading">{{ t('panel.seo.social') }}</h2>
            <div class="seo__pair">
              <FormField
                id="seo-twitter"
                :label="t('panel.seo.twitter')"
                :error="fieldError('twitter')"
              >
                <input id="seo-twitter" v-model="form.twitter" maxlength="16" autocomplete="off" />
              </FormField>
              <FormField
                id="seo-facebook"
                :label="t('panel.seo.facebookAppId')"
                :error="fieldError('facebookAppId')"
              >
                <input
                  id="seo-facebook"
                  v-model="form.facebookAppId"
                  maxlength="20"
                  inputmode="numeric"
                  autocomplete="off"
                />
              </FormField>
            </div>
            <FormField
              id="seo-profiles"
              :label="t('panel.seo.profiles')"
              :hint="t('panel.seo.profilesHint')"
              :error="profilesError"
            >
              <template #default="{ describedBy }">
                <textarea
                  id="seo-profiles"
                  v-model="form.profiles"
                  rows="3"
                  spellcheck="false"
                  :placeholder="t('panel.seo.profilesPlaceholder')"
                  :aria-describedby="describedBy"
                />
              </template>
            </FormField>
          </section>
        </template>
      </AppTabs>

      <footer class="seo__actions">
        <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
        <span v-if="dirty" class="seo__unsaved">{{ t('panel.common.unsaved') }}</span>
      </footer>
    </form>
    <p v-else class="seo__error" role="alert">{{ message }}</p>

    <ConfirmDialog
      v-model:open="asking"
      :title="t('panel.seo.leave.title')"
      :action="t('panel.seo.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.seo.leave.text') }}</p>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
.seo {
  padding-bottom: var(--space-xl);

  &__skeleton {
    max-width: var(--form-width);
    height: 20rem;
  }

  &__form {
    display: grid;
    gap: var(--space-l);
    max-width: var(--form-width);
  }

  &__section {
    display: grid;
    gap: var(--space-m);

    & + & {
      padding-top: var(--space-l);
      border-top: 1px solid var(--color-border);
    }
  }

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: calc(var(--space-s) * -1) 0 0;
    font-size: var(--text-hint);
    color: var(--color-faint);

    &:first-child {
      margin-top: 0;
    }
  }

  &__pair {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
    gap: var(--space-m);
    align-items: start;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__unsaved {
    font-size: var(--text-s);
    color: var(--color-faint);
  }
}
</style>
