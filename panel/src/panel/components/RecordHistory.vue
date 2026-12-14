<script setup lang="ts">
import { ArrowLeft, ExternalLink, KeyRound, RotateCcw } from '@lucide/vue'
import { computed, ref, shallowRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import { recordConflict, recordHolder, type RecordConflict } from '../content/recordConflict'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import RecordConflictNotice from './RecordConflictNotice.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { avatarColor, initials } from '../../shared/format'
import {
  compareRevision,
  fieldNames,
  filesText,
  isCardRow,
  revisionLabelKey,
  rowAssetIds,
  valueText,
  type RevisionDetail,
  type RevisionPlace,
  type RevisionRow,
  type RevisionSummary,
} from '../content/history'
import type { EditorRecord, RecordEditors } from '../content/types'
import type { Asset } from '../media/types'
import { docsUrl } from '../docs'
import { useDateFormat } from '../preferences/usePreferences'
import type { Model } from '../schema/types'
import { TWITTER_CARDS, type SeoValue } from '../seo/seo'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { actorName } from '../users/users'

/**
 * A record's history, in a drawer beside its form: the revisions kept
 * (newest first, older ones on demand), each with what was done, by whom,
 * and when. Opening one shows its values next to the current draft, field
 * by field and language by language, the differences only unless asked
 * for every value; a changed blocks or SEO value shows the blocks and
 * parts that changed, each named by where it sits, and files read as
 * their names. People who may edit the record restore a revision as its
 * draft, after confirming (which says when unsaved edits in the form
 * would be lost); it never publishes. The drawer reads the history each
 * time it opens, so it never shows a stale list.
 */
const props = defineProps<{
  record: EditorRecord
  model: Model
  canRestore: boolean
  /** Whether the form holds unsaved edits, which restoring replaces. */
  dirty: boolean
}>()

const emit = defineEmits<{
  restored: [result: { record: EditorRecord; editors: RecordEditors }]
  /** Someone saved the record since it was read: read it again. */
  reload: []
}>()

const open = defineModel<boolean>('open', { required: true })
const { t } = useI18n()
const dates = useDateFormat()
const schema = useSchema()
const toasts = useToasts()

const PAGE = 30
/** The most files `assets.list` names at once. */
const ASSET_PAGE = 100

const revisions = ref<RevisionSummary[]>([])
const next = ref<string | null>(null)
const listState = ref<'loading' | 'ready' | 'failed'>('loading')
const loadingMore = ref(false)
const detail = ref<RevisionDetail | null>(null)
const detailState = ref<'idle' | 'loading' | 'failed'>('idle')
const onlyChanged = ref(true)
const confirming = ref(false)
const restoring = ref(false)
const refused = ref('')
/** What someone saved since the record was read, which refused restoring over it. */
const conflict = shallowRef<RecordConflict | null>(null)
/** The names of the files the open revision's rows compare, by asset ID. */
const assetNames = shallowRef(new Map<string, string>())

const words = computed(() => ({
  yes: t('panel.records.history.yes'),
  no: t('panel.records.history.no'),
  items: (count: number) => t('panel.records.history.items', count),
}))
const rows = computed(() =>
  detail.value
    ? compareRevision(
        props.model,
        detail.value.values,
        props.record.draft,
        schema.localeCodes.value,
        schema.modelById,
      )
    : [],
)
const title = computed(() =>
  detail.value ? t(revisionLabelKey(detail.value)) : t('panel.records.history.title'),
)
const shownRows = computed(() =>
  onlyChanged.value ? rows.value.filter((row) => row.changed) : rows.value,
)

/** Only the latest read may fill the drawer: earlier replies arrive too late. */
let latest = 0

watch(open, (opened) => {
  if (!opened) return

  detail.value = null
  detailState.value = 'idle'
  refused.value = ''
  conflict.value = null
  void load()
})

async function load(before: string | null = null): Promise<void> {
  const request = ++latest

  if (before === null) {
    listState.value = 'loading'
    revisions.value = []
  } else {
    loadingMore.value = true
  }

  try {
    const result = await operation<{ revisions: RevisionSummary[]; next: string | null }>(
      'records.revisions',
      { id: props.record.id, limit: PAGE, ...(before ? { before } : {}) },
    )

    if (request !== latest) return

    revisions.value = [...revisions.value, ...result.revisions]
    next.value = result.next
    listState.value = 'ready'
  } catch {
    if (request === latest && before === null) listState.value = 'failed'
    if (before !== null) toasts.show(t('panel.records.history.loadFailed'), 'error')
  } finally {
    loadingMore.value = false
  }
}

async function show(revision: RevisionSummary): Promise<void> {
  const request = ++latest
  detailState.value = 'loading'
  refused.value = ''
  conflict.value = null

  try {
    const result = await operation<{ revision: RevisionDetail }>('records.revision', {
      id: revision.id,
    })

    if (request !== latest) return

    detail.value = result.revision
    detailState.value = 'idle'
    void loadAssetNames(request)
  } catch {
    if (request === latest) detailState.value = 'failed'
  }
}

/**
 * Reads the names of the files the rows compare, a hundred at a time, so
 * a media, gallery, or sharing image value reads as file names; a file no
 * longer in the library reads as deleted. Until they arrive, or if reading
 * them fails, the rows show the IDs.
 */
async function loadAssetNames(request: number): Promise<void> {
  const ids = [...new Set(rows.value.flatMap(rowAssetIds))]
  const names = new Map<string, string>()

  assetNames.value = new Map()

  try {
    for (let start = 0; start < ids.length && request === latest; start += ASSET_PAGE) {
      const page = ids.slice(start, start + ASSET_PAGE)
      const { assets } = await operation<{ assets: Asset[] }>('assets.list', {
        ids: page,
        limit: ASSET_PAGE,
      })
      const found = new Map(assets.map((asset) => [asset.id, asset.name]))

      for (const id of page) names.set(id, found.get(id) ?? t('panel.media.missing'))
    }
  } catch {
    return
  }

  if (request === latest) assetNames.value = new Map(names)
}

/** A value of a row in a few words: files by name, the X card by its label. */
function cellText(row: RevisionRow, value: unknown): string {
  if (isCardRow(row) && TWITTER_CARDS.some((card) => card === value)) {
    return t(`panel.seo.cards.${String(value)}`)
  }

  if (rowAssetIds(row).length > 0) return filesText(value, assetNames.value)

  return valueText(value, words.value, schema.modelById)
}

function back(): void {
  ++latest
  detail.value = null
  detailState.value = 'idle'
  refused.value = ''
  conflict.value = null
}

/** The SEO parts' labels, as the SEO field's form names them. */
const SEO_LABELS: Record<keyof SeoValue, string> = {
  title: 'panel.seo.title',
  description: 'panel.seo.description',
  image: 'panel.seo.image',
  noIndex: 'panel.seo.noIndex',
  canonical: 'panel.seo.canonical',
  twitterCard: 'panel.seo.card',
}

function placeLabel(place: RevisionPlace): string {
  if (place.kind === 'field') return place.field.label
  if (place.kind === 'part') return t(SEO_LABELS[place.name])

  return `${place.index + 1} · ${place.model?.label ?? t('panel.kinds.block')}`
}

function placeText(row: RevisionRow): string {
  return row.place.map(placeLabel).join(' › ')
}

/**
 * Whether the row's block is new in the draft or gone from it: such a row
 * ends at the block, so its last place says so.
 */
function blockChange(row: RevisionRow): 'added' | 'removed' | null {
  const last = row.place.at(-1)

  return last?.kind === 'block' && last.change !== 'changed' ? last.change : null
}

function authorName(revision: RevisionSummary): string {
  if (!revision.actor) return t('panel.records.history.someone')

  return actorName(revision.actor, t)
}

/**
 * Who made a revision: the scheduler's publications name the person or
 * token who planned them, as planned by them.
 */
function byLine(revision: RevisionSummary): string {
  return t(
    revision.origin === 'schedule'
      ? 'panel.records.history.scheduledBy'
      : 'panel.records.history.by',
    { name: authorName(revision) },
  )
}

function localeList(codes: string[] | null): string {
  if (codes === null) return t('panel.records.history.allLanguages')

  return codes.join(', ')
}

/** Reads the record again, so a restore goes over what was saved since. */
function reload(): void {
  conflict.value = null
  emit('reload')
}

/**
 * Restores the open revision over the version the record was read at, or
 * with `over`, over the one someone saved since.
 */
async function restore(over: number | null = null): Promise<void> {
  if (!detail.value) return

  restoring.value = true
  refused.value = ''
  conflict.value = null

  try {
    const result = await operation<{ record: EditorRecord; editors: RecordEditors }>(
      'records.restoreRevision',
      { id: detail.value.id, version: over ?? props.record.meta.version },
    )
    confirming.value = false
    open.value = false
    emit('restored', result)
    toasts.show(t('panel.records.history.restored'))
  } catch (error) {
    confirming.value = false

    const holder = recordHolder(error)
    const found = recordConflict(error)

    if (found) {
      conflict.value = found
    } else if (holder !== null) {
      refused.value = t('panel.records.locked', { name: holder })
    } else if (error instanceof ApiError && Object.keys(error.errors).length > 0) {
      refused.value = t('panel.records.history.restoreRefused', {
        names: fieldNames(props.model, Object.keys(error.errors)).join(', '),
      })
    } else {
      toasts.show(t('panel.errors.unexpected'), 'error')
    }
  } finally {
    restoring.value = false
  }
}
</script>

<template>
  <AppDialog v-model:open="open" width="drawer" :title="title" :locked="restoring">
    <template v-if="detail" #start>
      <AppTooltip :text="t('panel.records.history.back')">
        <button
          type="button"
          class="record-history__back"
          :aria-label="t('panel.records.history.back')"
          @click="back"
        >
          <AppIcon :icon="ArrowLeft" />
        </button>
      </AppTooltip>
    </template>
    <template #actions>
      <a
        class="record-history__docs"
        :href="docsUrl('history')"
        target="_blank"
        rel="noopener noreferrer"
        :aria-label="`${t('panel.docs.link')} ${t('panel.common.newTab')}`"
      >
        {{ t('panel.docs.link') }}
        <AppIcon :icon="ExternalLink" :size="14" />
      </a>
    </template>

    <div class="record-history">
      <template v-if="detail">
        <header class="record-history__head">
          <p class="record-history__byline">
            <template v-if="detail.origin !== 'edit' && detail.origin !== 'restore'"
              >{{ t(`panel.records.history.origins.${detail.origin}`) }} ·</template
            >
            <time :datetime="detail.createdAt">{{ dates.dateTime(detail.createdAt) }}</time>
            · {{ byLine(detail) }}
          </p>
          <AppButton
            v-if="canRestore"
            variant="secondary"
            :disabled="restoring"
            @click="confirming = true"
          >
            <AppIcon :icon="RotateCcw" />
            {{ t('panel.records.history.restore') }}
          </AppButton>
        </header>
        <dl class="record-history__facts">
          <div>
            <dt>{{ t('panel.records.status') }}</dt>
            <dd><StatusBadge :status="detail.status" short /></dd>
          </div>
          <div>
            <dt>{{ t('panel.records.history.languages') }}</dt>
            <dd>{{ localeList(detail.locales) }}</dd>
          </div>
        </dl>
        <AppNotice v-if="refused" tone="danger" role="alert">{{ refused }}</AppNotice>
        <RecordConflictNotice
          v-if="conflict"
          :conflict="conflict"
          :disabled="restoring"
          @reload="reload"
          @overwrite="restore(conflict.version)"
        />
        <div class="record-history__compare-head">
          <h4 class="record-history__subtitle">{{ t('panel.records.history.compare') }}</h4>
          <label class="record-history__switch">
            <AppSwitch v-model="onlyChanged" />
            {{ t('panel.records.history.onlyChanged') }}
          </label>
        </div>
        <p v-if="shownRows.length === 0" class="record-history__empty">
          {{ t('panel.records.history.noChanges') }}
        </p>
        <table v-else class="record-history__table">
          <colgroup>
            <col class="record-history__field-column" />
            <col />
            <col />
          </colgroup>
          <thead>
            <tr>
              <th scope="col">{{ t('panel.records.history.field') }}</th>
              <th scope="col">{{ t('panel.records.history.revision') }}</th>
              <th scope="col">{{ t('panel.records.history.current') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in shownRows"
              :key="row.key"
              :class="{ 'record-history__row--changed': !onlyChanged && row.changed }"
            >
              <th scope="row">
                {{ row.field.label }}
                <span v-if="row.locale" class="record-history__locale">{{ row.locale }}</span>
                <span v-if="row.place.length > 0" class="record-history__place"
                  >{{ placeText(row) }}
                  <span
                    v-if="blockChange(row)"
                    :class="[
                      'record-history__change',
                      `record-history__change--${blockChange(row)}`,
                    ]"
                    >{{ t(`panel.records.history.${blockChange(row)}`) }}</span
                  ></span
                >
              </th>
              <td>{{ cellText(row, row.revision) || '—' }}</td>
              <td>{{ cellText(row, row.current) || '—' }}</td>
            </tr>
          </tbody>
        </table>
      </template>

      <template v-else>
        <p class="record-history__intro">{{ t('panel.records.history.intro') }}</p>
        <p v-if="listState === 'failed'" class="record-history__error" role="alert">
          {{ t('panel.records.history.loadFailed') }}
        </p>
        <p v-else-if="detailState === 'failed'" class="record-history__error" role="alert">
          {{ t('panel.records.history.loadFailed') }}
        </p>
        <p
          v-else-if="listState === 'ready' && revisions.length === 0"
          class="record-history__empty"
        >
          {{ t('panel.records.history.empty') }}
        </p>
        <ol
          v-if="revisions.length > 0"
          class="record-history__list"
          :aria-busy="detailState === 'loading'"
        >
          <li v-for="revision in revisions" :key="revision.id">
            <button
              type="button"
              class="record-history__item"
              :disabled="detailState === 'loading'"
              @click="show(revision)"
            >
              <span
                class="record-history__avatar"
                :style="
                  revision.actor?.type === 'user'
                    ? { background: avatarColor(authorName(revision)) }
                    : undefined
                "
                aria-hidden="true"
              >
                <AppIcon v-if="revision.actor?.type === 'token'" :icon="KeyRound" :size="10" />
                <template v-else>{{ initials(authorName(revision)) }}</template>
              </span>
              <span class="record-history__text">
                <span class="record-history__action">
                  {{ t(revisionLabelKey(revision)) }}
                  <span
                    v-if="revision.origin !== 'edit' && revision.origin !== 'restore'"
                    class="record-history__origin"
                    >{{ t(`panel.records.history.origins.${revision.origin}`) }}</span
                  >
                </span>
                <span class="record-history__when">
                  <time :datetime="revision.createdAt">{{
                    dates.dateTime(revision.createdAt)
                  }}</time>
                  · {{ byLine(revision) }}
                </span>
              </span>
            </button>
          </li>
        </ol>
        <AppButton
          v-if="next"
          class="record-history__more"
          variant="secondary"
          :busy="loadingMore"
          @click="load(next)"
        >
          {{ t('panel.records.history.more') }}
        </AppButton>
      </template>
    </div>

    <ConfirmDialog
      v-model:open="confirming"
      tone="neutral"
      :title="t('panel.records.history.restoreTitle')"
      :action="t('panel.records.history.restore')"
      :busy="restoring"
      @confirm="restore()"
    >
      <p>{{ t('panel.records.history.restoreText') }}</p>
      <p v-if="dirty">{{ t('panel.records.history.restoreUnsaved') }}</p>
    </ConfirmDialog>
  </AppDialog>
</template>

<style lang="scss" scoped>
.record-history {
  display: grid;
  gap: var(--space-s);
  align-content: start;

  &__docs {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    font-size: var(--text-s);
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  &__intro,
  &__empty {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__back {
    display: grid;
    flex: none;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    margin-inline-start: calc(var(--space-2xs) * -1);
    color: var(--color-muted);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &__byline {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__head {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
  }

  &__list {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__item {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    width: 100%;
    padding: var(--space-xs) var(--space-s);
    color: inherit;
    text-align: start;
    font: inherit;
    background: none;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
    cursor: pointer;

    &:hover:not(:disabled) {
      background: var(--color-surface-raised);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__avatar {
    display: inline-grid;
    flex: none;
    place-items: center;
    width: 1.5rem;
    height: 1.5rem;
    font-size: var(--text-2xs);
    font-weight: 600;
    color: #fff;
    background: var(--color-faint);
    border-radius: 50%;
  }

  &__text {
    display: grid;
    min-width: 0;
  }

  &__action {
    font-weight: 500;
  }

  &__origin {
    margin-inline-start: var(--space-2xs);
    font-size: var(--text-xs);
    font-weight: 400;
    color: var(--color-muted);
  }

  &__when {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__more {
    justify-self: start;
  }

  &__facts {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs) var(--space-l);
    margin: 0;
    padding: var(--space-xs) var(--space-s);
    font-size: var(--text-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);

    div {
      display: flex;
      gap: var(--space-xs);
      align-items: center;
    }

    dt {
      color: var(--color-muted);
    }

    dd {
      margin: 0;
    }
  }

  &__compare-head {
    display: flex;
    margin-block-start: var(--space-s);
    flex-wrap: wrap;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
  }

  &__switch {
    display: inline-flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);
    font-weight: 600;
  }

  &__table {
    width: 100%;
    table-layout: fixed;
    font-size: var(--text-s);
    border-collapse: collapse;

    th,
    td {
      padding: var(--space-xs);
      overflow-wrap: anywhere;
      text-align: start;
      vertical-align: top;
      border-bottom: 1px solid var(--color-border);
    }

    thead th {
      font-size: var(--text-xs);
      font-weight: 500;
      color: var(--color-muted);
    }

    tbody th {
      font-weight: 500;
    }
  }

  &__field-column {
    width: 30%;
  }

  &__row--changed {
    th {
      box-shadow: inset 2px 0 var(--color-warning);
    }

    td:first-of-type {
      background: var(--color-warning-soft);
    }
  }

  &__locale {
    display: inline-block;
    margin-inline-start: var(--space-2xs);
    padding: 0 var(--space-2xs);
    font-weight: 400;
    background: var(--color-neutral-soft);
    border-radius: var(--radius-s);
    font-family: var(--font-mono, monospace);
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__change {
    display: inline-block;
    margin-inline-start: var(--space-2xs);
    padding: 0 var(--space-xs);
    border-radius: 999px;
    font-size: var(--text-xs);
    font-weight: 500;

    &--added {
      background: var(--color-success-soft);
      color: var(--color-success);
    }

    &--removed {
      background: var(--color-danger-soft);
      color: var(--color-danger);
    }
  }

  &__place {
    display: block;
    margin-block-start: var(--space-2xs);
    font-weight: 400;
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}
</style>
