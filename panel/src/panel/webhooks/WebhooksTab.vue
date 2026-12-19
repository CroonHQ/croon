<script setup lang="ts">
import {
  FileText,
  Pencil,
  Rocket,
  Plus,
  RefreshCw,
  RotateCcw,
  Send,
  Trash2,
  Webhook as WebhookIcon,
  X,
} from '@lucide/vue'
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  reactive,
  ref,
  useTemplateRef,
  watch,
} from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import TabIntro from '../components/TabIntro.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useDeployStatus } from '../deploys/useDeployStatus'
import { useFormErrors } from '../useFormErrors'
import {
  choosableModels,
  eventGroups,
  hostOf,
  isUnderWay,
  looksLikeBuildHook,
  modelsForEvents,
  webhookForm,
  webhookInput,
  type Delivery,
  type Webhook,
  type WebhookEvent,
  type WebhookForm,
} from './webhooks'

type RowAction = 'edit' | 'test' | 'delete'

/**
 * Settings › Integrations › Webhooks, for admins: the addresses
 * Croon calls when content is published, unpublished, or deleted (or
 * the structure changes), so a static site rebuilds, or when a record is
 * created, the one event a form's submissions call on (forms are listed
 * among the models only while Record created is chosen), and below them their
 * latest deliveries, to see whether a call went through, with a test call
 * and a redelivery. Send test moves to the deliveries. Secrets and header
 * values are never shown once saved, only whether they are set. A webhook
 * used as a build hook (an empty body), the old way to rebuild a site on
 * every change, gets a notice offering to move it to Deploys, which then
 * rebuild the site on every publish and know how its builds went; it is
 * never moved without that confirmation.
 */
const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const schema = useSchema()
const deployStatus = useDeployStatus()

const webhooks = ref<Webhook[]>([])
const events = ref<WebhookEvent[]>([])
const deliveries = ref<Delivery[]>([])
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const listError = ref('')
const header = useTemplateRef('header')
const deliveriesTitle = useTemplateRef('deliveriesTitle')

/** The webhook being edited, `'new'` for one being added, or null. */
const editing = ref<Webhook | 'new' | null>(null)
const form = reactive<WebhookForm>(webhookForm())
const formErrors = useFormErrors(
  (key) =>
    ['name', 'url', 'events', 'secret', 'headers', 'debounceSeconds'].includes(key) ||
    /^headers\.\d+\.(name|value)$/.test(key),
)
const saving = ref(false)
const dialogOpen = computed({
  get: () => editing.value !== null,
  set: (open) => {
    if (!open) editing.value = null
  },
})
const current = computed(() => (editing.value === 'new' ? undefined : (editing.value ?? undefined)))
/** Whether a new address would be saved while the header values of the old one are kept. */
const headersLeftBehind = computed(
  () => Boolean(current.value?.headers.length) && form.url.trim() !== '' && !form.replaceHeaders,
)

const confirmingDelete = ref<Webhook | null>(null)
const deleting = ref(false)
const deleteOpen = computed({
  get: () => confirmingDelete.value !== null,
  set: (open) => {
    if (!open) confirmingDelete.value = null
  },
})

const confirmingMove = ref<Webhook | null>(null)
const moving = ref(false)
const moveOpen = computed({
  get: () => confirmingMove.value !== null,
  set: (open) => {
    if (!open) confirmingMove.value = null
  },
})
const buildHooks = computed(() => webhooks.value.filter(looksLikeBuildHook))
const groupedEvents = computed(() => eventGroups(events.value))
/** The models the webhook may name with the events chosen: forms only with Record created. */
const models = computed(() =>
  choosableModels(form.events, schema.contentModels.value, schema.formModels.value),
)
const formIds = computed(() => schema.formModels.value.map((model) => model.id))

// Unticking Record created drops the forms it named: they have no other event.
watch(
  () => form.events,
  (chosen) => {
    form.models = modelsForEvents(form.models, chosen, formIds.value)
  },
  { deep: true },
)

