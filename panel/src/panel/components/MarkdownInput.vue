<script setup lang="ts">
import { useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { useRovingFocus } from '../../shared/rovingFocus'
import { isApplePlatform } from '../../shared/shortcuts'
import { formatMarkdown } from '../editors/markdown'
import { textChange } from '../editors/textChange'
import { TOOLBAR_ICONS } from '../editors/toolbarIcons'
import type { ToolbarOption } from '../schema/types'

/**
 * A text area for Markdown with a toolbar of the field's formatting
 * options, which insert Markdown syntax around the selection (⌘B and ⌘I, or
 * Ctrl, for bold and italic when the field offers them). Insertions go
 * through the browser's editing commands, so ⌘Z undoes them. The text is
 * stored as written.
 */
const props = defineProps<{
  id: string
  /** The name of what is edited, which names its toolbar. */
  label: string
  toolbar: readonly ToolbarOption[]
  placeholder?: string
  describedBy?: string
  invalid?: boolean
  maxlength?: number
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()
const roving = useRovingFocus('horizontal')
const textarea = useTemplateRef<HTMLTextAreaElement>('area')
const modifier = isApplePlatform() ? '⌘' : 'Ctrl+'
const SHORTCUTS: Partial<Record<ToolbarOption, string>> = { bold: 'b', italic: 'i' }

function setText(event: Event): void {
  const value = (event.target as HTMLTextAreaElement).value
  model.value = value === '' ? null : value
}

/**
 * Replaces only the part of the text that changes, as typing would, then
 * selects what the option leaves selected.
 */
function apply(option: ToolbarOption): void {
  const area = textarea.value

  if (!area) return

  const result = formatMarkdown(option, {
    text: area.value,
    start: area.selectionStart,
    end: area.selectionEnd,
  })
  const change = textChange(area.value, result.text)

  area.focus()
  area.setSelectionRange(change.start, change.end)

  const edited =
    change.text === ''
      ? document.execCommand('delete')
      : document.execCommand('insertText', false, change.text)

  // Browsers without editing commands in text areas still get the change, without undo.
  if (!edited || area.value !== result.text) {
    area.setRangeText(change.text, change.start, change.end)
    model.value = area.value === '' ? null : area.value
  }

  area.setSelectionRange(result.start, result.end)
}

function onKeydown(event: KeyboardEvent): void {
  if (!(event.metaKey || event.ctrlKey) || event.altKey || event.shiftKey) return

  const option = props.toolbar.find((item) => SHORTCUTS[item] === event.key.toLowerCase())

  if (option) {
    event.preventDefault()
    apply(option)
  }
}

function buttonLabel(option: ToolbarOption): string {
  const shortcut = SHORTCUTS[option]
  const name = t(`panel.toolbar.${option}`)

  return shortcut ? `${name} (${modifier}${shortcut.toUpperCase()})` : name
}
</script>

<template>
  <div class="markdown-input">
    <div
      v-if="toolbar.length > 0"
      class="markdown-input__toolbar"
      role="toolbar"
      :aria-label="t('panel.toolbar.label', { field: label })"
      :aria-controls="id"
      @keydown="roving.onKeydown"
    >
      <AppTooltip v-for="(option, index) in toolbar" :key="option" :text="buttonLabel(option)">
        <button
          type="button"
          class="markdown-input__button"
          data-roving
          :tabindex="roving.tabindex(index)"
          :aria-label="buttonLabel(option)"
          @focus="roving.focused(index)"
          @click="apply(option)"
        >
          <AppIcon :icon="TOOLBAR_ICONS[option]" :size="15" />
        </button>
      </AppTooltip>
    </div>
    <textarea
      :id="id"
      ref="area"
      class="markdown-input__area"
      :class="{ 'markdown-input__area--joined': toolbar.length > 0 }"
      :value="typeof model === 'string' ? model : ''"
      :placeholder="placeholder"
      :aria-describedby="describedBy"
      :aria-invalid="invalid"
      :maxlength="maxlength"
      rows="8"
      spellcheck="true"
      @input="setText"
      @keydown="onKeydown"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.markdown-input {
  display: grid;
  // The editor's width is its field's: a long line wraps instead of widening it.
  grid-template-columns: minmax(0, 1fr);

  &__toolbar {
    @include toolbar;
  }

  &__button {
    @include toolbar-button;
  }

  &__area {
    @include text-control($multiline: true);

    min-height: 9rem;
    resize: vertical;

    &--joined {
      border-top-left-radius: 0;
      border-top-right-radius: 0;
    }
  }
}
</style>
