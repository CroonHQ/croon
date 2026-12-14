<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { SchemaFiles } from './packages'

/**
 * The schema files a project import adds, changes, and removes: how many,
 * and folded under it their names, which matter to those who keep them in
 * a repository. Files that stay the same are not listed. Renders nothing
 * when none changes.
 */
const props = defineProps<{
  files: SchemaFiles
}>()

const { t } = useI18n()

const groups = computed(() =>
  (['added', 'changed', 'removed'] as const)
    .map((kind) => ({ kind, paths: props.files[kind] }))
    .filter((group) => group.paths.length > 0),
)
</script>

<template>
  <details v-if="groups.length > 0" class="schema-files">
    <summary class="schema-files__summary">
      {{
        t('panel.packages.files.summary', {
          added: files.added.length,
          changed: files.changed.length,
          removed: files.removed.length,
        })
      }}
    </summary>
    <dl class="schema-files__groups">
      <div v-for="group in groups" :key="group.kind">
        <dt class="schema-files__kind">{{ t(`panel.packages.files.${group.kind}`) }}</dt>
        <dd v-for="path in group.paths" :key="path" class="schema-files__path">
          <code>{{ path }}</code>
        </dd>
      </div>
    </dl>
  </details>
</template>

<style scoped lang="scss">
.schema-files {
  font-size: var(--text-hint);

  &__summary {
    color: var(--color-muted);
    cursor: pointer;
  }

  &__groups {
    display: grid;
    gap: var(--space-s);
    margin: var(--space-xs) 0 0;
  }

  &__kind {
    font-weight: 500;
    color: var(--color-muted);
  }

  &__path {
    margin: 0;
    overflow-wrap: anywhere;
  }
}
</style>
