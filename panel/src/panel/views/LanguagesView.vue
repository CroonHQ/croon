<script setup lang="ts">
import { Trash2 } from '@lucide/vue'
import { computed, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import LanguagePicker from '../components/LanguagePicker.vue'
import MakePublicDialog from '../components/MakePublicDialog.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import SchemaStateNotice from '../components/SchemaStateNotice.vue'
import { localeName, newlyPublic, withPublicPrimary } from '../schema/locales'
import type { Locale, LocaleCheck } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'

/**
 * The content languages, primary first. Translated fields hold a value per
 * language, and required ones need it in every public language to publish;
 * the primary language is the fallback of the others, and is always public.
 * A hidden language is being prepared: editors translate it, records publish
 * without it, and sites cannot read it yet. Languages reorder by dragging their
 * handles (or from the keyboard on them); the first one is the primary.
 * Saving a language made public first asks the server which published
 * records have required fields empty in it, and confirms when there are.
 * Removing a saved language asks first, and asks to type its name when
 * models with translated fields have records, which may hold content in it.
 */
const { t } = useI18n()
const schema = useSchema()
const toasts = useToasts()
const { message, capture, clear, fieldError } = useFormErrors()

const locales = ref<Locale[]>([])
const saving = ref(false)
/** Languages being made public that published records lack required values in. */
const gaps = ref<LocaleCheck[]>([])
const confirming = ref(false)
const stored = computed(() => schema.schema.value?.locales ?? [])
const removed = computed(() =>
  stored.value.filter((locale) => !locales.value.some((item) => item.code === locale.code)),
)
const codes = computed(() => locales.value.map((locale) => locale.code))
const dirty = computed(() => JSON.stringify(locales.value) !== JSON.stringify(stored.value))

// Languages listed as bare codes in project.json are named after their code;
// suggest their real name, stored on the next save.
watch(
  stored,
  (current) => {
    locales.value = current.map((locale) => ({
      ...locale,
      name: locale.name === locale.code ? localeName(locale.code) : locale.name,
    }))
  },
  { immediate: true },
)

/** A new language is named in itself, editable, and starts in preparation. */
function add(code: string): void {
  if (!locales.value.some((locale) => locale.code === code)) {
    locales.value = [...locales.value, { code, name: localeName(code), status: 'hidden' }]
  }
}

const list = useTemplateRef('list')
const reorder = useReorderableList({
  list,
  keys: () => locales.value.map((locale) => locale.code),
  name: (code) => locales.value.find((locale) => locale.code === code)?.name ?? code,
  move: (from, to) => {
    locales.value = withPublicPrimary(moveIndex(locales.value, from, to))
  },
})

/** The saved language whose removal is being confirmed. */
const removing = ref<Locale | null>(null)
const confirmingRemoval = computed({
  get: () => removing.value !== null,
  set: (open) => {
    if (!open) removing.value = null
  },
})
/** Whether records of models with translated fields exist, which may hold content in it. */
const hasContent = ref(false)
/** The language whose removal is getting ready to ask. */
const checking = ref<string | null>(null)

/**
 * Removes a language from the list, asking first for a saved one. Removing
 * the primary language makes the next one primary, and public.
 */
async function remove(locale: Locale): Promise<void> {
  if (!stored.value.some((item) => item.code === locale.code)) {
    drop(locale)

    return
  }

  checking.value = locale.code

  try {
    const translated = (schema.schema.value?.models ?? []).filter(
      (model) => model.kind !== 'block' && model.fields.some((field) => field.localized),
    )
    const counts = await Promise.all(
      translated.map((model) =>
        operation<{ total: number }>('records.list', { modelId: model.id, limit: 1 }),
      ),
    )
    hasContent.value = counts.some(({ total }) => total > 0)
  } catch {
    // Without knowing, the name is asked for, as for a language with content.
    hasContent.value = true
  } finally {
    checking.value = null
  }

  removing.value = locale
}

function drop(locale: Locale): void {
  locales.value = withPublicPrimary(locales.value.filter((item) => item.code !== locale.code))
}

function confirmRemoval(): void {
  if (removing.value) drop(removing.value)

  removing.value = null
}

/** Checks the languages being made public, then saves, or asks first. */
async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    const checks = await Promise.all(
      newlyPublic(stored.value, locales.value).map((locale) =>
        operation<LocaleCheck>('locales.check', { code: locale.code }),
      ),
    )
    gaps.value = checks.filter((check) => check.total > 0)
  } catch (error) {
    capture(error)
    saving.value = false

    return
  }

  if (gaps.value.length > 0) {
    confirming.value = true
    saving.value = false

    return
  }

  await store()
}

