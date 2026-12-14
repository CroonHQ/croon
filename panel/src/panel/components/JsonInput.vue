<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatJson, parseJsonText } from '../editors/values'

/**
 * JSON in a monospace text area. Text that is not valid JSON shows an error
 * here, is not sent, and is reported (`unreadable`), so the record editor
 * refuses to save until the text is fixed.
 */
const emit = defineEmits<{ unreadable: [code: string | null] }>()

defineProps<{
  id: string
  placeholder?: string
  describedBy?: string
  invalid?: boolean
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()

const text = ref(formatJson(model.value))
const broken = ref(false)
/** The value this input sent last, so its own changes do not reformat the text. */
let sent: unknown = model.value

watch(broken, (value) => emit('unreadable', value ? 'invalid_json' : null))

watch(model, (value) => {
  if (value === sent) return

  sent = value
  text.value = formatJson(value)
  broken.value = false
})

function setText(event: Event): void {
  text.value = (event.target as HTMLTextAreaElement).value
  const parsed = parseJsonText(text.value)
  broken.value = parsed.kind === 'invalid'

  if (parsed.kind !== 'invalid') {
    sent = parsed.kind === 'value' ? parsed.value : null
    model.value = sent
  }
}
</script>

<template>
  <div class="json-input">
    <textarea
      :id="id"
      class="json-input__code"
      :value="text"
      :placeholder="placeholder"
      :aria-describedby="
        [describedBy, broken ? `${id}-json` : undefined].filter(Boolean).join(' ') || undefined
      "
      :aria-invalid="invalid || broken"
      rows="8"
      spellcheck="false"
      autocomplete="off"
      @input="setText"
    />
    <p v-if="broken" :id="`${id}-json`" class="json-input__error" role="alert">
      {{ t('panel.json.invalid') }}
    </p>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.json-input {
  display: grid;
  gap: 0.375rem;

  &__code {
    @include text-control($multiline: true);

    min-height: 9rem;
    font-family: var(--font-mono);
    font-size: var(--text-s);
    tab-size: 2;
    resize: vertical;
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}
</style>
