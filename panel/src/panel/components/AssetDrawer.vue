<script setup lang="ts">
import { Check, Copy, ExternalLink, FileUp, SearchCheck, Trash2 } from '@lucide/vue'
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import PanelTabs from '../../shared/components/PanelTabs.vue'
import { useSession } from '../auth/session'
import { registries, type AssetActionProps } from '../registries'
import { acceptFor, formatBytes, hasDerivedSizes, mediaUrl, usageCount } from '../media/assets'
import type { Asset, AssetUsage, FocalPoint } from '../media/types'
import { useUploads } from '../media/useUploads'
import { useDateFormat } from '../preferences/usePreferences'
import { useProject } from '../project/useProject'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import AssetThumbnail from './AssetThumbnail.vue'
import FocalPointPicker from './FocalPointPicker.vue'
import UploadQueue from './UploadQueue.vue'

/**
 * An asset's details in a drawer: a preview (with its focal point for
 * images the server makes cropped sizes of; an SVG, served only as
 * uploaded, is drawn as large as the preview without one), what the file
 * is and its URL to copy, its alt text and title in each language, and
 * the records and settings that use it, counted together, each a link. People who
 * manage media also save the texts and focal point, with the actions
 * packages add on them (`registries.assetActions`), whose texts become
 * unsaved changes of the language shown, replace the file
 * (the asset keeps its ID, so every record shows the new file), and delete
 * it, which the server refuses while records use it, saying where.
 */
const props = defineProps<{ assetId: string }>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ updated: [asset: Asset]; deleted: [id: string] }>()

const { t, locale: panelLocale } = useI18n()
const session = useSession()
const schema = useSchema()
const project = useProject()
const toasts = useToasts()
const dates = useDateFormat()

const asset = ref<Asset | null>(null)
const usage = ref<AssetUsage | null>(null)
const failed = ref(false)
const alt = ref<Record<string, string>>({})
const title = ref<Record<string, string>>({})
const focalPoint = ref<FocalPoint | null>(null)
const saving = ref(false)
const saveError = ref('')
const copied = ref(false)
const deleting = ref(false)
const deleteBusy = ref(false)
const deleteError = ref('')
const discarding = ref(false)
const fileInput = useTemplateRef('fileInput')

const canManage = computed(() => session.can('media.manage'))
const locales = computed(() => schema.schema.value?.locales ?? [])
const locale = ref(schema.localeCodes.value[0] ?? 'en')
const localeOptions = computed(() =>
  locales.value.map((item) => ({ value: item.code, label: item.name })),
)
const changed = computed(
  () =>
    asset.value !== null &&
    JSON.stringify([clean(alt.value), clean(title.value), focalPoint.value]) !==
      JSON.stringify([clean(asset.value.alt), clean(asset.value.title), asset.value.focalPoint]),
)
const dialogTitle = computed(() => asset.value?.name ?? t('panel.media.details'))

const uploads = useUploads({
  maxBytes: project.maxUploadBytes,
  maxImagePixels: project.maxImagePixels,
  replacing: props.assetId,
  added: (replaced) => {
    showReplaced(replaced)
    uploads.clearDone()
    emit('updated', replaced)
    toasts.show(t('panel.toasts.assetReplaced'))
  },
})

/** What the actions packages add are given, for those who change the texts. */
const assetActionProps = computed<AssetActionProps | null>(() =>
  asset.value && canManage.value
    ? {
        asset: asset.value,
        place: 'details',
        locale: locale.value,
        alt: alt.value[locale.value] ?? '',
        title: title.value[locale.value] ?? '',
        apply: (texts) => {
          const code = locale.value

          if (texts.alt !== undefined) alt.value = { ...alt.value, [code]: texts.alt }
          if (texts.title !== undefined) title.value = { ...title.value, [code]: texts.title }
        },
      }
    : null,
)

/** Texts without empty languages, in a stable order, to compare. */
function clean(texts: Record<string, string>): Record<string, string> {
  return Object.fromEntries(
    Object.entries(texts)
      .map(([code, text]) => [code, text.trim()] as const)
      .filter(([, text]) => text !== '')
      .sort(([a], [b]) => a.localeCompare(b)),
  )
}

function show(next: Asset): void {
  asset.value = next
  alt.value = { ...next.alt }
  title.value = { ...next.title }
  focalPoint.value = next.focalPoint
}

async function load(): Promise<void> {
  failed.value = false

  try {
    const [found, used] = await Promise.all([
      operation<{ asset: Asset }>('assets.get', { id: props.assetId }),
      operation<AssetUsage>('assets.usage', { id: props.assetId }),
    ])

    show(found.asset)
    usage.value = used
  } catch {
    failed.value = true
  }
}

