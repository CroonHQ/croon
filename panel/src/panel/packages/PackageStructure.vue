<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppNotice from '../../shared/components/AppNotice.vue'
import { describeChange } from '../schema/schemaChanges'
import { structureChanges, type ModelChange, type PackagePreview } from './packages'
import SchemaFileList from './SchemaFileList.vue'

/**
 * What a package's structure and settings would change here, in the words
 * of the project rather than of its files: the models it deletes come
 * first, with the records that go with them and a warning, since a
 * structure replaces the one here instead of merging with it; then those
 * it changes and adds, the languages and the menu, and the settings. When
 * the structure could not be applied here, the warning says that instead:
 * importing it would leave every change waiting. The files behind it stay
 * folded.
 */
const props = defineProps<{
  project: NonNullable<PackagePreview['project']>
}>()

const { t, locale } = useI18n()

const structure = computed(() => structureChanges(props.project))
const models = computed(() =>
  (['removed', 'changed', 'added'] as const)
    .map((kind) => ({
      kind,
      items: structure.value[kind].map((model) => ({
        id: model.id,
        label: model.label,
        notes: modelNotes(kind, model),
      })),
    }))
    .filter((group) => group.items.length > 0),
)
const others = computed(() =>
  structure.value.other.flatMap((change) =>
    describeChange(change, t, joinList).map((line) => line.text),
  ),
)
/** The settings the import changes: none for someone who is not an admin. */
const settings = computed(() =>
  props.project.settingsUnavailable === null
    ? props.project.settings.map((name) => t(`panel.packages.structure.settingNames.${name}`))
    : [],
)
/**
 * Whether only models deleted with records keep it from being applied:
 * deleting them here first is a way out, which a conversion lacks.
 */
const blockedByRecords = computed(() => {
  const uncovered = props.project.changes.filter(
    (change) => change.needsMigration && !change.covered,
  )

  return uncovered.length > 0 && uncovered.every((change) => change.kind === 'model.removed')
})
/** Whether nothing at all would change, whatever the files hold. */
const same = computed(
  () =>
    props.project.valid &&
    props.project.changes.length === 0 &&
    settings.value.length === 0 &&
    props.project.settingsUnavailable === null &&
    Object.values(props.project.files).every((paths) => paths.length === 0),
)
/** When each thing happens: the settings on import, the structure once it is applied. */
const timing = computed(() => {
  const structureWaits = props.project.changes.length > 0 && !props.project.blocked

  if (settings.value.length > 0) return structureWaits ? 'both' : 'settings'

  return structureWaits ? 'structure' : null
})

function joinList(items: string[]): string {
  return new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(items)
}

/**
 * What is said beside a model: the records that go with one deleted, how
 * many changes one gets and the fields it loses, and what a migration
 * must decide.
 */
function modelNotes(kind: 'removed' | 'changed' | 'added', model: ModelChange): string[] {
  return [
    model.kind === 'block' ? t('panel.packages.structure.block') : '',
    kind === 'removed' && model.records !== null
      ? t(
          model.kind === 'form'
            ? 'panel.packages.structure.submissions'
            : 'panel.packages.parts.records',
          model.records,
        )
      : '',
    kind === 'changed' ? t('panel.packages.structure.changes', model.changes) : '',
    model.removedFields.length > 0
      ? t('panel.packages.structure.removesFields', { fields: joinList(model.removedFields) })
      : '',
    model.blocked ? t('panel.schemaChanges.needsMigration') : '',
  ].filter((note) => note !== '')
}
</script>

<template>
  <div class="package-structure">
    <AppNotice v-if="project.blocked" tone="danger" :icon="TriangleAlert">
      {{ t(`panel.packages.structure.${blockedByRecords ? 'blockedByRecords' : 'blocked'}`) }}
    </AppNotice>
    <AppNotice v-else-if="structure.removed.length > 0" tone="danger" :icon="TriangleAlert">
      {{ t('panel.packages.structure.removes', structure.removed.length) }}
    </AppNotice>

    <dl v-if="project.changes.length > 0 || settings.length > 0" class="package-structure__rows">
      <div v-for="group in models" :key="group.kind" class="package-structure__row">
        <dt
          class="package-structure__kind"
          :class="{ 'package-structure__kind--removed': group.kind === 'removed' }"
        >
          {{ t(`panel.packages.structure.${group.kind}`) }}
        </dt>
        <dd>
          <ul class="package-structure__items">
            <li v-for="item in group.items" :key="item.id" class="package-structure__item">
              {{ item.label }}
              <small v-if="item.notes.length > 0" class="package-structure__note">{{
                item.notes.join(' · ')
              }}</small>
            </li>
          </ul>
        </dd>
      </div>
      <div v-if="others.length > 0" class="package-structure__row">
        <dt class="package-structure__kind">{{ t('panel.packages.structure.other') }}</dt>
        <dd>
          <ul class="package-structure__lines">
            <li v-for="line in others" :key="line">{{ line }}</li>
          </ul>
        </dd>
      </div>
      <div v-if="settings.length > 0" class="package-structure__row">
        <dt class="package-structure__kind">{{ t('panel.packages.structure.settings') }}</dt>
        <dd>
          <ul class="package-structure__items">
            <li v-for="name in settings" :key="name" class="package-structure__item">
              {{ name }}
            </li>
          </ul>
        </dd>
      </div>
    </dl>

    <p v-if="same" class="package-structure__hint">{{ t('panel.packages.structure.same') }}</p>
    <p v-else-if="project.valid && project.changes.length === 0" class="package-structure__hint">
      {{ t('panel.packages.structure.sameModels') }}
    </p>
    <p v-if="timing" class="package-structure__hint">
      {{ t(`panel.packages.structure.timing.${timing}`) }}
    </p>
    <SchemaFileList :files="project.files" />
  </div>
</template>

<style scoped lang="scss">
.package-structure {
  display: grid;
  gap: var(--space-s);
  // The rows stack by the room they have, not by the screen's.
  container-type: inline-size;

  &__rows {
    margin: 0;
    font-size: var(--text-s);
    border-top: 1px solid var(--color-border);
  }

  &__row {
    display: grid;
    grid-template-columns: 8.5rem minmax(0, 1fr);
    gap: var(--space-2xs) var(--space-s);
    align-items: baseline;
    padding: var(--space-s) 0;
    border-bottom: 1px solid var(--color-border);

    @container (width < 28rem) {
      grid-template-columns: minmax(0, 1fr);
    }
  }

  &__kind {
    font-weight: 600;

    &--removed {
      color: var(--color-danger);
    }
  }

  dd {
    margin: 0;
  }

  ul {
    padding: 0;
    margin: 0;
    list-style: none;
  }

  &__items {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs);
  }

  &__item {
    padding: 0.125rem var(--space-xs);
    overflow-wrap: anywhere;
    background: var(--color-surface);
    border-radius: var(--radius-s);
  }

  &__note {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__lines {
    display: grid;
    gap: var(--space-2xs);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }
}
</style>