async function store(): Promise<void> {
  saving.value = true
  clear()

  try {
    await schema.change('locales.update', {
      locales: locales.value.map((locale) => ({ ...locale, name: locale.name.trim() })),
    })
    toasts.show(t('panel.toasts.languagesSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageColumn class="languages">
    <PageHeader
      :title="t('panel.languages.title')"
      :description="t('panel.languages.intro')"
      docs="languages"
    />
    <div class="languages__body">
      <SchemaStateNotice />
      <p v-if="message || fieldError('locales')" class="languages__error" role="alert">
        {{ message || t('panel.languages.invalid') }}
      </p>

      <ol ref="list" class="languages__list">
        <li
          v-for="(locale, index) in locales"
          :key="locale.code"
          class="languages__item"
          :class="{ 'languages__item--picked': reorder.picked.value === locale.code }"
          data-reorder-item
        >
          <DragHandle
            v-if="schema.editable.value && locales.length > 1"
            :item="locale.code"
            :name="locale.name"
            :picked="reorder.picked.value === locale.code"
            @keydown="reorder.onKeydown($event, locale.code)"
            @blur="reorder.onBlur(locale.code)"
          />
          <code class="languages__code">{{ locale.code }}</code>
          <template v-if="schema.editable.value">
            <label class="visually-hidden" :for="`language-name-${locale.code}`">{{
              t('panel.languages.name', { code: locale.code })
            }}</label>
            <input
              :id="`language-name-${locale.code}`"
              v-model="locale.name"
              class="languages__name"
              maxlength="50"
              autocomplete="off"
            />
          </template>
          <span v-else class="languages__name">{{ locale.name }}</span>
          <span v-if="index === 0" class="languages__status languages__status--primary">{{
            t('panel.languages.primary')
          }}</span>
          <template v-else-if="schema.editable.value">
            <label class="visually-hidden" :for="`language-status-${locale.code}`">{{
              t('panel.languages.status', { code: locale.code })
            }}</label>
            <select
              :id="`language-status-${locale.code}`"
              v-model="locale.status"
              class="languages__select"
            >
              <option value="public">{{ t('panel.languages.statuses.public') }}</option>
              <option value="hidden">{{ t('panel.languages.statuses.hidden') }}</option>
            </select>
          </template>
          <span v-else class="languages__status" :class="`languages__status--${locale.status}`">{{
            t(`panel.languages.statuses.${locale.status}`)
          }}</span>
          <span v-if="schema.editable.value" class="languages__actions">
            <AppTooltip
              v-if="locales.length > 1"
              :text="t('panel.languages.remove', { code: locale.code })"
            >
              <AppButton
                variant="ghost"
                size="icon"
                :aria-label="t('panel.languages.remove', { code: locale.code })"
                :busy="checking === locale.code"
                @click="void remove(locale)"
              >
                <AppIcon :icon="Trash2" />
              </AppButton>
            </AppTooltip>
          </span>
        </li>
      </ol>

      <p class="languages__hint">
        {{ t('panel.languages.orderHint') }} {{ t('panel.languages.statusHint') }}
      </p>
      <p class="visually-hidden" role="status">{{ reorder.announcement.value }}</p>

      <p v-if="removed.length > 0" class="languages__warning" role="note">
        {{ t('panel.languages.removeWarning') }}
      </p>

      <div v-if="schema.editable.value" class="languages__add">
        <label class="visually-hidden" for="language-pick">{{ t('panel.languages.add') }}</label>
        <LanguagePicker id="language-pick" :exclude="codes" @pick="add" />
      </div>

      <div v-if="schema.editable.value">
        <AppButton :disabled="!dirty" :busy="saving" @click="save">{{
          t('panel.common.save')
        }}</AppButton>
      </div>
    </div>
    <MakePublicDialog
      v-model:open="confirming"
      :checks="gaps"
      :locales="locales"
      @confirm="store"
    />
    <ConfirmDialog
      v-model:open="confirmingRemoval"
      :title="t('panel.languages.removeTitle', { name: removing?.name ?? '' })"
      :action="t('panel.languages.removeAction')"
      :type-to-confirm="hasContent ? removing?.name : undefined"
      @confirm="confirmRemoval"
    >
      <p>{{ t('panel.languages.removeText', { name: removing?.name ?? '' }) }}</p>
      <p>{{ t('panel.languages.removeOnSave') }}</p>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
.languages {
  &__body {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: var(--space-m);
    padding-bottom: var(--space-xl);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__item {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-height: 3rem;
    padding: 0 var(--space-s) 0 var(--space-m);
    background: var(--color-surface-raised);
    border-radius: var(--radius-l);

    & + & {
      border-top: 1px solid var(--color-border);
      border-top-left-radius: 0;
      border-top-right-radius: 0;
    }

    &:has(+ &) {
      border-bottom-right-radius: 0;
      border-bottom-left-radius: 0;
    }

    &:has(.drag-handle) {
      padding-left: var(--space-2xs);
    }

    &--picked,
    &.reorder-dragging {
      box-shadow:
        inset 0 0 0 1px var(--color-accent),
        var(--shadow-overlay);
    }

    // Set by SortableJS on the place the dragged language would land.
    &.reorder-ghost {
      background: var(--color-accent-soft);
      opacity: 0.6;
    }
  }

  &__code {
    min-width: 3.5rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__name {
    flex: 1;
    min-width: 0;
  }

  input.languages__name,
  &__select {
    height: var(--control-height);
    padding: 0 var(--space-xs);
    font: inherit;
    color: inherit;
    background: transparent;
    border: 1px solid transparent;
    border-radius: var(--radius);

    &:hover {
      border-color: var(--color-border-strong);
    }

    &:focus {
      border-color: var(--color-accent);
      outline: none;
      box-shadow: var(--focus-ring);
    }
  }

  &__select {
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__warning {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-warning);
  }

  &__status {
    padding: 0.0625rem var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 500;
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 999px;

    &--primary {
      color: var(--color-accent);
      background: var(--color-accent-soft);
    }
  }

  &__actions {
    display: flex;
    margin-left: auto;
  }

  &__add {
    max-width: var(--form-width);
  }
}
</style>