watch(
  open,
  (isOpen) => {
    if (isOpen) void load()
  },
  { immediate: true },
)

/** Every language sent, emptied ones too, so the server removes them. */
function texts(current: Record<string, string>): Record<string, string> {
  return Object.fromEntries(locales.value.map((item) => [item.code, current[item.code] ?? '']))
}

/**
 * Each language's text as saved, unless it changed since it was sent: what
 * was typed while saving stays, as an unsaved change.
 */
function merged(
  current: Record<string, string>,
  sent: Record<string, string>,
  saved: Record<string, string>,
): Record<string, string> {
  const codes = new Set([...Object.keys(current), ...Object.keys(saved)])

  return Object.fromEntries(
    [...codes].flatMap((code) => {
      const text = (current[code] ?? '') === (sent[code] ?? '') ? saved[code] : current[code]

      return text === undefined ? [] : [[code, text]]
    }),
  )
}

/**
 * Shows the asset with its new file. Texts not saved yet stay, as unsaved
 * changes; a focal point not saved yet goes, since it was chosen on the
 * earlier image.
 */
function showReplaced(replaced: Asset): void {
  const before = asset.value

  if (before) {
    alt.value = merged(alt.value, before.alt, replaced.alt)
    title.value = merged(title.value, before.title, replaced.title)
  }

  asset.value = replaced
  focalPoint.value = replaced.focalPoint
}

async function save(): Promise<void> {
  if (!asset.value) return

  saving.value = true
  saveError.value = ''

  const sent = { alt: { ...alt.value }, title: { ...title.value }, focalPoint: focalPoint.value }

  try {
    const { asset: saved } = await operation<{ asset: Asset }>('assets.update', {
      id: asset.value.id,
      alt: texts(sent.alt),
      title: texts(sent.title),
      ...(hasDerivedSizes(asset.value) ? { focalPoint: sent.focalPoint } : {}),
    })

    asset.value = saved
    alt.value = merged(alt.value, sent.alt, saved.alt)
    title.value = merged(title.value, sent.title, saved.title)
    if (JSON.stringify(focalPoint.value) === JSON.stringify(sent.focalPoint)) {
      focalPoint.value = saved.focalPoint
    }
    emit('updated', saved)
    toasts.show(t('panel.toasts.assetSaved'))
  } catch (error) {
    if (error instanceof ApiError && error.reason === 'changed') {
      await showChanged()

      return
    }

    const code = error instanceof ApiError ? Object.values(error.errors)[0] : undefined

    saveError.value = t(code ? `panel.errors.${code}` : 'panel.errors.unexpected')
  } finally {
    saving.value = false
  }
}

/**
 * Someone replaced the file or moved its focal point since it was read:
 * shows their change, keeps what was typed, and asks to save again.
 */
async function showChanged(): Promise<void> {
  saveError.value = t('panel.media.changedMeanwhile')

  try {
    const { asset: current } = await operation<{ asset: Asset }>('assets.get', {
      id: props.assetId,
    })

    // A focal point left where it was follows theirs, so saving again never undoes it.
    if (JSON.stringify(focalPoint.value) === JSON.stringify(asset.value?.focalPoint ?? null)) {
      focalPoint.value = current.focalPoint
    }
    asset.value = current
  } catch {
    saveError.value = t('panel.errors.unexpected')
  }
}

async function copyUrl(): Promise<void> {
  if (!asset.value) return

  try {
    await navigator.clipboard.writeText(new URL(mediaUrl(asset.value.url), location.href).href)
    copied.value = true
  } catch {
    copied.value = false
  }
}

function replace(event: Event): void {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]

  input.value = ''

  if (file) void uploads.add([file])
}

async function remove(): Promise<void> {
  if (!asset.value) return

  deleteBusy.value = true
  deleteError.value = ''

  try {
    await operation('assets.delete', { id: asset.value.id })
    deleting.value = false
    open.value = false
    emit('deleted', asset.value.id)
    toasts.show(t('panel.toasts.assetDeleted'))
  } catch (error) {
    if (error instanceof ApiError && error.reason === 'in_use') {
      const used = error.details.usage as AssetUsage | undefined

      if (used) usage.value = used
      deleteError.value =
        used && used.total === 0 && used.settings.length > 0
          ? t('panel.media.inUseBySettings')
          : t('panel.media.inUse', used?.total ?? 1)
    } else {
      deleteError.value = t('panel.errors.unexpected')
    }
  } finally {
    deleteBusy.value = false
  }
}