const shownDelivery = ref<Delivery | null>(null)
const detailsOpen = computed({
  get: () => shownDelivery.value !== null,
  set: (open) => {
    if (!open) shownDelivery.value = null
  },
})
const refreshing = ref(false)
const working = ref<string | null>(null)
let pollTimer: ReturnType<typeof setTimeout> | undefined

const payloadOptions = computed(() => [
  { value: 'json' as const, label: t('panel.webhooks.payloadJson') },
  { value: 'empty' as const, label: t('panel.webhooks.payloadEmpty') },
])

const webhookNames = computed(
  () => new Map(webhooks.value.map((webhook) => [webhook.id, webhook.name])),
)

async function load(): Promise<void> {
  try {
    const [list, recent] = await Promise.all([
      operation<{ webhooks: Webhook[]; events: WebhookEvent[] }>('webhooks.list'),
      operation<{ deliveries: Delivery[] }>('webhooks.deliveries'),
      schema.schema.value === null ? schema.load() : undefined,
    ])
    webhooks.value = list.webhooks
    events.value = list.events
    deliveries.value = recent.deliveries
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function loadDeliveries(): Promise<void> {
  const recent = await operation<{ deliveries: Delivery[] }>('webhooks.deliveries')
  deliveries.value = recent.deliveries
}

async function refresh(): Promise<void> {
  refreshing.value = true
  listError.value = ''

  try {
    await loadDeliveries()
  } catch {
    listError.value = t('panel.errors.unexpected')
  } finally {
    refreshing.value = false
  }
}

/**
 * Reloads the deliveries every second while `id` is under way, a few
 * times: it is sent right after the request that queued it.
 */
function follow(id: string, remaining = 8): void {
  clearTimeout(pollTimer)
  pollTimer = setTimeout(async () => {
    try {
      await loadDeliveries()
    } catch {
      return
    }

    const delivery = deliveries.value.find((item) => item.id === id)

    if (delivery && isUnderWay(delivery) && remaining > 1) follow(id, remaining - 1)
  }, 1000)
}

function openForm(webhook: Webhook | 'new'): void {
  Object.assign(form, webhookForm(webhook === 'new' ? undefined : webhook))
  formErrors.clear()
  editing.value = webhook
}

function addHeader(): void {
  form.headers.push({ name: '', value: '' })
}

function replaceHeaders(): void {
  form.replaceHeaders = true
  form.headers = (current.value?.headers ?? []).map((name) => ({ name, value: '' }))

  if (form.headers.length === 0) addHeader()
}

async function save(): Promise<void> {
  saving.value = true
  formErrors.clear()

  try {
    const webhook = current.value
    await operation(webhook ? 'webhooks.update' : 'webhooks.create', webhookInput(form, webhook))
    toasts.show(
      t(webhook ? 'panel.webhooks.saved' : 'panel.webhooks.created', { name: form.name.trim() }),
    )
    editing.value = null
    await load()
  } catch (error) {
    formErrors.capture(error)
  } finally {
    saving.value = false
  }
}

async function sendTest(webhook: Webhook): Promise<void> {
  working.value = webhook.id
  listError.value = ''

  try {
    const result = await operation<{ delivery: Delivery }>('webhooks.test', { id: webhook.id })
    toasts.show(t('panel.webhooks.testQueued', { name: webhook.name }))
    await loadDeliveries()
    follow(result.delivery.id)
    // The test moves to where its delivery is followed.
    await nextTick()
    deliveriesTitle.value?.focus()
  } catch {
    listError.value = t('panel.errors.unexpected')
  } finally {
    working.value = null
  }
}

async function redeliver(delivery: Delivery): Promise<void> {
  working.value = delivery.id
  listError.value = ''

  try {
    const result = await operation<{ delivery: Delivery }>('webhooks.redeliver', {
      id: delivery.id,
    })
    toasts.show(t('panel.webhooks.redeliverQueued'))
    shownDelivery.value = null
    await loadDeliveries()
    follow(result.delivery.id)
  } catch (error) {
    listError.value =
      error instanceof ApiError && error.reason === 'not_finished'
        ? t('panel.reasons.not_finished')
        : t('panel.errors.unexpected')
  } finally {
    working.value = null
  }
}

async function remove(): Promise<void> {
  const webhook = confirmingDelete.value

  if (!webhook) return

  deleting.value = true
  listError.value = ''

  try {
    await operation('webhooks.delete', { id: webhook.id })
    toasts.show(t('panel.webhooks.deleted', { name: webhook.name }))
  } catch (error) {
    if (!(error instanceof ApiError && error.status === 404)) {
      listError.value = t('panel.errors.unexpected')
    }
  } finally {
    deleting.value = false
    confirmingDelete.value = null
  }

  await load()
  await nextTick()
  header.value?.focus()
}

/** Moves the webhook being confirmed to Deploys, and the top bar's button with it. */
async function move(): Promise<void> {
  const webhook = confirmingMove.value

  if (!webhook) return

  moving.value = true
  listError.value = ''

  try {
    await operation('webhooks.moveToDeploys', { id: webhook.id })
    toasts.show(t('panel.webhooks.moved', { name: webhook.name }))
  } catch {
    listError.value = t('panel.errors.unexpected')
  } finally {
    moving.value = false
    confirmingMove.value = null
  }

  await Promise.all([load(), deployStatus.refresh()])
  await nextTick()
  header.value?.focus()
}

function menuItems(): ActionMenuItem<RowAction>[] {
  return [
    { key: 'edit', label: t('panel.webhooks.edit'), icon: Pencil },
    { key: 'test', label: t('panel.webhooks.sendTest'), icon: Send },
    { key: 'delete', label: t('panel.webhooks.delete'), icon: Trash2, danger: true },
  ]
}

function act(webhook: Webhook, action: RowAction): void {
  if (action === 'edit') openForm(webhook)
  else if (action === 'test') void sendTest(webhook)
  else confirmingDelete.value = webhook
}

function eventLabel(event: string): string {
  return t(`panel.webhooks.events.${event.replace('.', '_')}`)
}

/** A delivery's events, with how many there were when a burst was coalesced. */
function eventsText(delivery: Delivery): string {
  if (delivery.test) return t('panel.webhooks.testEvent')

  const events = delivery.events.map(eventLabel).join(', ')

  return t('panel.webhooks.eventCount', { events, n: delivery.eventCount }, delivery.eventCount)
}

/** What a delivery got back, in a few words: the status code, or the error. */
function outcome(delivery: Delivery): string {
  if (delivery.status === 'succeeded' || delivery.error === 'http_error') {
    return t('panel.webhooks.statusCode', { code: delivery.statusCode ?? '' })
  }

  if (delivery.error) return t(`panel.webhooks.errors.${delivery.error}`)

  return delivery.attempts === 0 ? t('panel.webhooks.notSentYet') : ''
}

function fieldError(key: string): string | undefined {
  return formErrors.fieldError(key, {
    https_required: t('panel.webhooks.urlErrors.https_required'),
    credentials: t('panel.webhooks.urlErrors.credentials'),
    unresolvable: t('panel.webhooks.urlErrors.unresolvable'),
    private_network: t('panel.webhooks.urlErrors.private_network'),
    too_short: t('panel.webhooks.secretTooShort'),
  })
}

/** The first error among a header's fields. */
function headerError(index: number): string | undefined {
  return fieldError(`headers.${index}.name`) ?? fieldError(`headers.${index}.value`)
}

onMounted(load)
onBeforeUnmount(() => clearTimeout(pollTimer))
</script>

<template>
  <div class="webhooks" :aria-busy="loadState === 'loading'">
    <div class="webhooks__body">
      <TabIntro ref="header" :description="t('panel.webhooks.intro')">
        <template #actions>
          <AppButton :disabled="loadState !== 'ready'" @click="openForm('new')">
            <AppIcon :icon="Plus" />
            {{ t('panel.webhooks.add') }}
          </AppButton>
        </template>
      </TabIntro>
      <p v-if="loadState === 'failed'" class="webhooks__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <p v-if="listError" class="webhooks__error" role="alert">{{ listError }}</p>

      <div class="webhooks__section">
        <AppNotice v-if="webhooks.some((webhook) => webhook.unreadable.length > 0)" tone="warning">
          {{ t('panel.webhooks.unreadableNotice') }}
        </AppNotice>
        <AppNotice v-for="webhook in buildHooks" :key="webhook.id" tone="accent" :icon="Rocket">
          {{ t('panel.webhooks.buildHookNotice', { name: webhook.name }) }}
          <template #actions>
            <AppButton variant="secondary" @click="confirmingMove = webhook">
              {{ t('panel.webhooks.moveToDeploys') }}
            </AppButton>
          </template>
        </AppNotice>

        <EmptyState
          v-if="loadState === 'ready' && webhooks.length === 0"
          :icon="WebhookIcon"
          :title="t('panel.webhooks.empty')"
        />
        <div v-else-if="webhooks.length > 0 || showSkeleton" class="webhooks__table-wrapper">
          <table class="webhooks__table">
            <thead>
              <tr>
                <th scope="col">{{ t('panel.webhooks.name') }}</th>
                <th scope="col">{{ t('panel.webhooks.eventsLabel') }}</th>
                <th scope="col">{{ t('panel.webhooks.state') }}</th>
                <th scope="col">
                  <span class="visually-hidden">{{ t('panel.webhooks.actions') }}</span>
                </th>
              </tr>
            </thead>
            <tbody v-if="loadState === 'loading'">
              <tr v-for="row in 2" :key="row">
                <td><AppSkeleton width="12rem" /></td>
                <td><AppSkeleton width="10rem" /></td>
                <td><AppSkeleton width="4rem" /></td>
                <td></td>
              </tr>
            </tbody>
            <tbody v-else>
              <tr v-for="webhook in webhooks" :key="webhook.id">
                <td>
                  <span class="webhooks__name">{{ webhook.name }}</span>
                  <span class="webhooks__host">{{ hostOf(webhook.url) }}</span>
                </td>
                <td class="webhooks__events">
                  {{ webhook.events.map(eventLabel).join(', ') }}
                </td>
                <td>
                  <span
                    class="webhooks__badge"
                    :class="webhook.enabled ? 'webhooks__badge--on' : 'webhooks__badge--off'"
                  >
                    {{
                      webhook.enabled ? t('panel.webhooks.enabled') : t('panel.webhooks.disabled')
                    }}
                  </span>
                </td>
                <td>
                  <div class="webhooks__row-actions">
                    <ActionMenu
                      :label="t('panel.webhooks.menu', { name: webhook.name })"
                      :items="menuItems()"
                      :disabled="working === webhook.id"
                      @select="act(webhook, $event)"
                    />
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <section
        v-if="loadState === 'ready'"
        class="webhooks__section"
        aria-labelledby="deliveries-title"
      >
        <div class="webhooks__section-header">
          <h2 id="deliveries-title" ref="deliveriesTitle" class="webhooks__subtitle" tabindex="-1">
            {{ t('panel.webhooks.deliveries') }}
          </h2>
          <AppButton variant="secondary" :busy="refreshing" @click="refresh">
            <AppIcon :icon="RefreshCw" />
            {{ t('panel.webhooks.refresh') }}
          </AppButton>
        </div>
        <EmptyState
          v-if="deliveries.length === 0"
          :icon="Send"
          :title="t('panel.webhooks.noDeliveries')"
          :text="t('panel.webhooks.noDeliveriesText')"
        />
        <div v-else class="webhooks__table-wrapper">
          <table class="webhooks__table">
            <thead>
              <tr>
                <th scope="col">{{ t('panel.webhooks.result') }}</th>
                <th scope="col">{{ t('panel.webhooks.webhook') }}</th>
                <th scope="col">{{ t('panel.webhooks.eventsLabel') }}</th>
                <th scope="col">{{ t('panel.webhooks.response') }}</th>
                <th scope="col">{{ t('panel.webhooks.when') }}</th>
                <th scope="col">
                  <span class="visually-hidden">{{ t('panel.webhooks.actions') }}</span>
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="delivery in deliveries" :key="delivery.id" class="webhooks__delivery">
                <td>
                  <span class="webhooks__badge" :class="`webhooks__badge--${delivery.status}`">
                    {{ t(`panel.webhooks.statuses.${delivery.status}`) }}
                  </span>
                </td>
                <td class="webhooks__name">{{ webhookNames.get(delivery.webhookId) }}</td>
                <td class="webhooks__events">
                  {{ eventsText(delivery) }}
                </td>
                <td>
                  {{ outcome(delivery) }}
                  <span v-if="delivery.durationMs !== null" class="webhooks__duration">
                    {{ t('panel.webhooks.duration', { ms: delivery.durationMs }) }}
                  </span>
                </td>
                <td>{{ dates.dateTime(delivery.lastAttemptAt ?? delivery.createdAt) }}</td>
                <td>
                  <div class="webhooks__row-actions">
                    <AppTooltip :text="t('panel.webhooks.details')">
                      <AppButton
                        variant="ghost"
                        size="icon"
                        :aria-label="t('panel.webhooks.details')"
                        @click="shownDelivery = delivery"
                      >
                        <AppIcon :icon="FileText" />
                      </AppButton>
                    </AppTooltip>
                    <AppButton
                      v-if="!isUnderWay(delivery)"
                      variant="secondary"
                      :busy="working === delivery.id"
                      @click="redeliver(delivery)"
                    >
                      <AppIcon :icon="RotateCcw" />
                      {{ t('panel.webhooks.redeliver') }}
                    </AppButton>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </div>

    <AppDialog
      v-model:open="dialogOpen"
      :title="
        current ? t('panel.webhooks.editTitle', { name: current.name }) : t('panel.webhooks.add')
      "
      :locked="saving"
    >
      <form class="webhooks__dialog" novalidate @submit.prevent="save">
        <p v-if="formErrors.message.value" class="webhooks__error" role="alert">
          {{ formErrors.message.value }}
        </p>
        <AppNotice v-if="current && current.unreadable.length > 0" tone="warning">
          {{
            t('panel.webhooks.reenter', {
              parts: current.unreadable.map((part) => t(`panel.webhooks.parts.${part}`)).join(', '),
            })
          }}
        </AppNotice>
        <FormField id="webhook-name" :label="t('panel.webhooks.name')" :error="fieldError('name')">
          <input id="webhook-name" v-model="form.name" maxlength="100" required />
        </FormField>
        <FormField
          id="webhook-url"
          v-slot="{ describedBy }"
          :label="t('panel.webhooks.url')"
          :hint="
            current
              ? t('panel.webhooks.urlSaved', { url: current.url })
              : t('panel.webhooks.urlHint')
          "
          :error="fieldError('url')"
        >
          <input
            id="webhook-url"
            v-model="form.url"
            type="url"
            inputmode="url"
            :placeholder="t('panel.webhooks.urlPlaceholder')"
            :required="!current"
            :aria-describedby="describedBy"
          />
        </FormField>
        <fieldset class="webhooks__choices">
          <legend>{{ t('panel.webhooks.eventsLabel') }}</legend>
          <fieldset
            v-for="group in groupedEvents"
            :key="group.key"
            class="webhooks__choices webhooks__choices--group"
          >
            <legend>{{ t(`panel.webhooks.eventGroups.${group.key}`) }}</legend>
            <label v-for="event in group.events" :key="event" class="webhooks__check">
              <input v-model="form.events" type="checkbox" :value="event" />
              {{ eventLabel(event) }}
            </label>
          </fieldset>
          <p v-if="fieldError('events')" class="webhooks__error">{{ fieldError('events') }}</p>
        </fieldset>
        <fieldset class="webhooks__choices">
          <legend>{{ t('panel.webhooks.models') }}</legend>
          <p class="webhooks__hint">
            {{ t('panel.webhooks.modelsHint') }}
            <template v-if="formIds.length > 0 && !form.events.includes('record.created')">
              {{ t('panel.webhooks.formsHint') }}
            </template>
          </p>
          <label v-for="model in models" :key="model.id" class="webhooks__check">
            <input v-model="form.models" type="checkbox" :value="model.id" />
            {{ model.label }}
          </label>
        </fieldset>
        <FormField
          id="webhook-payload"
          v-slot="{ describedBy }"
          group
          :label="t('panel.webhooks.payload')"
          :hint="t('panel.webhooks.payloadHint')"
        >
          <SegmentedControl
            v-model="form.payload"
            name="webhook-payload"
            :options="payloadOptions"
            labelledby="webhook-payload-label"
            :described-by="describedBy"
          />
        </FormField>
        <FormField
          id="webhook-secret"
          v-slot="{ describedBy }"
          :label="t('panel.webhooks.secret')"
          :hint="current?.secret ? t('panel.webhooks.secretSet') : t('panel.webhooks.secretHint')"
          :error="fieldError('secret')"
        >
          <input
            id="webhook-secret"
            v-model="form.secret"
            type="password"
            autocomplete="new-password"
            :disabled="form.removeSecret"
            :aria-describedby="describedBy"
          />
        </FormField>
        <label v-if="current?.secret" class="webhooks__check">
          <AppSwitch v-model="form.removeSecret" />
          {{ t('panel.webhooks.removeSecret') }}
        </label>
        <fieldset class="webhooks__choices">
          <legend>{{ t('panel.webhooks.headers') }}</legend>
          <template v-if="!form.replaceHeaders">
            <p class="webhooks__hint">
              {{
                current?.headers.length
                  ? t('panel.webhooks.headersKept', { names: current.headers.join(', ') })
                  : t('panel.webhooks.noHeaders')
              }}
            </p>
            <p v-if="fieldError('headers')" class="webhooks__error" role="alert">
              {{ t('panel.webhooks.headersAgain') }}
            </p>
            <p v-else-if="headersLeftBehind" class="webhooks__hint" role="status">
              {{ t('panel.webhooks.headersAgain') }}
            </p>
            <div>
              <AppButton variant="secondary" @click="replaceHeaders">
                {{
                  current?.headers.length
                    ? t('panel.webhooks.replaceHeaders')
                    : t('panel.webhooks.addHeader')
                }}
              </AppButton>
            </div>
          </template>
          <template v-else>
            <div v-for="(row, index) in form.headers" :key="index" class="webhooks__header-row">
              <input
                v-model="row.name"
                :aria-label="t('panel.webhooks.headerName', { n: index + 1 })"
                :placeholder="t('panel.webhooks.headerNamePlaceholder')"
                :aria-invalid="Boolean(headerError(index))"
              />
              <input
                v-model="row.value"
                type="password"
                autocomplete="off"
                :aria-label="t('panel.webhooks.headerValue', { n: index + 1 })"
                :placeholder="t('panel.webhooks.headerValuePlaceholder')"
                :aria-invalid="Boolean(headerError(index))"
              />
              <AppButton
                variant="ghost"
                size="icon"
                :aria-label="t('panel.webhooks.removeHeader', { n: index + 1 })"
                @click="form.headers.splice(index, 1)"
              >
                <AppIcon :icon="X" />
              </AppButton>
              <p v-if="headerError(index)" class="webhooks__error webhooks__header-error">
                {{ headerError(index) }}
              </p>
            </div>
            <div>
              <AppButton
                variant="secondary"
                :disabled="form.headers.length >= 10"
                @click="addHeader"
              >
                <AppIcon :icon="Plus" />
                {{ t('panel.webhooks.addHeader') }}
              </AppButton>
            </div>
          </template>
        </fieldset>
        <FormField
          id="webhook-debounce"
          v-slot="{ describedBy }"
          :label="t('panel.webhooks.debounce')"
          :hint="t('panel.webhooks.debounceHint')"
          :error="fieldError('debounceSeconds')"
        >
          <input
            id="webhook-debounce"
            v-model.number="form.debounceSeconds"
            type="number"
            min="0"
            max="60"
            class="webhooks__number"
            :aria-describedby="describedBy"
          />
        </FormField>
        <label class="webhooks__check">
          <AppSwitch v-model="form.allowPrivateNetwork" />
          {{ t('panel.webhooks.allowPrivateNetwork') }}
        </label>
        <p class="webhooks__hint">{{ t('panel.webhooks.allowPrivateNetworkHint') }}</p>
        <label class="webhooks__check">
          <AppSwitch v-model="form.enabled" />
          {{ t('panel.webhooks.enabledLabel') }}
        </label>
        <footer class="webhooks__dialog-actions">
          <AppButton variant="secondary" :disabled="saving" @click="editing = null">
            {{ t('panel.common.cancel') }}
          </AppButton>
          <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
        </footer>
      </form>
    </AppDialog>

    <AppDialog v-model:open="detailsOpen" :title="t('panel.webhooks.details')" width="m">
      <dl v-if="shownDelivery" class="webhooks__details">
        <dt>{{ t('panel.webhooks.result') }}</dt>
        <dd>
          {{ t(`panel.webhooks.statuses.${shownDelivery.status}`) }} · {{ outcome(shownDelivery) }}
        </dd>
        <dt>{{ t('panel.webhooks.eventsLabel') }}</dt>
        <dd>
          {{ eventsText(shownDelivery) }}
        </dd>
        <dt>{{ t('panel.webhooks.attempts') }}</dt>
        <dd>
          {{ shownDelivery.attempts }}
          <template v-if="shownDelivery.nextAttemptAt">
            ·
            {{
              t('panel.webhooks.nextAttempt', { date: dates.dateTime(shownDelivery.nextAttemptAt) })
            }}
          </template>
        </dd>
        <dt>{{ t('panel.webhooks.responseBody') }}</dt>
        <dd>
          <pre v-if="shownDelivery.responseExcerpt" class="webhooks__excerpt">{{
            shownDelivery.responseExcerpt
          }}</pre>
          <template v-else>{{ t('panel.webhooks.noResponseBody') }}</template>
        </dd>
      </dl>
    </AppDialog>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t('panel.webhooks.deleteTitle', { name: confirmingDelete?.name ?? '' })"
      :action="t('panel.webhooks.delete')"
      :busy="deleting"
      @confirm="remove"
    >
      <p>{{ t('panel.webhooks.deleteText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>

    <ConfirmDialog
      v-model:open="moveOpen"
      :title="t('panel.webhooks.moveTitle', { name: confirmingMove?.name ?? '' })"
      :action="t('panel.webhooks.moveToDeploys')"
      tone="neutral"
      :busy="moving"
      @confirm="move"
    >
      <p>{{ t('panel.webhooks.moveText') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.webhooks {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  &__section {
    display: grid;
    gap: var(--space-s);
  }

  &__section-header {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);

    &:focus {
      outline: none;
    }
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__table-wrapper {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;
  }

  &__name {
    font-weight: 500;
    color: var(--color-text);
  }

  &__host {
    display: block;
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__table &__events {
    max-width: 18rem;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  &__duration {
    margin-left: var(--space-2xs);
    color: var(--color-faint);
  }

  &__badge {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    background: var(--color-neutral-soft);
    border-radius: 999px;

    &--on,
    &--succeeded {
      color: var(--color-success);
      background: var(--color-success-soft);
    }

    &--failed {
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }

    &--pending,
    &--sending {
      color: var(--color-warning);
      background: var(--color-warning-soft);
    }
  }

  &__row-actions {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    justify-content: flex-end;
  }

  &__number {
    width: 8rem;
  }

  &__dialog {
    display: grid;
    gap: var(--space-m);
  }

  &__choices {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    border: 0;

    legend {
      margin-bottom: var(--space-xs);
      padding: 0;
      font-size: var(--text-s);
      font-weight: 600;
    }

    &--group legend {
      font-size: var(--text-xs);
      font-weight: 500;
      color: var(--color-muted);
    }
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__header-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
    gap: var(--space-xs);
    align-items: center;
  }

  &__header-error {
    grid-column: 1 / -1;
    font-size: var(--text-s);
  }

  &__dialog-actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }

  &__details {
    display: grid;
    grid-template-columns: max-content minmax(0, 1fr);
    gap: var(--space-xs) var(--space-m);
    margin: 0;
    font-size: var(--text-s);

    dt {
      color: var(--color-muted);
    }

    dd {
      margin: 0;
    }
  }

  &__excerpt {
    max-height: 12rem;
    margin: 0;
    padding: var(--space-xs) var(--space-s);
    overflow: auto;
    font-size: var(--text-xs);
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }
}
</style>
