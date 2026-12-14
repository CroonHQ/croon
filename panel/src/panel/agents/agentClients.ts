/** Agents that run on the person's machine and connect with an API token. */
export const TOKEN_CLIENTS = ['claudeCode', 'codex', 'cursor'] as const

/** Agents their provider hosts: they take only the address and sign the person in. */
export const HOSTED_CLIENTS = ['claude', 'chatgpt'] as const

/** The agents the panel shows how to connect, and any other MCP client last. */
export const AGENT_CLIENTS = [...TOKEN_CLIENTS, ...HOSTED_CLIENTS, 'other'] as const

export type TokenClient = (typeof TOKEN_CLIENTS)[number]
export type AgentClient = (typeof AGENT_CLIENTS)[number]

/** How an agent gets in: with an API token, by signing the person in, or either. */
export type AgentKind = 'token' | 'hosted' | 'other'

/** Stands for the API token in what the panel shows, which never holds a real one. */
export const TOKEN_PLACEHOLDER = 'YOUR_API_TOKEN'

export interface AgentSetup {
  /** The file to write, or null for a command to run in a terminal. */
  file: string | null
  code: string
  /** The environment variable the agent reads the token from, or null when the command takes it. */
  variable: string | null
}

export function isTokenClient(client: AgentClient): client is TokenClient {
  return (TOKEN_CLIENTS as readonly string[]).includes(client)
}

/** What connecting `client` takes, which decides the steps the guide shows. */
export function agentKind(client: AgentClient): AgentKind {
  if (isTokenClient(client)) return 'token'

  return client === 'other' ? 'other' : 'hosted'
}

/**
 * What an agent calls the installation at `url`, such as `croon-example` for
 * `cms.example.com`: an agent keeps one server per name, so each project
 * needs its own. It comes from the host, without the subdomain most
 * installations share and the top-level domain, since some agents limit how
 * long a server's and a tool's names are together, and with the port when
 * the address has one. It is only a label the person can change, when two
 * hosts still give the same.
 */
export function serverName(url: string): string {
  const { hostname, port } = new URL(url)
  const labels = hostname.split('.')
  const isDomain = labels.length > 1 && !/^\d+$/.test(labels.at(-1) ?? '')
  const domain = isDomain ? labels.slice(0, -1) : labels
  const named =
    domain.length > 1 && ['cms', 'www'].includes(domain[0] ?? '') ? domain.slice(1) : domain

  return ['croon', ...named.join('-').split(/[^a-z0-9]+/), port]
    .filter((part) => part !== '')
    .join('-')
}

/**
 * How `client` connects to the MCP endpoint at `url` with an API token.
 * Claude Code takes one command; Codex and Cursor read a file that names
 * an environment variable, so the token is never written into it. The
 * server and the variable are named after the installation, so a person
 * can connect several.
 */
export function agentSetup(client: TokenClient, url: string): AgentSetup {
  const name = serverName(url)
  const variable = `${name.replaceAll('-', '_').toUpperCase()}_API_TOKEN`

  switch (client) {
    case 'claudeCode':
      return {
        file: null,
        code: `claude mcp add --transport http ${name} ${url} --header "Authorization: Bearer ${TOKEN_PLACEHOLDER}"`,
        variable: null,
      }
    case 'codex':
      return {
        file: '~/.codex/config.toml',
        code: `[mcp_servers.${name}]\nurl = "${url}"\nbearer_token_env_var = "${variable}"`,
        variable,
      }
    case 'cursor':
      return {
        file: '.cursor/mcp.json',
        code: JSON.stringify(
          {
            mcpServers: {
              [name]: { url, headers: { Authorization: `Bearer \${env:${variable}}` } },
            },
          },
          null,
          2,
        ),
        variable,
      }
  }
}
