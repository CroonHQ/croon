<script setup lang="ts">
import { Check, Copy } from '@lucide/vue'
import { computed, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import type { CodeLanguage } from './codeLanguage'
import type { CodeLine } from './highlight'

/**
 * Code shown as it is, with a button that copies it. Like the one-time
 * links, a browser without clipboard access (plain HTTP) gets the code
 * selected instead, with a hint to copy it by hand. Code in a known
 * language is highlighted once the highlighter loads, and code of more
 * than one line has its lines numbered beside it, out of the selection.
 */
const props = defineProps<{
  code: string
  /** Names the code for screen readers, such as the example it belongs to. */
  label: string
  /** The language to highlight it in; without one it shows as plain text. */
  language?: CodeLanguage | null
}>()

const { t } = useI18n()
// How long "Copied" stays on the button before it offers to copy again.
const COPIED_RESET_DELAY = 3000

const copied = ref(false)
let copiedTimer: ReturnType<typeof setTimeout> | undefined
const copyFailed = ref(false)
const block = useTemplateRef('block')
const lines = ref<CodeLine[] | null>(null)
const lineCount = computed(() => props.code.split('\n').length)

/** The highlighter once loaded, so later code is highlighted at once, without plain text first. */
let highlighter: typeof import('./highlight') | undefined

/**
 * Highlights the code, unless other code or another language was asked
 * for while the highlighter loaded. If it cannot load, the code stays plain.
 */
watch(
  () => [props.code, props.language] as const,
  async ([code, language]) => {
    if (!language) {
      lines.value = null
      return
    }

    if (!highlighter) {
      lines.value = null

      try {
        highlighter = await import('./highlight')
      } catch {
        return
      }

      if (code !== props.code || language !== props.language) return
    }

    lines.value = highlighter.highlight(code, language)
  },
  { immediate: true },
)

// Other code is not copied yet.
watch(
  () => props.code,
  () => {
    copied.value = false
    copyFailed.value = false
  },
)

async function copy(): Promise<void> {
  try {
    // The Clipboard API exists only on HTTPS; plain HTTP falls back to manual copy.
    if (!('clipboard' in navigator)) throw new Error('Clipboard unavailable')
    await navigator.clipboard.writeText(props.code)
    copied.value = true
    clearTimeout(copiedTimer)
    copiedTimer = setTimeout(() => (copied.value = false), COPIED_RESET_DELAY)
  } catch {
    copyFailed.value = true

    if (block.value) window.getSelection()?.selectAllChildren(block.value)
  }
}

onBeforeUnmount(() => clearTimeout(copiedTimer))
</script>

<template>
  <div class="code-block">
    <div class="code-block__frame">
      <ol v-if="lineCount > 1" class="code-block__numbers" aria-hidden="true">
        <li v-for="number in lineCount" :key="number">{{ number }}</li>
      </ol>
      <pre
        ref="block"
        class="code-block__code"
        tabindex="0"
        :aria-label="label"
      ><code v-if="lines"><template v-for="(line, index) in lines" :key="index"><span v-for="(token, position) in line" :key="position" :class="token.kind && `code-block__token--${token.kind}`">{{ token.text }}</span><template v-if="index < lines.length - 1">{{ '\n' }}</template></template></code><code v-else>{{ code }}</code></pre>
    </div>
    <AppButton
      class="code-block__copy"
      variant="secondary"
      :aria-label="t('panel.apiExamples.copyLabel', { name: label })"
      @click="copy"
    >
      <AppIcon :icon="copied ? Check : Copy" />
      {{ copied ? t('panel.apiExamples.copied') : t('panel.apiExamples.copy') }}
    </AppButton>
    <p v-if="copyFailed" class="code-block__hint" role="status">
      {{ t('panel.apiExamples.copyManually') }}
    </p>
    <span class="visually-hidden" role="status">{{
      copied ? t('panel.apiExamples.copied') : ''
    }}</span>
  </div>
</template>

<style lang="scss" scoped>
.code-block {
  position: relative;
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  container-type: inline-size;

  // Scrolls as a whole when a caller caps its height, so the numbers stay beside their lines.
  &__frame {
    display: flex;
    align-items: flex-start;
    min-width: 0;
    overflow-y: auto;
    font-family: var(--font-mono);
    font-size: var(--text-s);
    line-height: 1.6;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);

    // In a narrow column, Copy has a strip of its own instead of covering the first line.
    @container (width < 32rem) {
      padding-top: calc(var(--control-height) + var(--space-xs));
    }
  }

  &__numbers {
    flex: none;
    margin: 0;
    padding: var(--space-s) 0 var(--space-s) var(--space-m);
    color: var(--color-muted);
    text-align: right;
    list-style: none;
    user-select: none;
  }

  &__code {
    flex: 1;
    min-width: 0;
    margin: 0;
    padding: var(--space-s) var(--space-m);
    padding-right: 7rem;
    overflow-x: auto;
    font: inherit;

    @container (width < 32rem) {
      padding-right: var(--space-m);
    }
  }

  // CodeMirror's colours for each kind of piece, light or dark with the theme.
  &__token {
    &--keyword {
      color: var(--color-code-keyword);
    }

    &--atom {
      color: var(--color-code-atom);
    }

    &--number {
      color: var(--color-code-number);
    }

    &--string {
      color: var(--color-code-string);
    }

    &--regexp {
      color: var(--color-code-regexp);
    }

    &--comment {
      color: var(--color-code-comment);
    }

    &--variable {
      color: var(--color-code-variable);
    }

    &--definition {
      color: var(--color-code-definition);
    }

    &--function {
      color: var(--color-code-function);
    }

    &--property {
      color: var(--color-code-property);
    }

    &--type {
      color: var(--color-code-type);
    }

    &--tag {
      color: var(--color-code-tag);
    }

    &--attribute {
      color: var(--color-code-attribute);
    }
  }

  &__copy {
    position: absolute;
    top: var(--space-xs);
    right: var(--space-xs);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }
}
</style>
