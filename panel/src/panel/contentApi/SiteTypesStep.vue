<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import CodeBlock from './CodeBlock.vue'

/**
 * The TypeScript types of this project's Content API, as one file to
 * copy into the site. The server writes it from the schema it runs on
 * (`schema.types`), so it is read each time the guide opens.
 */
const { t } = useI18n()

const file = ref<{ fileName: string; typescript: string } | null>(null)
const failed = ref(false)

onMounted(async () => {
  try {
    file.value = await operation<{ fileName: string; typescript: string }>('schema.types')
  } catch {
    failed.value = true
  }
})
</script>

<template>
  <div class="site-types" :aria-busy="!file && !failed">
    <p v-if="failed" class="site-types__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <section v-else-if="file" class="site-types__file" :aria-label="file.fileName">
      <h3 class="site-types__path">{{ file.fileName }}</h3>
      <CodeBlock
        class="site-types__code"
        :code="file.typescript"
        :label="file.fileName"
        language="typescript"
      />
    </section>
  </div>
</template>

<style lang="scss" scoped>
.site-types {
  min-width: 0;

  &__file {
    display: grid;
    gap: var(--space-2xs);
    min-width: 0;
  }

  &__path {
    margin: 0;
    font-family: var(--font-mono);
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__error {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-danger);
  }

  // The file is long: it scrolls inside its block rather than filling the page.
  &__code :deep(.code-block__frame) {
    max-height: 22rem;
  }
}
</style>
