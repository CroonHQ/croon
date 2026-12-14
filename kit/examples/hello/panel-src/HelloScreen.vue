<script setup lang="ts">
import {
  AppButton,
  AppNotice,
  PageColumn,
  PageHeader,
  operation,
  providePageTitle,
  useDateFormat,
} from '@croon/panel'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * The Hello screen: a button that runs the extension's operation,
 * `hello.say`, and the answer, built only from the panel's own pieces, so
 * it looks like the rest of Croon without a line of styles.
 */

/** What `hello.say` answers. */
interface Greeting {
  name: string
  answeredAt: string
}

const { t } = useI18n()
const { dateTime } = useDateFormat()
const greeting = ref<Greeting | null>(null)
const failed = ref(false)
const busy = ref(false)

providePageTitle(() => t('hello.title'))

async function sayHello(): Promise<void> {
  busy.value = true
  failed.value = false

  try {
    greeting.value = await operation<Greeting>('hello.say')
  } catch {
    greeting.value = null
    failed.value = true
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <PageColumn>
    <PageHeader :title="t('hello.title')" :description="t('hello.description')">
      <template #actions>
        <AppButton :busy="busy" @click="sayHello">{{ t('hello.say') }}</AppButton>
      </template>
    </PageHeader>

    <AppNotice v-if="greeting" tone="success" role="status">
      {{ t('hello.answer', { name: greeting.name, time: dateTime(greeting.answeredAt) }) }}
    </AppNotice>
    <AppNotice v-else-if="failed" tone="danger" role="alert">{{ t('hello.failed') }}</AppNotice>
  </PageColumn>
</template>
