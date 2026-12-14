<script setup lang="ts">
import { ChevronRight, EyeOff, ImageOff } from '@lucide/vue'
import { computed, inject, onMounted, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FormField from '../../shared/components/FormField.vue'
import { mediaUrl } from '../media/assets'
import type { Asset } from '../media/types'
import type { Field } from '../schema/types'
import {
  characters,
  DEFAULT_DESCRIPTION_LIMIT,
  DEFAULT_TITLE_LIMIT,
  defaultsFor,
  fallbackValues,
  hostOf,
  pageTitle,
  readSeoValue,
  seoPageKey,
  seoPreview,
  shareableImage,
  SHARING_IMAGE_REFUSED,
  TWITTER_CARDS,
  withPart,
  type SeoValue,
} from '../seo/seo'
import { useSeoDefaults } from '../seo/useSeoDefaults'
import MediaInput from './MediaInput.vue'

/**
 * The value of an SEO field: a title and a description with their
 * character counts, warning past the field's soft limits (70 and 160 by
 * default; the server refuses only 300 and 1,000), a sharing image from
 * the media library, a switch to hide the page from search engines, and,
 * collapsed under Advanced, a canonical address and the kind of X card.
 * Below, a preview of the page in search results and as a sharing card,
 * filled where the field is empty from the model's SEO fallback fields,
 * the record (its title and address), and the project's SEO defaults, as
 * the Content API's `meta` is.
 */
const props = defineProps<{
  field: Field
  id: string
  describedBy?: string
  invalid?: boolean
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()
const seo = useSeoDefaults()
const page = inject(seoPageKey, null)

onMounted(() => void seo.ensure().catch(() => undefined))

const value = computed(() => readSeoValue(model.value))
const titleLimit = computed(() => limit(props.field.settings.titleLimit, DEFAULT_TITLE_LIMIT))
const descriptionLimit = computed(() =>
  limit(props.field.settings.descriptionLimit, DEFAULT_DESCRIPTION_LIMIT),
)
const titleLength = computed(() => characters(value.value.title))
const descriptionLength = computed(() => characters(value.value.description))

function limit(setting: unknown, fallback: number): number {
  return typeof setting === 'number' && setting > 0 ? setting : fallback
}

function set<K extends keyof SeoValue>(key: K, part: SeoValue[K] | '' | false | null): void {
  model.value = withPart(model.value, key, part)
}

const image = computed({
  get: () => value.value.image ?? null,
  set: (id: unknown) => set('image', typeof id === 'string' ? id : null),
})

const locale = computed(() => page?.locale() ?? '')
const primaryLocale = computed(() => page?.primaryLocale() ?? '')
const localeDefaults = computed(() =>
  defaultsFor(seo.defaults(), locale.value, primaryLocale.value),
)
const recordTitle = computed(() =>
  page ? pageTitle(page.model(), page.values(), locale.value, primaryLocale.value) : null,
)
/** Images of the preview read so far, by ID. */
const assets = shallowRef(new Map<string, Asset | null>())
const fallback = computed(() =>
  page
    ? fallbackValues(page.model(), page.values(), locale.value, primaryLocale.value)
    : { title: null, description: null, images: [] },
)
const preview = computed(() =>
  seoPreview({
    value: value.value,
    recordTitle: recordTitle.value,
    defaults: localeDefaults.value,
    siteNoIndex: seo.answer.value?.noIndex ?? false,
    fallback: { ...fallback.value, image: shareableImage(fallback.value.images, assets.value) },
  }),
)
const host = computed(() => hostOf(preview.value.url) ?? hostOf(seo.defaults().siteUrl))
const previewImage = computed(() =>
  preview.value.image ? (assets.value.get(preview.value.image) ?? null) : null,
)

/** Reads the images the preview may show: the field's or the default one, and the fallback's. */
watch(
  () => [preview.value.image, ...fallback.value.images],
  async (ids) => {
    const unknown = ids.filter((id): id is string => !!id && !assets.value.has(id))

    if (unknown.length === 0) return

    const next = new Map(assets.value)

    try {
      const { assets: found } = await operation<{ assets: Asset[] }>('assets.list', {
        ids: unknown,
      })

      for (const id of unknown) next.set(id, found.find((asset) => asset.id === id) ?? null)
    } catch {
      for (const id of unknown) next.set(id, null)
    }

    assets.value = next
  },
  { immediate: true },
)
</script>

<template>
  <div
    :id="id"
    class="seo-input"
    role="group"
    :aria-labelledby="`${id}-label`"
    :aria-describedby="describedBy"
  >
    <FormField
      :id="`${id}-title`"
      :label="t('panel.seo.title')"
      :code="t('panel.seo.counter', { count: titleLength, limit: titleLimit })"
      :hint="titleLength > titleLimit ? undefined : t('panel.seo.titleHint')"
    >
      <template #default="{ describedBy: hint }">
        <input
          :id="`${id}-title`"
          :value="value.title ?? ''"
          :placeholder="recordTitle ?? localeDefaults.title ?? ''"
          :aria-describedby="titleLength > titleLimit ? `${id}-title-over` : hint"
          :aria-invalid="invalid"
          maxlength="300"
          @input="set('title', ($event.target as HTMLInputElement).value)"
        />
        <p v-if="titleLength > titleLimit" :id="`${id}-title-over`" class="seo-input__over">
          {{ t('panel.seo.tooLong', { limit: titleLimit }) }}
        </p>
      </template>
    </FormField>

    <FormField
      :id="`${id}-description`"
      :label="t('panel.seo.description')"
      :code="t('panel.seo.counter', { count: descriptionLength, limit: descriptionLimit })"
    >
      <textarea
        :id="`${id}-description`"
        :value="value.description ?? ''"
        :placeholder="localeDefaults.description ?? ''"
        :aria-describedby="
          descriptionLength > descriptionLimit ? `${id}-description-over` : undefined
        "
        :aria-invalid="invalid"
        maxlength="1000"
        rows="3"
        @input="set('description', ($event.target as HTMLTextAreaElement).value)"
      />
      <p
        v-if="descriptionLength > descriptionLimit"
        :id="`${id}-description-over`"
        class="seo-input__over"
      >
        {{ t('panel.seo.tooLong', { limit: descriptionLimit }) }}
      </p>
    </FormField>

    <div class="seo-input__part">
      <span :id="`${id}-image-label`" class="seo-input__label">{{ t('panel.seo.image') }}</span>
      <MediaInput
        :id="`${id}-image`"
        v-model="image"
        :label="t('panel.seo.image')"
        :refused-types="SHARING_IMAGE_REFUSED"
      />
    </div>

    <label class="seo-input__switch">
      <AppSwitch
        :model-value="value.noIndex === true"
        @update:model-value="set('noIndex', $event ? true : false)"
      />
      {{ t('panel.seo.noIndex') }}
    </label>

    <details class="seo-input__advanced" :open="Boolean(value.canonical || value.twitterCard)">
      <summary class="seo-input__summary">
        <AppIcon class="seo-input__chevron" :icon="ChevronRight" :size="14" />
        {{ t('panel.seo.advanced') }}
      </summary>
      <div class="seo-input__advanced-body">
        <FormField
          :id="`${id}-canonical`"
          :label="t('panel.seo.canonical')"
          :hint="t('panel.seo.canonicalHint')"
        >
          <template #default="{ describedBy: hint }">
            <input
              :id="`${id}-canonical`"
              type="url"
              :value="value.canonical ?? ''"
              :placeholder="t('panel.seo.siteUrlPlaceholder')"
              :aria-describedby="hint"
              @input="set('canonical', ($event.target as HTMLInputElement).value.trim())"
            />
          </template>
        </FormField>
        <FormField :id="`${id}-card`" :label="t('panel.seo.card')">
          <select
            :id="`${id}-card`"
            :value="value.twitterCard ?? ''"
            @change="
              set(
                'twitterCard',
                (($event.target as HTMLSelectElement).value || null) as SeoValue['twitterCard'],
              )
            "
          >
            <option value="">{{ t('panel.seo.cards.auto') }}</option>
            <option v-for="card in TWITTER_CARDS" :key="card" :value="card">
              {{ t(`panel.seo.cards.${card}`) }}
            </option>
          </select>
        </FormField>
      </div>
    </details>

    <section class="seo-input__preview" :aria-label="t('panel.seo.preview')">
      <h3 class="seo-input__label">{{ t('panel.seo.preview') }}</h3>
      <div class="seo-input__previews">
        <figure class="seo-input__search">
          <span class="seo-input__site">
            <span class="seo-input__site-name">{{
              preview.siteName ?? host ?? t('panel.seo.yourSite')
            }}</span>
            <span class="seo-input__address">{{ preview.url ?? host ?? '' }}</span>
          </span>
          <span class="seo-input__search-title">{{ preview.title ?? t('panel.seo.noTitle') }}</span>
          <span class="seo-input__search-text">
            {{ preview.description ?? t('panel.seo.noDescription') }}
          </span>
          <span v-if="preview.noIndex" class="seo-input__badge">
            <AppIcon :icon="EyeOff" :size="12" />
            {{ t('panel.seo.hidden') }}
          </span>
          <figcaption class="visually-hidden">{{ t('panel.seo.searchPreview') }}</figcaption>
        </figure>
        <figure
          class="seo-input__card"
          :class="{ 'seo-input__card--small': preview.twitterCard === 'summary' }"
        >
          <span class="seo-input__card-image">
            <img
              v-if="previewImage"
              :src="mediaUrl(previewImage.thumbnail ?? previewImage.url)"
              alt=""
            />
            <AppIcon v-else :icon="ImageOff" :size="20" />
          </span>
          <span class="seo-input__card-text">
            <span class="seo-input__card-host">{{ host ?? t('panel.seo.yourSite') }}</span>
            <span class="seo-input__card-title">{{
              preview.shareTitle ?? t('panel.seo.noTitle')
            }}</span>
            <span v-if="preview.description" class="seo-input__card-description">
              {{ preview.description }}
            </span>
          </span>
          <figcaption class="visually-hidden">{{ t('panel.seo.cardPreview') }}</figcaption>
        </figure>
      </div>
    </section>
  </div>
</template>

<style lang="scss" scoped>
.seo-input {
  display: grid;
  gap: var(--space-m);
  padding: var(--space-m);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);

  &__part {
    display: grid;
    gap: 0.375rem;
    min-width: 0;
  }

  &__label {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__over {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-warning);
  }

  &__switch {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__advanced {
    border-top: 1px solid var(--color-border);

    &[open] .seo-input__chevron {
      transform: rotate(90deg);
    }
  }

  &__summary {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    width: fit-content;
    padding: var(--space-s) 0 0;
    font-size: var(--text-s);
    font-weight: 600;
    list-style: none;
    cursor: pointer;

    &::-webkit-details-marker {
      display: none;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__chevron {
    transition: transform 0.15s ease;
  }

  &__advanced-body {
    display: grid;
    gap: var(--space-m);
    padding-top: var(--space-m);
  }

  &__preview {
    display: grid;
    gap: var(--space-xs);
    padding-top: var(--space-m);
    border-top: 1px solid var(--color-border);
  }

  &__previews {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr));
    gap: var(--space-s);
  }

  &__search,
  &__card {
    margin: 0;
    overflow: hidden;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__search {
    display: grid;
    gap: 0.25rem;
    align-content: start;
    padding: var(--space-s) var(--space-m);
  }

  &__site {
    display: grid;
    line-height: 1.3;
  }

  &__site-name {
    font-size: var(--text-xs);
    font-weight: 500;
  }

  &__address {
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__search-title {
    overflow: hidden;
    font-size: 1.0625rem;
    line-height: 1.3;
    color: var(--color-accent);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__search-text,
  &__card-description {
    display: -webkit-box;
    overflow: hidden;
    font-size: var(--text-s);
    line-height: 1.4;
    color: var(--color-muted);
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
  }

  &__badge {
    display: inline-flex;
    gap: 0.25rem;
    align-items: center;
    width: fit-content;
    margin-top: 0.25rem;
    padding: 0.125rem 0.375rem;
    font-size: var(--text-2xs);
    color: var(--color-warning);
    background: var(--color-warning-soft);
    border-radius: var(--radius-s);
  }

  &__card {
    display: grid;
    grid-template-rows: auto 1fr;

    &--small {
      grid-template-rows: none;
      grid-template-columns: 6rem 1fr;
    }
  }

  &__card-image {
    display: grid;
    place-items: center;
    aspect-ratio: 1.91;
    overflow: hidden;
    color: var(--color-faint);
    background: var(--color-surface);
    border-bottom: 1px solid var(--color-border);

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    .seo-input__card--small & {
      aspect-ratio: 1;
      border-right: 1px solid var(--color-border);
      border-bottom: 0;
    }
  }

  &__card-text {
    display: grid;
    gap: 0.125rem;
    align-content: start;
    min-width: 0;
    padding: var(--space-xs) var(--space-s);
  }

  &__card-host {
    font-size: var(--text-2xs);
    color: var(--color-faint);
    text-transform: uppercase;
  }

  &__card-title {
    overflow: hidden;
    font-size: var(--text-s);
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}
</style>
