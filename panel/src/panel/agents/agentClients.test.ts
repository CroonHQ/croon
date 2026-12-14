import { describe, expect, it } from 'vitest'
import { AGENT_CLIENTS, TOKEN_CLIENTS, agentKind, agentSetup, serverName } from './agentClients'

const url = 'https://cms.example.com/api/mcp'

describe('agentKind', () => {
  it('tells agents that take a token from those that sign the person in', () => {
    expect(AGENT_CLIENTS.map((client) => [client, agentKind(client)])).toEqual([
      ['claudeCode', 'token'],
      ['codex', 'token'],
      ['cursor', 'token'],
      ['claude', 'hosted'],
      ['chatgpt', 'hosted'],
      ['other', 'other'],
    ])
  })
})

describe('serverName', () => {
  it.each([
    ['https://cms.example.com/api/mcp', 'croon-example'],
    ['https://www.example.com/api/mcp', 'croon-example'],
    ['https://example.com/cms/api/mcp', 'croon-example'],
    ['https://cms.com/api/mcp', 'croon-cms'],
    ['https://cms.my-shop.co.uk/api/mcp', 'croon-my-shop-co'],
    ['https://staging.example.com/api/mcp', 'croon-staging-example'],
    ['http://localhost:8000/api/mcp', 'croon-localhost-8000'],
    ['http://127.0.0.1:8000/api/mcp', 'croon-127-0-0-1-8000'],
    ['http://[::1]:8000/api/mcp', 'croon-1-8000'],
  ])('names %s after its host and port', (url, name) => {
    expect(serverName(url)).toBe(name)
  })
})

describe('agentSetup', () => {
  it('gives Claude Code one command with the endpoint and a placeholder token', () => {
    expect(agentSetup('claudeCode', url)).toEqual({
      file: null,
      code: 'claude mcp add --transport http croon-example https://cms.example.com/api/mcp --header "Authorization: Bearer YOUR_API_TOKEN"',
      variable: null,
    })
  })

  it('gives Codex a configuration that names the variable holding the token', () => {
    expect(agentSetup('codex', url)).toEqual({
      file: '~/.codex/config.toml',
      code: '[mcp_servers.croon-example]\nurl = "https://cms.example.com/api/mcp"\nbearer_token_env_var = "CROON_EXAMPLE_API_TOKEN"',
      variable: 'CROON_EXAMPLE_API_TOKEN',
    })
  })

  it('gives Cursor a configuration that reads the token from the environment', () => {
    const setup = agentSetup('cursor', url)

    expect(setup.file).toBe('.cursor/mcp.json')
    expect(JSON.parse(setup.code)).toEqual({
      mcpServers: {
        'croon-example': {
          url,
          headers: { Authorization: 'Bearer ${env:CROON_EXAMPLE_API_TOKEN}' },
        },
      },
    })
  })

  it('never writes a token into a file', () => {
    for (const client of TOKEN_CLIENTS) {
      const setup = agentSetup(client, url)

      expect(setup.code.includes('YOUR_API_TOKEN')).toBe(setup.file === null)
    }
  })
})
