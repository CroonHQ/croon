<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { config } from '../../shared/config'
import GuideStep from '../components/GuideStep.vue'
import GuideSteps from '../components/GuideSteps.vue'
import TabIntro from '../components/TabIntro.vue'
import CodeBlock from '../contentApi/CodeBlock.vue'
import { languageOfFile } from '../contentApi/codeLanguage'
import {
  AGENT_CLIENTS,
  agentKind,
  agentSetup,
  isTokenClient,
  type AgentClient,
} from './agentClients'
import ConnectionsList from './ConnectionsList.vue'

/**
 * Settings › Integrations › Agents: how to connect an agent to this
 * installation's MCP endpoint. The person first says which agent, since
 * that decides what follows: one that runs on their machine (Claude Code,
 * Codex, Cursor) needs an API token and its own configuration, a command
 * or a file that never holds the token; one its provider hosts (Claude,
 * ChatGPT) takes only the endpoint's address and signs them in; any other
 * client gets the address and both ways in. Only what is done in order is
 * numbered. Under the steps, the agents already connected by signing in.
 */
const { t } = useI18n()

const endpoint = `${window.location.origin}${config.apiBase}/mcp`
const client = ref<AgentClient>('claudeCode')
const clients = computed(() =>
  AGENT_CLIENTS.map((value) => ({ value, label: t(`panel.agents.clients.${value}`) })),
)
const kind = computed(() => agentKind(client.value))
const setup = computed(() =>
  isTokenClient(client.value) ? agentSetup(client.value, endpoint) : null,
)
const clientName = computed(() => t(`panel.agents.clients.${client.value}`))
</script>

<template>
  <div class="agents">
    <TabIntro :description="t('panel.agents.intro')" />

    <GuideSteps>
      <GuideStep :title="t('panel.agents.choose.title')">
        <SegmentedControl
          v-model="client"
          class="agents__choice"
          name="agents-client"
          :options="clients"
          :label="t('panel.agents.choose.title')"
        />
        <p class="agents__text">{{ t(`panel.agents.choose.${kind}`) }}</p>
      </GuideStep>

      <template v-if="setup">
        <GuideStep :title="t('panel.agents.token.title')">
          <p class="agents__text">{{ t('panel.agents.token.text') }}</p>
          <RouterLink class="agents__link" :to="{ name: 'integrations', query: { tab: 'tokens' } }">
            {{ t('panel.agents.token.link') }}
          </RouterLink>
        </GuideStep>

        <GuideStep :title="t('panel.agents.connect.title', { agent: clientName })">
          <p class="agents__text">
            {{
              setup.file
                ? t('panel.agents.connect.file', { file: setup.file })
                : t('panel.agents.connect.command')
            }}
          </p>
          <CodeBlock
            :code="setup.code"
            :label="setup.file ?? t('panel.agents.connect.code')"
            :language="setup.file ? languageOfFile(setup.file) : 'shell'"
          />
          <p class="agents__text">
            {{
              setup.variable
                ? t('panel.agents.connect.variable', { variable: setup.variable })
                : t('panel.agents.connect.placeholder')
            }}
          </p>
        </GuideStep>
      </template>

      <template v-else-if="kind === 'hosted'">
        <GuideStep :title="t('panel.agents.hosted.addTitle', { agent: clientName })">
          <p class="agents__text">{{ t('panel.agents.hosted.addText', { agent: clientName }) }}</p>
          <CodeBlock :code="endpoint" :label="t('panel.agents.address')" />
          <p class="agents__text">{{ t('panel.agents.hosted.requirements') }}</p>
        </GuideStep>

        <GuideStep :title="t('panel.agents.hosted.signInTitle')">
          <p class="agents__text">
            {{ t('panel.agents.hosted.signInText', { agent: clientName }) }}
          </p>
        </GuideStep>
      </template>

      <GuideStep v-else :title="t('panel.agents.other.title')">
        <p class="agents__text">{{ t('panel.agents.other.text') }}</p>
        <CodeBlock :code="endpoint" :label="t('panel.agents.address')" />
      </GuideStep>
    </GuideSteps>

    <section class="agents__connections" aria-labelledby="agents-connections">
      <h2 id="agents-connections" class="agents__subtitle">
        {{ t('panel.agents.connections.title') }}
      </h2>
      <p class="agents__text">{{ t('panel.agents.connections.text') }}</p>
      <ConnectionsList />
    </section>
  </div>
</template>

<style lang="scss" scoped>
.agents {
  display: grid;
  gap: var(--space-l);
  padding: 0 0 var(--space-xl);

  &__connections {
    display: grid;
    gap: var(--space-s);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-l);
    font-weight: 600;
  }

  &__text {
    max-width: 65ch;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__choice {
    justify-self: start;
  }

  &__link {
    justify-self: start;
    font-size: var(--text-hint);
    color: var(--color-accent-text);
  }
}
</style>
