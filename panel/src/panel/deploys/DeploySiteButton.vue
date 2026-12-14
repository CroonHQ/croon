<script setup lang="ts">
import { ChevronDown, Rocket } from '@lucide/vue'
import {
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuPortal,
  DropdownMenuRoot,
  DropdownMenuTrigger,
} from 'reka-ui'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { onOperation, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import { useSession } from '../auth/session'
import { isContentWrite } from '../content/contentWrites'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import {
  buildEnds,
  isBuilding,
  isInFlight,
  summarize,
  type DeployRun,
  type DeployStatus,
} from './deploys'
import { useDeployStatus } from './useDeployStatus'

/**
 * The top bar's "Deploy site": shown to people who may run deploys
 * (`deploys.trigger`) once the site has one. Beside it, how many changes
 * sites see went out since the site last deployed, and how the latest run
 * went: a build hook only says it received the call, so "Received" never
 * claims the build finished; a site whose build reports to Croon shows
 * Deployed or Failed instead, also for builds started elsewhere, such as
 * a `git push`. A run on its way or a build in progress leaves the bar
 * for a toast that stays while the site builds, replaced by one that says
 * how the build ended. One deploy runs at a click; with several, the
 * button opens a menu of them, each with its own count and run. The state
 * is read again after every operation that changes content, wherever it
 * ran, on every navigation and each minute, followed closely after a run
 * until the hook answers, and every 15 seconds while a site builds.
 */
const { t } = useI18n()
const route = useRoute()
const session = useSession()
const dates = useDateFormat()
const toasts = useToasts()
const status = useDeployStatus()

const allowed = computed(() => session.can('deploys.trigger'))
const deploys = computed(() => status.deploys.value)
const summary = computed(() => summarize(deploys.value))
const running = ref(false)
const now = ref(new Date())
let refreshTimer: ReturnType<typeof setInterval> | undefined
let followTimer: ReturnType<typeof setTimeout> | undefined
let buildTimer: ReturnType<typeof setTimeout> | undefined
/** How often the state is read again while a site builds. */
const BUILD_REFRESH_DELAY = 15_000
const stopFollowing = onOperation((name) => {
  if (isContentWrite(name)) void refresh()
})

/** "3 pending changes · Received 5 min ago", leaving out what does not apply. */
function stateText(pendingChanges: number, lastRun: DeployRun | null): string {
  const parts: string[] = []

  if (pendingChanges > 0)
    parts.push(t('panel.deploys.pendingChanges', { n: pendingChanges }, pendingChanges))

  if (lastRun) {
    parts.push(
      `${t(`panel.deploys.runStatuses.${lastRun.status}`)} ${dates.relative(lastRun.at, now.value)}`,
    )
  }

  return parts.join(' · ')
}

/** The bar leaves out the latest run while one is on its way or building: toasts tell. */
const settledRun = computed(() =>
  deploys.value.some((deploy) => isBuilding(deploy) || isInFlight(deploy.lastRun))
    ? null
    : summary.value.lastRun,
)
const summaryText = computed(() => stateText(summary.value.pendingChanges, settledRun.value))

/**
 * The progress toast of each deploy whose site builds, opened by a run
 * from here or on any read that finds the site building (also on the
 * first, after a reload), until the build reports its end. A toast closed
 * by hand stays closed for that build.
 */
const progress = new Map<string, number>()

function showProgress(deploy: DeployStatus, message: string): void {
  endProgress(deploy.id)
  progress.set(deploy.id, toasts.show(message, 'progress'))
}

function endProgress(id: string): void {
  const toast = progress.get(id)

  if (toast === undefined) return

  toasts.dismiss(toast)
  progress.delete(id)
}

watch(deploys, (next, previous) => {
  for (const { deploy, end } of buildEnds(previous, next)) {
    endProgress(deploy.id)

    if (end === 'deployed') {
      toasts.show(t('panel.deploys.runDeployed', { name: deploy.name }))
    } else {
      const reason = deploy.lastRun?.reason
      toasts.show(
        reason
          ? t('panel.deploys.runBuildFailedReason', { name: deploy.name, reason })
          : t('panel.deploys.runBuildFailed', { name: deploy.name }),
        'error',
      )
    }
  }

  // A hook that refused the call for good ends the wait too, and so does a deleted deploy.
  for (const id of progress.keys()) {
    const deploy = next.find((candidate) => candidate.id === id)
    const run = deploy?.lastRun

    if (!deploy) {
      endProgress(id)
    } else if (run?.status === 'failed' && run.nextAttemptAt === null) {
      endProgress(id)
      toasts.show(t('panel.deploys.runFailed', { name: deploy.name }), 'error')
    }
  }

  for (const deploy of next) {
    if (!isBuilding(deploy) || progress.has(deploy.id)) continue

    const message = deploy.lastRun?.status === 'building' ? 'runBuilding' : 'runQueued'
    showProgress(deploy, t(`panel.deploys.${message}`, { name: deploy.name }))
  }
})

async function refresh(): Promise<void> {
  if (!allowed.value) return

  now.value = new Date()
  await status.refresh()
  followBuilds()
}

/** Reads the state again now and then while a site builds, until its build reports its end. */
function followBuilds(): void {
  clearTimeout(buildTimer)

  if (deploys.value.some(isBuilding)) {
    buildTimer = setTimeout(() => {
      if (document.visibilityState === 'visible') void refresh()
      else followBuilds()
    }, BUILD_REFRESH_DELAY)
  }
}

/** Reads the state again every second and a half while a run is on its way, a few times. */
function follow(remaining = 8): void {
  clearTimeout(followTimer)
  followTimer = setTimeout(async () => {
    await refresh()

    if (deploys.value.some((deploy) => isInFlight(deploy.lastRun)) && remaining > 1) {
      follow(remaining - 1)
    }
  }, 1500)
}

async function run(deploy: DeployStatus): Promise<void> {
  running.value = true

  try {
    await operation('deploys.run', { id: deploy.id })
    const queued = t('panel.deploys.runQueued', { name: deploy.name })

    // A site that reports its builds says when this one ends; until then the toast stays.
    if (deploy.reported) showProgress(deploy, queued)
    else toasts.show(queued)
    await refresh()
    follow()
  } catch {
    toasts.show(t('panel.deploys.runFailed', { name: deploy.name }), 'error')
  } finally {
    running.value = false
  }
}

watch(
  allowed,
  (can) => {
    if (can) void refresh()
    else status.clear()
  },
  { immediate: true },
)
watch(() => route.fullPath, refresh)

onMounted(() => {
  refreshTimer = setInterval(() => {
    if (document.visibilityState === 'visible') void refresh()
  }, 60_000)
})
onBeforeUnmount(() => {
  clearInterval(refreshTimer)
  clearTimeout(followTimer)
  clearTimeout(buildTimer)
  stopFollowing()
})
</script>

<template>
  <div v-if="allowed && deploys.length > 0" class="deploy-site">
    <p v-if="summaryText" id="deploy-site-state" class="deploy-site__state">
      {{ summaryText }}
    </p>
    <AppButton
      v-if="deploys.length === 1"
      variant="secondary"
      :busy="running"
      :aria-describedby="summaryText ? 'deploy-site-state' : undefined"
      @click="run(deploys[0] as DeployStatus)"
    >
      <AppIcon :icon="Rocket" />
      {{ t('panel.deploys.deploySite') }}
    </AppButton>
    <DropdownMenuRoot v-else :modal="false">
      <DropdownMenuTrigger as-child :disabled="running">
        <AppButton
          variant="secondary"
          :busy="running"
          :aria-describedby="summaryText ? 'deploy-site-state' : undefined"
        >
          <AppIcon :icon="Rocket" />
          {{ t('panel.deploys.deploySite') }}
          <AppIcon :icon="ChevronDown" :size="14" />
        </AppButton>
      </DropdownMenuTrigger>
      <DropdownMenuPortal>
        <DropdownMenuContent class="action-menu deploy-site__menu" align="end" :side-offset="4">
          <DropdownMenuItem
            v-for="deploy in deploys"
            :key="deploy.id"
            class="action-menu__item deploy-site__item"
            @select="run(deploy)"
          >
            <span class="deploy-site__name">{{ deploy.name }}</span>
            <span class="deploy-site__item-state">
              {{ stateText(deploy.pendingChanges, deploy.lastRun) || t('panel.deploys.neverRun') }}
            </span>
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenuPortal>
    </DropdownMenuRoot>
  </div>
</template>

<style lang="scss" scoped>
.deploy-site {
  display: flex;
  flex: none;
  gap: var(--space-xs);
  align-items: center;
  min-width: 0;

  &__state {
    margin: 0;
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-muted);
    text-overflow: ellipsis;
    white-space: nowrap;

    // On narrow screens the button keeps the room; its state is still its description.
    @media (width < 48rem) {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
    }
  }
}
</style>

<!-- Not scoped: the menu renders in a portal at the end of <body>. -->
<style lang="scss">
.deploy-site {
  &__item.action-menu__item {
    flex-direction: column;
    gap: 0.125rem;
    align-items: flex-start;
    padding: var(--space-2xs) var(--space-xs);
  }

  &__name {
    font-weight: 500;
  }

  &__item-state {
    font-size: var(--text-xs);
    color: var(--color-muted);
  }
}
</style>