/** Where the project's settings use the asset: "SEO · Favicon", "SEO · iPhone icon", "SEO · Sharing image (Català)". */
function settingLabel(place: string): string {
  const image = /^seo\.locales\.(.+)\.image$/.exec(place)

  if (image) {
    const name =
      schema.schema.value?.locales.find((item) => item.code === image[1])?.name ?? image[1]

    return t('panel.media.seoImage', { language: name })
  }

  return place === 'seo.appleTouchIcon'
    ? t('panel.media.seoAppleTouchIcon')
    : t('panel.media.seoFavicon')
}

/** Closing with unsaved texts or focal point asks first. */
const drawerOpen = computed({
  get: () => open.value,
  set: (next) => {
    if (!next && changed.value && !saving.value) discarding.value = true
    else open.value = next
  },
})

function discard(): void {
  discarding.value = false
  open.value = false
}

function linkTitle(link: AssetUsage['links'][number]): string {
  return link.title || t('panel.records.untitled')
}
</script>

<template>
  <AppDialog v-model:open="drawerOpen" :title="dialogTitle" width="drawer">
    <template v-if="asset" #actions>
      <AppTooltip :text="t('panel.media.openFile')" align="end">
        <a
          class="asset-drawer__open"
          :href="mediaUrl(asset.url)"
          target="_blank"
          rel="noopener"
          :aria-label="`${t('panel.media.openFile')} ${t('panel.common.newTab')}`"
        >
          <AppIcon :icon="ExternalLink" :size="15" />
        </a>
      </AppTooltip>
    </template>

    <div class="asset-drawer">
      <p v-if="failed" class="asset-drawer__error" role="alert">
        {{ t('panel.media.loadFailed') }}
        <AppButton variant="ghost" @click="load">{{ t('panel.relations.retry') }}</AppButton>
      </p>
      <template v-else-if="!asset">
        <AppSkeleton height="14rem" />
        <AppSkeleton width="60%" />
        <AppSkeleton width="40%" />
      </template>
      <template v-else>
        <FocalPointPicker
          v-if="hasDerivedSizes(asset)"
          v-model="focalPoint"
          :asset="asset"
          :disabled="!canManage"
        />
        <div v-else-if="asset.kind === 'image'" class="asset-drawer__picture">
          <img
            class="asset-drawer__picture-image"
            :src="mediaUrl(asset.url)"
            :alt="asset.alt[Object.keys(asset.alt)[0] ?? ''] ?? ''"
          />
        </div>
        <video
          v-else-if="asset.kind === 'video'"
          class="asset-drawer__media"
          :src="mediaUrl(asset.url)"
          controls
          preload="metadata"
        />
        <audio
          v-else-if="asset.kind === 'audio'"
          class="asset-drawer__audio"
          :src="mediaUrl(asset.url)"
          controls
          preload="metadata"
        />
        <AssetThumbnail v-else class="asset-drawer__document" :asset="asset" />
        <p v-if="hasDerivedSizes(asset)" class="asset-drawer__hint">
          {{ canManage ? t('panel.media.focalPointIntro') : t('panel.media.focalPointReadOnly') }}
        </p>

        <dl class="asset-drawer__info">
          <div>
            <dt>{{ t('panel.media.info.name') }}</dt>
            <dd>{{ asset.name }}</dd>
          </div>
          <div>
            <dt>{{ t('panel.media.info.type') }}</dt>
            <dd>{{ asset.mime }}</dd>
          </div>
          <div>
            <dt>{{ t('panel.media.info.size') }}</dt>
            <dd>{{ formatBytes(asset.size, panelLocale) }}</dd>
          </div>
          <div v-if="asset.width && asset.height">
            <dt>{{ t('panel.media.info.dimensions') }}</dt>
            <dd>{{ t('panel.media.dimensions', { width: asset.width, height: asset.height }) }}</dd>
          </div>
          <div>
            <dt>{{ t('panel.media.info.uploaded') }}</dt>
            <dd>{{ dates.dateTime(asset.createdAt) }}</dd>
          </div>
          <div class="asset-drawer__url">
            <dt>{{ t('panel.media.info.url') }}</dt>
            <dd>
              <code>{{ asset.url }}</code>
              <AppTooltip :text="t('panel.media.copyUrl')">
                <button
                  type="button"
                  class="asset-drawer__copy"
                  :aria-label="t('panel.media.copyUrl')"
                  @click="copyUrl"
                >
                  <AppIcon :icon="copied ? Check : Copy" :size="14" />
                </button>
              </AppTooltip>
              <span class="visually-hidden" role="status">{{
                copied ? t('panel.records.info.copied') : ''
              }}</span>
            </dd>
          </div>
        </dl>

        <form class="asset-drawer__texts" @submit.prevent="save">
          <h3 class="asset-drawer__heading">{{ t('panel.media.texts') }}</h3>
          <PanelTabs
            v-if="localeOptions.length > 1"
            v-model="locale"
            id-prefix="asset-locale"
            controls="asset-texts"
            :label="t('panel.records.language')"
            :tabs="localeOptions"
          />
          <div
            v-if="assetActionProps && registries.assetActions.all().length > 0"
            class="asset-drawer__asset-actions"
          >
            <component
              :is="action.component"
              v-for="action in registries.assetActions.all()"
              :key="action.name"
              v-bind="assetActionProps"
            />
          </div>
          <fieldset id="asset-texts" class="asset-drawer__fields" :disabled="!canManage">
            <FormField
              :id="`asset-alt-${locale}`"
              v-slot="{ describedBy }"
              :label="t('panel.media.alt')"
              :hint="t('panel.media.altHint')"
              :detail="localeOptions.length > 1 ? locale.toUpperCase() : undefined"
            >
              <textarea
                :id="`asset-alt-${locale}`"
                v-model="alt[locale]"
                rows="2"
                maxlength="500"
                :aria-describedby="describedBy"
              />
            </FormField>
            <FormField
              :id="`asset-title-${locale}`"
              :label="t('panel.media.titleLabel')"
              :detail="localeOptions.length > 1 ? locale.toUpperCase() : undefined"
            >
              <input :id="`asset-title-${locale}`" v-model="title[locale]" maxlength="200" />
            </FormField>
          </fieldset>
          <p v-if="saveError" class="asset-drawer__error" role="alert">{{ saveError }}</p>
          <div v-if="canManage" class="asset-drawer__actions">
            <AppButton type="submit" :busy="saving" :disabled="!changed">
              {{ t('panel.common.save') }}
            </AppButton>
          </div>
        </form>

        <section class="asset-drawer__section" aria-labelledby="asset-usage">
          <h3 id="asset-usage" class="asset-drawer__heading">
            {{ t('panel.media.usage') }}
            <span v-if="usage" class="asset-drawer__count">{{ usageCount(usage) }}</span>
          </h3>
          <p
            v-if="usage && usage.total === 0 && usage.settings.length === 0"
            class="asset-drawer__muted"
          >
            {{ t('panel.media.unused') }}
          </p>
          <ul v-if="usage && usage.settings.length > 0" class="asset-drawer__links" role="list">
            <li v-for="place in usage.settings" :key="place">
              <AppIcon :icon="SearchCheck" :size="14" />
              <RouterLink v-if="session.can('project.manage')" :to="{ name: 'seo' }">{{
                settingLabel(place)
              }}</RouterLink>
              <span v-else>{{ settingLabel(place) }}</span>
            </li>
          </ul>
          <ul v-if="usage && usage.links.length > 0" class="asset-drawer__links" role="list">
            <li v-for="link in usage.links" :key="link.record.id">
              <AppIcon
                :icon="MODEL_KIND_ICONS[schema.modelById(link.modelId)?.kind ?? 'collection']"
                :size="14"
              />
              <RouterLink
                :to="{
                  name: 'record',
                  params: { model: link.record.model, id: link.record.id },
                }"
                >{{ linkTitle(link) }}</RouterLink
              >
              <span class="asset-drawer__muted">{{ schema.modelById(link.modelId)?.label }}</span>
            </li>
          </ul>
          <p v-if="usage && usage.total > usage.links.length" class="asset-drawer__muted">
            {{ t('panel.media.usageHidden', usage.total - usage.links.length) }}
          </p>
        </section>

        <section v-if="canManage" class="asset-drawer__section" aria-labelledby="asset-file">
          <h3 id="asset-file" class="asset-drawer__heading">{{ t('panel.media.file') }}</h3>
          <p class="asset-drawer__muted">{{ t('panel.media.replaceHint') }}</p>
          <UploadQueue
            :items="uploads.items.value"
            @retry="uploads.retry"
            @remove="uploads.remove"
          />
          <div class="asset-drawer__actions asset-drawer__actions--start">
            <AppButton variant="secondary" @click="fileInput?.click()">
              <AppIcon :icon="FileUp" />
              {{ t('panel.media.replace') }}
            </AppButton>
            <input
              ref="fileInput"
              class="visually-hidden"
              type="file"
              tabindex="-1"
              aria-hidden="true"
              :accept="acceptFor([asset.kind])"
              @change="replace"
            />
            <AppButton variant="danger" @click="((deleteError = ''), (deleting = true))">
              <AppIcon :icon="Trash2" />
              {{ t('panel.media.delete') }}
            </AppButton>
          </div>
        </section>
      </template>
    </div>

    <ConfirmDialog
      v-if="asset"
      v-model:open="deleting"
      :title="t('panel.media.deleteTitle', { name: asset.name })"
      :action="t('panel.media.deleteAction')"
      :busy="deleteBusy"
      :error="deleteError"
      @confirm="remove"
    >
      <p>{{ t('panel.media.deleteText') }}</p>
      <ul v-if="deleteError && usage" class="asset-drawer__refused" role="list">
        <li v-for="link in usage.links" :key="link.record.id">
          {{ linkTitle(link) }} · {{ schema.modelById(link.modelId)?.label }}
        </li>
      </ul>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="discarding"
      :title="t('panel.media.discardTitle')"
      :action="t('panel.relations.discard')"
      @confirm="discard"
    >
      <p>{{ t('panel.media.discardText') }}</p>
    </ConfirmDialog>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;
