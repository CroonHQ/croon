<script setup lang="ts">
import { Pencil, Plus, Rocket, Trash2 } from '@lucide/vue'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import FormField from '../../shared/components/FormField.vue'
import { config } from '../../shared/config'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import TabIntro from '../components/TabIntro.vue'
import CodeBlock from '../contentApi/CodeBlock.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { hostOf } from '../webhooks/webhooks'
import {
  deployForm,
  deployInput,
  isBuilding,
  isInFlight,
  reportCommands,
  type Deploy,
  type DeployForm,
} from './deploys'
import { useDeployStatus } from './useDeployStatus'

type RowAction = 'edit' | 'delete'

/**
 * Settings › Integrations › Deploys, for admins: the build hooks that
 * rebuild the site (Vercel, Netlify, or any URL), each run from the top
 * bar's "Deploy site" or here, and on every publish when it is set to.
 * Each row shows how many changes wait for it and how its latest run went:
 * a build hook only says it received the call, so whether the site then
 * deployed shows only once its build reports it, to the private address
 * the Edit dialog gives with the commands to add to the build. Underneath,
 * deploys are sent as webhooks are (encrypted URL, queue, retries), but
 * they never show among them.
 */
const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const status = useDeployStatus()

const deploys = ref<Deploy[]>([])
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const listError = ref('')
const header = useTemplateRef('header')
const now = ref(new Date())

/** The deploy being edited, `'new'` for one being added, or null. */
const editing = ref<Deploy | 'new' | null>(null)
const form = reactive<DeployForm>(deployForm())
const formErrors = useFormErrors(['name', 'url'])
const saving = ref(false)
const dialogOpen = computed({
  get: () => editing.value !== null,
  set: (open) => {
    if (!open) editing.value = null
  },
})
const current = computed(() => (editing.value === 'new' ? undefined : (editing.value ?? undefined)))

const confirmingDelete = ref<Deploy | null>(null)
const deleting = ref(false)
const deleteOpen = computed({
  get: () => confirmingDelete.value !== null,
  set: (open) => {
    if (!open) confirmingDelete.value = null
  },
})

const running = ref<string | null>(null)
let followTimer: ReturnType<typeof setTimeout> | undefined
let buildTimer: ReturnType<typeof setTimeout> | undefined
/** How often the list is read again while a site builds, until its build reports its end. */
const BUILD_REFRESH_DELAY = 15_000

/** The full report address of the deploy being edited, as its site's build calls it. */
const reportAddress = computed(() =>
  current.value ? `${window.location.origin}${config.baseUrl}${current.value.reportPath}` : '',
)
const commands = computed(() => {
  const lines = reportCommands(reportAddress.value)

  return [
    `# ${t('panel.deploys.reports.beforeBuild')}`,
    lines.started,
    `# ${t('panel.deploys.reports.afterSuccess')}`,
    lines.succeeded,
    `# ${t('panel.deploys.reports.afterFailure')}`,
    lines.failed,
  ].join('\n')
})
/** Whether some deploy's site does not report its builds yet, so Received is all it knows. */
const someUnreported = computed(() => deploys.value.some((deploy) => !deploy.reported))

/** The private network switch shows only where it matters: when it is on, or the URL needs it. */
const showPrivateNetwork = computed(
  () => form.allowPrivateNetwork || formErrors.errors.value.url === 'private_network',
)

async function load(): Promise<void> {
  try {
    deploys.value = (await operation<{ deploys: Deploy[] }>('deploys.list')).deploys
    now.value = new Date()
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }

  followBuilds()
}

/** Reads the list again now and then while a site builds, until its build reports its end. */
function followBuilds(): void {
  clearTimeout(buildTimer)

  if (deploys.value.some(isBuilding)) {
    buildTimer = setTimeout(() => {
      if (document.visibilityState === 'visible') void reload()
      else followBuilds()
    }, BUILD_REFRESH_DELAY)
  }
}

