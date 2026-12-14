<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import AppDialog from '../../shared/components/AppDialog.vue'
import { downloadUrl, type Package } from './packages'

/**
 * How to install a new server from a package that carries Croon, with the
 * two files it takes: the package and the single-file installer, which go
 * together into an empty folder. Opens once such a package is made, and
 * from its row in the list.
 */
defineProps<{
  item: Package
  /** Where the single-file installer is downloaded. */
  installer: string
}>()

const open = defineModel<boolean>('open', { required: true })
const { t } = useI18n()
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="t('panel.packages.install.title')"
    :description="t('panel.packages.install.lead', { version: item.release })"
  >
    <div class="install-package">
      <ol class="install-package__steps">
        <li>{{ t('panel.packages.install.upload') }}</li>
        <li>{{ t('panel.packages.install.open') }}</li>
        <li>{{ t('panel.packages.install.password') }}</li>
      </ol>
      <footer class="install-package__actions">
        <a
          class="install-package__download install-package__download--secondary"
          :href="installer"
          download="install.php"
          >{{ t('panel.packages.install.installer') }}</a
        >
        <a
          class="install-package__download install-package__download--primary"
          :href="downloadUrl(item.file)"
          :download="item.file"
          >{{ t('panel.packages.install.package') }}</a
        >
      </footer>
    </div>
  </AppDialog>
</template>

<style lang="scss" scoped>
.install-package {
  display: grid;
  gap: var(--space-m);

  &__steps {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding-left: 1.25rem;
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    justify-content: flex-end;
  }

  // Links that download, drawn as the panel's buttons.
  &__download {
    display: inline-flex;
    align-items: center;
    height: var(--control-height);
    padding: 0 var(--space-s);
    font-size: var(--text-s);
    font-weight: 500;
    line-height: 1;
    text-decoration: none;
    border: 1px solid transparent;
    border-radius: var(--radius);
    transition: background-color 0.12s;

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }

    &--primary {
      color: var(--color-on-accent);
      background: var(--color-accent);

      &:hover {
        background: var(--color-accent-hover);
      }
    }

    &--secondary {
      color: var(--color-text);
      background: var(--color-surface-raised);
      border-color: var(--color-border-strong);

      &:hover {
        background: var(--color-hover);
      }
    }
  }
}
</style>