@use '../../styles/tabs';

.asset-drawer {
  // Holds what is positioned inside it, such as visually hidden inputs, so
  // they scroll with the content instead of stretching the drawer.
  position: relative;
  display: grid;
  align-content: start;
  gap: var(--space-m);
  min-height: 0;
  overflow-y: auto;
  margin: 0 calc(var(--space-l) * -1);
  padding: 0 var(--space-l) var(--space-l);

  // It scrolls with no padding on top, unlike the dialog around it.
  --sticky-inset: 0px;

  // A control reached by focus stays clear of the sticky languages.
  @include tabs.where-sticky {
    scroll-padding-top: calc(2.75rem + var(--space-xs));
  }

  &__open {
    display: grid;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    color: var(--color-muted);
    border-radius: var(--radius-s);

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &__media {
    width: 100%;
    max-height: 22rem;
    background: #000;
    border-radius: var(--radius-l);
  }

  &__audio {
    width: 100%;
  }

  &__document {
    height: 8rem;
    border-radius: var(--radius-l);
  }

  // An image served only as uploaded, such as an SVG, which may have no
  // size of its own: drawn as large as the preview, its proportions kept.
  &__picture {
    @include checkerboard;

    display: grid;
    height: 16rem;
    padding: var(--space-s);
    border-radius: var(--radius-l);
  }

  &__picture-image {
    width: 100%;
    height: 100%;
    min-height: 0;
    object-fit: contain;
  }

  &__hint {
    margin: calc(var(--space-xs) * -1) 0 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__info {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(11rem, 1fr));
    gap: var(--space-s) var(--space-m);
    margin: 0;
    font-size: var(--text-s);

    dt {
      font-size: var(--text-xs);
      color: var(--color-faint);
    }

    dd {
      margin: 0;
      overflow-wrap: anywhere;
    }
  }

  &__url {
    grid-column: 1 / -1;

    dd {
      display: flex;
      gap: var(--space-xs);
      align-items: center;
    }

    code {
      min-width: 0;
      overflow: hidden;
      font-size: var(--text-xs);
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }

  &__copy {
    display: grid;
    flex: none;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    padding: 0;
    color: var(--color-faint);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &__texts,
  &__section {
    display: grid;
    gap: var(--space-s);
    padding-top: var(--space-m);
    border-top: 1px solid var(--color-border);
  }

  &__asset-actions {
    display: grid;
    gap: var(--space-xs);
  }

  &__fields {
    display: grid;
    gap: var(--space-s);
    margin: 0;
    padding: 0;
    border: 0;

    textarea,
    input {
      @include text-control;
    }
  }

  &__heading {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-muted);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  &__count {
    font-weight: 500;
    color: var(--color-faint);
  }

  &__links {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: var(--text-s);

    li {
      display: flex;
      gap: var(--space-xs);
      align-items: center;
      color: var(--color-muted);
    }

    a {
      color: var(--color-text);
      font-weight: 500;
    }
  }

  &__muted {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    justify-content: flex-end;

    &--start {
      justify-content: space-between;
    }
  }

  &__error {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__refused {
    margin: 0;
    padding-left: var(--space-m);
    font-size: var(--text-s);
  }
}
</style>