/** Reloads the list, and the top bar's button with it. */
async function reload(): Promise<void> {
  await Promise.all([load(), status.refresh()])
}

/** Reloads every second and a half while a run is on its way, a few times. */
function follow(remaining = 8): void {
  clearTimeout(followTimer)
  followTimer = setTimeout(async () => {
    await reload()

    if (deploys.value.some((deploy) => isInFlight(deploy.lastRun)) && remaining > 1) {
      follow(remaining - 1)
    }
  }, 1500)
}

function openForm(deploy: Deploy | 'new'): void {
  Object.assign(form, deployForm(deploy === 'new' ? undefined : deploy))
  formErrors.clear()
  editing.value = deploy
}

async function save(): Promise<void> {
  saving.value = true
  formErrors.clear()

  try {
    const deploy = current.value
    await operation(deploy ? 'deploys.update' : 'deploys.create', deployInput(form, deploy))
    toasts.show(
      t(deploy ? 'panel.deploys.saved' : 'panel.deploys.created', { name: form.name.trim() }),
    )
    editing.value = null
    await reload()
  } catch (error) {
    formErrors.capture(error)
  } finally {
    saving.value = false
  }
}

async function run(deploy: Deploy): Promise<void> {
  running.value = deploy.id
  listError.value = ''

  try {
    await operation('deploys.run', { id: deploy.id })
    toasts.show(t('panel.deploys.runQueued', { name: deploy.name }))
    await reload()
    follow()
  } catch {
    listError.value = t('panel.errors.unexpected')
  } finally {
    running.value = null
  }
}

async function remove(): Promise<void> {
  const deploy = confirmingDelete.value

  if (!deploy) return

  deleting.value = true
  listError.value = ''

  try {
    await operation('deploys.delete', { id: deploy.id })
    toasts.show(t('panel.deploys.deleted', { name: deploy.name }))
  } catch (error) {
    if (!(error instanceof ApiError && error.status === 404)) {
      listError.value = t('panel.errors.unexpected')
    }
  } finally {
    deleting.value = false
    confirmingDelete.value = null
  }

  await reload()
  await nextTick()
  header.value?.focus()
}

function menuItems(): ActionMenuItem<RowAction>[] {
  return [
    { key: 'edit', label: t('panel.deploys.edit'), icon: Pencil },
    { key: 'delete', label: t('panel.deploys.delete'), icon: Trash2, danger: true },
  ]
}

function act(deploy: Deploy, action: RowAction): void {
  if (action === 'edit') openForm(deploy)
  else confirmingDelete.value = deploy
}

/**
 * How the latest run went, in a few words: when, who started a reported
 * build, and why a failed call or build failed.
 */
function runDetail(deploy: Deploy): string {
  const run = deploy.lastRun

  if (!run) return ''
  const parts = [dates.relative(run.at, now.value)]

  if (['building', 'deployed', 'build_failed'].includes(run.status)) {
    parts.push(t(`panel.deploys.sources.${run.source}`))
  }

  if (run.status === 'failed') {
    parts.push(
      run.error === 'http_error' || run.error === null
        ? t('panel.webhooks.statusCode', { code: run.statusCode ?? '' })
        : t(`panel.webhooks.errors.${run.error}`),
    )
  }

  if (run.reason) parts.push(run.reason)

  return parts.join(' · ')
}

function fieldError(key: string): string | undefined {
  return formErrors.fieldError(key, {
    https_required: t('panel.webhooks.urlErrors.https_required'),
    credentials: t('panel.webhooks.urlErrors.credentials'),
    unresolvable: t('panel.webhooks.urlErrors.unresolvable'),
    private_network: t('panel.webhooks.urlErrors.private_network'),
  })
}

onMounted(load)
onBeforeUnmount(() => {
  clearTimeout(followTimer)
  clearTimeout(buildTimer)
})
</script>

