<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * Where a record stands: draft, published, or published with newer changes.
 * `short` uses the brief wording that fits a table column. `unsaved` adds
 * that the form holds changes not saved yet, and its dot takes the accent
 * colour. A record of a model that publishes on save (`publishOnSave`) and
 * was never published reads "Not published yet" rather than "Draft"; its
 * other states read as any record's, so what is live is never misreported.
 * `newDraft` names a never-published record "New", where records are
 * listed as new or changed (Pending changes), which also tell apart those
 * taken off the site (`unpublished`). `split` shows unsaved changes as a
 * second pill under the first, for narrow places such as the record's side
 * panel, where both on one pill would not fit.
 */
const props = withDefaults(
  defineProps<{
    status: 'draft' | 'unpublished' | 'published' | 'changed'
    short?: boolean
    unsaved?: boolean
    publishOnSave?: boolean
    newDraft?: boolean
    split?: boolean
  }>(),
  { short: false, unsaved: false, publishOnSave: false, newDraft: false, split: false },
)

const { t } = useI18n()

const label = computed(() => {
  if (props.newDraft && props.status === 'draft') return t('panel.status.new')
  if (props.publishOnSave && props.status === 'draft') return t('panel.status.notPublished')
  if (props.short && props.status === 'changed') return t('panel.status.changedShort')

  return t(`panel.status.${props.status}`)
})
</script>

<template>
  <span v-if="split && unsaved" class="status-badge-stack">
    <span class="status-badge" :class="`status-badge--${status}`">{{ label }}</span>
    <span class="status-badge status-badge--unsaved">{{ t('panel.status.unsaved') }}</span>
  </span>
  <span
    v-else
    class="status-badge"
    :class="[`status-badge--${status}`, { 'status-badge--unsaved': unsaved }]"
  >
    {{ unsaved ? t('panel.status.withUnsaved', { status: label }) : label }}
  </span>
</template>

<style lang="scss" scoped>
.status-badge-stack {
  display: inline-flex;
  flex-direction: column;
  gap: var(--space-2xs);
  align-items: flex-end;
}

.status-badge {
  display: inline-flex;
  gap: 0.375rem;
  align-items: center;
  padding: 0.0625rem var(--space-xs) 0.0625rem 0.375rem;
  font-size: var(--text-xs);
  font-weight: 500;
  white-space: nowrap;
  border-radius: 999px;

  &::before {
    width: 0.375rem;
    height: 0.375rem;
    background: currentcolor;
    border-radius: 50%;
    content: '';
  }

  &--draft,
  &--unpublished {
    color: var(--color-muted);
    background: var(--color-neutral-soft);
  }

  &--published {
    color: var(--color-success);
    background: var(--color-success-soft);

    &::before {
      background: var(--color-success-fill);
    }
  }

  &--changed {
    color: var(--color-warning);
    background: var(--color-warning-soft);

    &::before {
      background: var(--color-warning-fill);
    }
  }

  // Unsaved changes outrank where the record stands: the pill takes the accent.
  &--unsaved {
    color: var(--color-accent-text);
    background: var(--color-accent-soft);
  }
}
</style>
