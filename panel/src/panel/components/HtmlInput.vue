<script setup lang="ts">
import CodeBlock from '@tiptap/extension-code-block'
import Link from '@tiptap/extension-link'
import StarterKit from '@tiptap/starter-kit'
import { EditorContent, useEditor, type Editor } from '@tiptap/vue-3'
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { useRovingFocus } from '../../shared/rovingFocus'
import { isApplePlatform } from '../../shared/shortcuts'
import { isAllowedHref, starterKitOptions } from '../editors/richText'
import { TOOLBAR_ICONS } from '../editors/toolbarIcons'
import type { ToolbarOption } from '../schema/types'

/**
 * A WYSIWYG editor (Tiptap) for HTML long texts. Only the field's toolbar
 * options are enabled, so it never makes markup the server would strip.
 * It emits the document as HTML, and `null` while it is empty. Links are
 * added in a small form that accepts http, https, mailto, and same-site
 * addresses. The toolbar is one stop for Tab; arrow keys move along it.
 */
const props = defineProps<{
  id: string
  /** The field's name, which names its toolbar. */
  label: string
  toolbar: readonly ToolbarOption[]
  describedBy?: string
  invalid?: boolean
  /** Shown but not changed, for a value the person may only read. */
  readonly?: boolean
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()
const roving = useRovingFocus('horizontal')
const modifier = isApplePlatform() ? '⌘' : 'Ctrl+'
const SHORTCUTS: Partial<Record<ToolbarOption, string>> = { bold: 'B', italic: 'I' }

/**
 * Code blocks without a language: the server keeps no attributes on them,
 * so the editor never makes one it would lose.
 */
const PlainCodeBlock = CodeBlock.extend({ addAttributes: () => ({}) })

/** What the editor last emitted, so echoes of its own value are not loaded back. */
let emitted: string | null = typeof model.value === 'string' ? model.value : null

const linking = ref(false)
const href = ref('')
const hrefInvalid = ref(false)
const hrefInput = ref<HTMLInputElement | null>(null)
/** Bumped on every change of the selection or content, so pressed states follow. */
const revision = ref(0)

/** The editable document is the field's control: its label and hint name it. */
function documentAttributes(): Record<string, string> {
  return {
    id: props.id,
    class: 'html-input__document',
    role: 'textbox',
    'aria-multiline': 'true',
    'aria-labelledby': `${props.id}-label`,
    ...(props.describedBy ? { 'aria-describedby': props.describedBy } : {}),
    ...(props.invalid ? { 'aria-invalid': 'true' } : {}),
    ...(props.readonly ? { 'aria-readonly': 'true' } : {}),
  }
}

const editor = useEditor({
  content: emitted ?? '',
  editable: !props.readonly,
  extensions: [
    StarterKit.configure(starterKitOptions(props.toolbar)),
    ...(props.toolbar.includes('code') ? [PlainCodeBlock] : []),
    ...(props.toolbar.includes('link')
      ? [
          Link.configure({
            openOnClick: false,
            autolink: false,
            linkOnPaste: false,
            HTMLAttributes: { rel: 'noopener noreferrer', target: null },
            isAllowedUri: (url) => isAllowedHref(url),
          }),
        ]
      : []),
  ],
  editorProps: { attributes: documentAttributes },
  onUpdate: ({ editor: current }) => {
    emitted = current.isEmpty ? null : current.getHTML()
    model.value = emitted
  },
  onTransaction: () => {
    revision.value += 1
  },
})

watch(model, (value) => {
  const html = typeof value === 'string' ? value : null

  if (html !== emitted && editor.value) {
    emitted = html
    editor.value.commands.setContent(html ?? '', { emitUpdate: false })
  }
})

// The document's attributes follow the field's error, hint, and whether it may change.
watch(
  () => [props.invalid, props.describedBy, props.readonly],
  () => {
    editor.value?.setEditable(!props.readonly, false)
    editor.value?.setOptions({ editorProps: { attributes: documentAttributes } })
  },
)

onBeforeUnmount(() => editor.value?.destroy())

/** Whether an option is on at the selection; `revision` keeps it current. */
function isActive(current: Editor, option: ToolbarOption): boolean {
  void revision.value

  switch (option) {
    case 'strikethrough':
      return current.isActive('strike')
    case 'heading2':
    case 'heading3':
    case 'heading4':
      return current.isActive('heading', { level: Number(option.slice(-1)) })
    case 'numberedList':
      return current.isActive('orderedList')
    case 'code':
      return current.isActive('code') || current.isActive('codeBlock')
    case 'horizontalRule':
      return false
    default:
      return current.isActive(option)
  }
}

function apply(option: ToolbarOption): void {
  const chain = editor.value?.chain().focus()

  if (!chain) return

  switch (option) {
    case 'bold':
      chain.toggleBold().run()
      break
    case 'italic':
      chain.toggleItalic().run()
      break
    case 'strikethrough':
      chain.toggleStrike().run()
      break
    case 'code':
      chain.toggleCode().run()
      break
    case 'heading2':
    case 'heading3':
    case 'heading4':
      chain.toggleHeading({ level: Number(option.slice(-1)) as 2 | 3 | 4 }).run()
      break
    case 'bulletList':
      chain.toggleBulletList().run()
      break
    case 'numberedList':
      chain.toggleOrderedList().run()
      break
    case 'blockquote':
      chain.toggleBlockquote().run()
      break
    case 'horizontalRule':
      chain.setHorizontalRule().run()
      break
    case 'link':
      void openLink()
      break
  }
}

async function openLink(): Promise<void> {
  href.value = String(editor.value?.getAttributes('link').href ?? '')
  hrefInvalid.value = false
  linking.value = true
  await nextTick()
  hrefInput.value?.focus()
}

function saveLink(): void {
  const value = href.value.trim()

  if (value === '') {
    removeLink()

    return
  }

  if (!isAllowedHref(value)) {
    hrefInvalid.value = true

    return
  }

  editor.value?.chain().extendMarkRange('link').setLink({ href: value }).run()
  void closeLink()
}

function removeLink(): void {
  editor.value?.chain().extendMarkRange('link').unsetLink().run()
  void closeLink()
}

/** Closes the link form and returns to the text, once the form (which held focus) is gone. */
async function closeLink(): Promise<void> {
  linking.value = false
  await nextTick()
  // The view itself, at once: the focus command waits a frame, and keys typed meanwhile would be lost.
  editor.value?.view.focus()
}

function buttonLabel(option: ToolbarOption): string {
  const shortcut = SHORTCUTS[option]
  const name = t(`panel.toolbar.${option}`)

  return shortcut ? `${name} (${modifier}${shortcut})` : name
}
</script>

<template>
  <div class="html-input" :class="{ 'html-input--invalid': invalid }">
    <div
      v-if="editor && toolbar.length > 0"
      class="html-input__toolbar"
      role="toolbar"
      :aria-label="t('panel.toolbar.label', { field: label })"
      :aria-controls="id"
      @keydown="roving.onKeydown"
    >
      <AppTooltip v-for="(option, index) in toolbar" :key="option" :text="buttonLabel(option)">
        <button
          type="button"
          class="html-input__button"
          data-roving
          :tabindex="roving.tabindex(index)"
          :aria-label="buttonLabel(option)"
          :aria-pressed="
            option === 'horizontalRule' || option === 'link' ? undefined : isActive(editor, option)
          "
          :aria-expanded="option === 'link' ? linking : undefined"
          :aria-controls="option === 'link' ? `${id}-link` : undefined"
          @mousedown.prevent
          @focus="roving.focused(index)"
          @click="apply(option)"
        >
          <AppIcon :icon="TOOLBAR_ICONS[option]" :size="15" />
        </button>
      </AppTooltip>
    </div>
    <form
      v-if="linking"
      :id="`${id}-link`"
      class="html-input__link"
      novalidate
      @submit.prevent="saveLink"
      @keydown.esc.stop.prevent="closeLink"
    >
      <input
        :id="`${id}-href`"
        ref="hrefInput"
        v-model="href"
        class="html-input__href"
        type="url"
        inputmode="url"
        :aria-label="t('panel.toolbar.linkAddress')"
        :aria-invalid="hrefInvalid"
        :aria-describedby="hrefInvalid ? `${id}-href-error` : undefined"
        autocomplete="off"
        @input="hrefInvalid = false"
      />
      <AppButton type="submit">{{ t('panel.toolbar.applyLink') }}</AppButton>
      <AppButton variant="secondary" @click="removeLink">{{
        t('panel.toolbar.removeLink')
      }}</AppButton>
      <p v-if="hrefInvalid" :id="`${id}-href-error`" class="html-input__error" role="alert">
        {{ t('panel.toolbar.invalidLink') }}
      </p>
    </form>
    <EditorContent :editor="editor" class="html-input__content" />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.html-input {
  display: grid;
  // The editor's width is its field's: a long line wraps instead of widening it.
  grid-template-columns: minmax(0, 1fr);

  &__toolbar {
    @include toolbar;
  }

  &__button {
    @include toolbar-button;
  }

  &__link {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
    padding: var(--space-xs);
    background: var(--color-surface);
    border: 1px solid var(--color-border-strong);
    border-bottom: 0;
  }

  &__href {
    @include text-control;

    flex: 1 1 12rem;
    width: auto;
  }

  &__error {
    flex-basis: 100%;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__content {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
  }

  :deep(.html-input__document) {
    @include text-control($multiline: true);

    min-height: 9rem;
    overflow-wrap: anywhere;

    > :first-child {
      margin-top: 0;
    }

    > :last-child {
      margin-bottom: 0;
    }

    p,
    ul,
    ol,
    blockquote,
    pre {
      margin: 0 0 0.75em;
    }

    h2,
    h3,
    h4 {
      margin: 1em 0 0.5em;
      line-height: 1.3;
    }

    h2 {
      font-size: var(--text-xl);
    }

    h3 {
      font-size: var(--text-l);
    }

    h4 {
      font-size: var(--text-m);
    }

    blockquote {
      padding-left: var(--space-s);
      color: var(--color-muted);
      border-left: 3px solid var(--color-border-strong);
    }

    pre {
      padding: var(--space-xs) var(--space-s);
      background: var(--color-surface);
      border-radius: var(--radius);
    }

    a {
      color: var(--color-accent);
    }

    hr {
      margin: 1em 0;
      border: 0;
      border-top: 1px solid var(--color-border-strong);
    }
  }

  &__toolbar ~ &__content :deep(.html-input__document),
  &__link ~ &__content :deep(.html-input__document) {
    border-top-left-radius: 0;
    border-top-right-radius: 0;
  }

  &--invalid :deep(.html-input__document) {
    border-color: var(--color-danger);
  }
}
</style>