<template>
  <div class="deploys" :aria-busy="loadState === 'loading'">
    <div class="deploys__body">
      <div class="deploys__intro">
        <TabIntro ref="header" :description="t('panel.deploys.intro')">
          <template #actions>
            <AppButton :disabled="loadState !== 'ready'" @click="openForm('new')">
              <AppIcon :icon="Plus" />
              {{ t('panel.deploys.add') }}
            </AppButton>
          </template>
        </TabIntro>
      </div>
      <p v-if="loadState === 'failed'" class="deploys__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <p v-if="listError" class="deploys__error" role="alert">{{ listError }}</p>

      <div class="deploys__section">
        <AppNotice v-if="deploys.some((deploy) => deploy.urlUnreadable)" tone="warning">
          {{ t('panel.deploys.unreadableNotice') }}
        </AppNotice>

        <EmptyState
          v-if="loadState === 'ready' && deploys.length === 0"
          :icon="Rocket"
          :title="t('panel.deploys.empty')"
          :text="t('panel.deploys.emptyText')"
        />
        <div v-else-if="deploys.length > 0 || showSkeleton" class="deploys__table-wrapper">
          <table class="deploys__table">
            <thead>
              <tr>
                <th scope="col">{{ t('panel.deploys.name') }}</th>
                <th scope="col">{{ t('panel.deploys.lastRun') }}</th>
                <th scope="col">{{ t('panel.deploys.pending') }}</th>
                <th scope="col">
                  <span class="visually-hidden">{{ t('panel.deploys.actions') }}</span>
                </th>
              </tr>
            </thead>
            <tbody v-if="loadState === 'loading'">
              <tr v-for="row in 2" :key="row">
                <td><AppSkeleton width="12rem" /></td>
                <td><AppSkeleton width="8rem" /></td>
                <td><AppSkeleton width="3rem" /></td>
                <td></td>
              </tr>
            </tbody>
            <tbody v-else>
              <tr v-for="deploy in deploys" :key="deploy.id">
                <td>
                  <span class="deploys__name">{{ deploy.name }}</span>
                  <span class="deploys__host">
                    {{ hostOf(deploy.url) }}
                    <template v-if="deploy.runOnPublish">
                      · {{ t('panel.deploys.runsOnPublish') }}</template
                    >
                  </span>
                </td>
                <td>
                  <template v-if="deploy.lastRun">
                    <span
                      class="deploys__badge"
                      :class="`deploys__badge--${deploy.lastRun.status.replace('_', '-')}`"
                    >
                      {{ t(`panel.deploys.runStatuses.${deploy.lastRun.status}`) }}
                    </span>
                    <span class="deploys__detail">{{ runDetail(deploy) }}</span>
                  </template>
                  <template v-else>{{ t('panel.deploys.neverRun') }}</template>
                </td>
                <td>{{ deploy.pendingChanges }}</td>
                <td>
                  <div class="deploys__row-actions">
                    <AppButton
                      variant="secondary"
                      :busy="running === deploy.id"
                      @click="run(deploy)"
                    >
                      <AppIcon :icon="Rocket" />
                      {{ t('panel.deploys.runNow') }}
                    </AppButton>
                    <ActionMenu
                      :label="t('panel.deploys.menu', { name: deploy.name })"
                      :items="menuItems()"
                      :disabled="running === deploy.id"
                      @select="act(deploy, $event)"
                    />
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="loadState === 'ready' && someUnreported" class="deploys__hint">
          {{ t('panel.deploys.receivedHint') }}
        </p>
      </div>
    </div>

    <AppDialog
      v-model:open="dialogOpen"
      :title="
        current ? t('panel.deploys.editTitle', { name: current.name }) : t('panel.deploys.add')
      "
      :locked="saving"
    >
      <form class="deploys__dialog" novalidate @submit.prevent="save">
        <p v-if="formErrors.message.value" class="deploys__error" role="alert">
          {{ formErrors.message.value }}
        </p>
        <AppNotice v-if="current?.urlUnreadable" tone="warning">
          {{ t('panel.deploys.reenter') }}
        </AppNotice>
        <FormField
          id="deploy-name"
          v-slot="{ describedBy }"
          :label="t('panel.deploys.name')"
          :hint="t('panel.deploys.nameHint')"
          :error="fieldError('name')"
        >
          <input
            id="deploy-name"
            v-model="form.name"
            maxlength="100"
            required
            :aria-describedby="describedBy"
          />
        </FormField>
        <FormField
          id="deploy-url"
          v-slot="{ describedBy }"
          :label="t('panel.deploys.url')"
          :hint="
            current ? t('panel.deploys.urlSaved', { url: current.url }) : t('panel.deploys.urlHint')
          "
          :error="fieldError('url')"
        >
          <input
            id="deploy-url"
            v-model="form.url"
            type="url"
            inputmode="url"
            :placeholder="t('panel.webhooks.urlPlaceholder')"
            :required="!current"
            :aria-describedby="describedBy"
          />
        </FormField>
        <template v-if="showPrivateNetwork">
          <label class="deploys__check">
            <AppSwitch v-model="form.allowPrivateNetwork" />
            {{ t('panel.webhooks.allowPrivateNetwork') }}
          </label>
          <p class="deploys__hint">{{ t('panel.webhooks.allowPrivateNetworkHint') }}</p>
        </template>
        <div class="deploys__option">
          <label class="deploys__check">
            <AppSwitch v-model="form.runOnPublish" aria-describedby="deploy-run-on-publish-hint" />
            {{ t('panel.deploys.runOnPublish') }}
          </label>
          <p id="deploy-run-on-publish-hint" class="deploys__hint">
            {{ t('panel.deploys.runOnPublishHint') }}
          </p>
        </div>
        <section class="deploys__reports" aria-labelledby="deploy-reports-title">
          <h3 id="deploy-reports-title" class="deploys__subtitle">
            {{ t('panel.deploys.reports.title') }}
          </h3>
          <p class="deploys__hint">{{ t('panel.deploys.reports.intro') }}</p>
          <template v-if="current">
            <CodeBlock :code="reportAddress" :label="t('panel.deploys.reports.address')" />
            <p class="deploys__hint">{{ t('panel.deploys.reports.private') }}</p>
            <p class="deploys__hint">{{ t('panel.deploys.reports.example') }}</p>
            <CodeBlock
              :code="commands"
              :label="t('panel.deploys.reports.commands')"
              language="shell"
            />
            <p class="deploys__hint" data-testid="deploy-last-report">
              {{
                current.lastReportAt
                  ? t('panel.deploys.reports.lastReport', {
                      date: dates.dateTime(current.lastReportAt),
                    })
                  : t('panel.deploys.reports.noReport')
              }}
            </p>
          </template>
          <p v-else class="deploys__hint">{{ t('panel.deploys.reports.afterSave') }}</p>
        </section>
        <footer class="deploys__dialog-actions">
          <AppButton variant="secondary" :disabled="saving" @click="editing = null">
            {{ t('panel.common.cancel') }}
          </AppButton>
          <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
        </footer>
      </form>
    </AppDialog>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t('panel.deploys.deleteTitle', { name: confirmingDelete?.name ?? '' })"
      :action="t('panel.deploys.delete')"
      :busy="deleting"
      @confirm="remove"
    >
      <p>{{ t('panel.deploys.deleteText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.deploys {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  &__intro,
  &__section {
    display: grid;
    gap: var(--space-s);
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

  &__detail {
    margin-left: var(--space-xs);
  }

  &__badge {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    background: var(--color-neutral-soft);
    border-radius: 999px;

    &--received,
    &--deployed {
      color: var(--color-success);
      background: var(--color-success-soft);
    }

    &--failed,
    &--build-failed {
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }

    &--sent,
    &--building {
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

  &__option,
  &__reports {
    display: grid;
    gap: var(--space-xs);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__dialog-actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
