import { describe, expect, it } from 'vitest'
import {
  ACCOUNT_MCP_TOKENS,
  claudeConnectorUrl,
  connectAiTools,
  cursorOAuthConfig,
  groupOf,
  isToolKey,
  MANAGE_KEYS,
  manageNavItems,
  oauthConnect,
  pickTool,
  startTool,
  tileText,
  tokenConfig,
  tokenFallbackSteps,
  TOOL_GROUPS,
  TOOL_KEYS,
  variantLabel,
  vscodeAddCommand,
  vscodeOAuthConfig,
} from './connect-ai-tools'

const t = (key: string): string => key
const URL = '//host.example/mcp'
const tools = connectAiTools(t, URL)

describe('connect-ai-tools', () => {
  it('lists the eight tools and the three manage views in the legacy order', () => {
    expect(TOOL_KEYS).toEqual(['claudecode', 'chatgpt', 'codex', 'claude', 'cursor', 'windsurf', 'vscode', 'other'])
    expect(MANAGE_KEYS).toEqual(['tokens', 'capabilities', 'activity-log'])
    expect(Object.keys(tools)).toEqual([...TOOL_KEYS])
  })

  it('isToolKey tells tools from the manage views', () => {
    expect(isToolKey('cursor')).toBe(true)
    expect(isToolKey('tokens')).toBe(false)
  })

  it('the manage entries have the labels of the sidebar', () => {
    expect(manageNavItems(t).map(item => item.label)).toEqual([
      'heading.connectAi.tool.mcpUrlTokens',
      'heading.connectAi.capabilities',
      'heading.connectAi.activityLog',
    ])
    expect(manageNavItems(t).map(item => item.key)).toEqual([...MANAGE_KEYS])
  })

  it('every tool but claude starts with the token step and has a docs link', () => {
    for (const key of TOOL_KEYS.filter(key => key !== 'claude')) {
      expect(tools[key].steps[0]).toEqual({ kind: 'token', title: 'heading.connectAi.tool.generateToken' })
      expect(tools[key].docs).toMatch(/^https:\/\//)
    }
  })

  it('claudecode: token, code, text; the code is the legacy command with the URL', () => {
    expect(tools.claudecode.steps.map(step => step.kind)).toEqual(['token', 'code', 'text'])
    expect(tools.claudecode.docs).toBe('https://code.claude.com/docs/en/mcp')
    expect(tools.claudecode.steps[1]).toMatchObject({
      code: 'claude mcp add --transport http panelalpha \\\n  //host.example/mcp \\\n  --header "Authorization: Bearer YOUR_TOKEN"',
    })
  })

  it('chatgpt: the url step sits between the text steps', () => {
    expect(tools.chatgpt.steps.map(step => step.kind)).toEqual(['token', 'text', 'url', 'text', 'text'])
  })

  it('codex: toml snippet', () => {
    expect(tools.codex.steps[1]).toMatchObject({
      code: '# ~/.codex/config.toml\n[mcp_servers.panelalpha]\nurl = "//host.example/mcp"\nhttp_headers = { "Authorization" = "Bearer YOUR_TOKEN" }',
    })
  })

  it('claude is special: no steps and no docs', () => {
    expect(tools.claude.special).toBe('claude')
    expect(tools.claude.steps).toEqual([])
    expect(tools.claude.docs).toBeUndefined()
  })

  it('cursor: mcpServers snippet with url', () => {
    expect(tools.cursor.steps[2]).toMatchObject({
      code: '{\n  "mcpServers": {\n    "panelalpha": {\n      "url": "//host.example/mcp",\n      "headers": {\n        "Authorization": "Bearer YOUR_TOKEN"\n      }\n    }\n  }\n}',
    })
  })

  it('windsurf uses serverUrl instead of url', () => {
    const step = tools.windsurf.steps[2]
    expect(step).toMatchObject({ kind: 'code' })
    expect((step as { code: string }).code).toContain('"serverUrl": "//host.example/mcp"')
    expect((step as { code: string }).code).not.toContain('"url"')
  })

  it('vscode: servers snippet with type http', () => {
    expect(tools.vscode.steps[2]).toMatchObject({
      code: '{\n  "servers": {\n    "panelalpha": {\n      "type": "http",\n      "url": "//host.example/mcp",\n      "headers": {\n        "Authorization": "Bearer YOUR_TOKEN"\n      }\n    }\n  }\n}',
    })
  })

  it('other: text, url, then the bare header', () => {
    expect(tools.other.steps.map(step => step.kind)).toEqual(['token', 'text', 'url', 'code'])
    expect(tools.other.steps[3]).toMatchObject({ code: 'Authorization: Bearer YOUR_TOKEN' })
    expect(tools.other.docs).toBe('https://modelcontextprotocol.io/specification/draft/basic/authorization')
  })

  it('the URL is injected into every snippet that carries one', () => {
    for (const key of ['claudecode', 'codex', 'cursor', 'windsurf', 'vscode'] as const) {
      const code = tools[key].steps.find(step => step.kind === 'code') as { code: string }
      expect(code.code).toContain(URL)
    }
  })
})

describe('One-click connect (Community, OAuth)', () => {
  const MCP = 'https://panel.example.com/mcp'
  const oauth = oauthConnect(t, MCP)

  it('has a config for every tool', () => {
    expect(Object.keys(oauth)).toEqual([...TOOL_KEYS])
  })

  it('never asks for a token on the sign-in way', () => {
    for (const connect of Object.values(oauth)) {
      expect(connect.steps.some(step => step.kind === 'token')).toBe(false)
      expect(JSON.stringify(connect.steps)).not.toContain('YOUR_TOKEN')
    }
  })

  it('gives "Other Tool" the URL with sign-in and approval, and the token config keeps its header', () => {
    expect(oauth.other.steps.map(step => [step.kind, step.title])).toEqual([
      ['text', 'heading.connectAi.steps.other.addServer'],
      ['url', 'heading.connectAi.instructions.other.pasteUrl'],
      ['text', 'heading.connectAi.oauth.approveTitle'],
    ])
    expect(JSON.parse(tokenConfig(MCP))).toEqual({ mcpServers: { panelalpha: { url: MCP, headers: { Authorization: 'Bearer YOUR_TOKEN' } } } })
    expect(ACCOUNT_MCP_TOKENS).toEqual({ name: 'my-account', query: { tab: 'api' } })
  })

  it('walks Cursor through numbered steps: add the server, its mcp.json with the address only, sign in, approve', () => {
    expect(oauth.cursor).not.toHaveProperty('install')
    expect(oauth.cursor.steps.map(step => [step.kind, step.title])).toEqual([
      ['text', 'heading.connectAi.oauth.cursor.addTitle'],
      ['code', 'heading.connectAi.steps.addPanelAlpha'],
      ['text', 'heading.connectAi.oauth.signInTitle'],
      ['text', 'heading.connectAi.oauth.approveTitle'],
    ])
    const config = oauth.cursor.steps[1]
    expect(config.kind === 'code' && JSON.parse(config.code)).toEqual({ mcpServers: { panelalpha: { url: MCP } } })
    expect(cursorOAuthConfig(MCP)).toBe(`{\n  "mcpServers": {\n    "panelalpha": {\n      "url": "${MCP}"\n    }\n  }\n}`)
  })

  it('walks VS Code through numbered steps: code --add-mcp or .vscode/mcp.json, start and sign in, approve', () => {
    expect(oauth.vscode).not.toHaveProperty('install')
    expect(oauth.vscode.steps.map(step => [step.kind, step.title])).toEqual([
      ['code', 'heading.connectAi.oauth.vscode.addTitle'],
      ['text', 'heading.connectAi.oauth.vscode.startTitle'],
      ['text', 'heading.connectAi.oauth.approveTitle'],
    ])
    expect(oauth.vscode.steps[0]).toEqual({
      kind: 'code',
      title: 'heading.connectAi.oauth.vscode.addTitle',
      code: `code --add-mcp '{"name":"panelalpha","type":"http","url":"${MCP}"}'`,
      or: { body: 'heading.connectAi.oauth.vscode.orConfig', code: vscodeOAuthConfig(MCP) },
    })
    expect(vscodeAddCommand(MCP)).toBe(`code --add-mcp '{"name":"panelalpha","type":"http","url":"${MCP}"}'`)
    expect(JSON.parse(vscodeOAuthConfig(MCP))).toEqual({ servers: { panelalpha: { type: 'http', url: MCP } } })
  })

  it('gives the command-line tools their add and sign-in commands', () => {
    expect(oauth.claudecode.steps[0]).toEqual({ kind: 'code', title: 'heading.connectAi.oauth.claudeCode.run', code: `claude mcp add --transport http panelalpha ${MCP}` })
    expect(oauth.codex.steps.map(step => step.kind === 'code' ? step.code : '')).toEqual([`codex mcp add panelalpha --url ${MCP}`, 'codex mcp login panelalpha'])
  })

  it('lets the Claude app and the URL-only tools paste the address', () => {
    expect(oauth.claude.steps.map(step => step.kind)).toEqual(['text', 'url', 'text'])
    expect(oauth.chatgpt.steps.map(step => step.kind)).toEqual(['text', 'url', 'text'])
    expect(oauth.windsurf.steps.map(step => step.kind)).toEqual(['url', 'text'])
    expect(oauth.other.steps.map(step => step.kind)).toEqual(['text', 'url', 'text'])
  })

  it('opens Claude\'s Add custom connector dialog with the name and the encoded URL, then the steps by hand end with the approval', () => {
    expect(claudeConnectorUrl('https://host/mcp')).toBe(
      'https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=PanelAlpha&connectorUrl=https%3A%2F%2Fhost%2Fmcp',
    )
    expect(oauth.claude.connect).toEqual({
      label: 'heading.connectAi.oauth.claude.connectButton',
      hint: 'heading.connectAi.oauth.claude.connectHint',
      href: claudeConnectorUrl(MCP),
    })
    expect(oauth.claude.stepsTitle).toBe('heading.connectAi.oauth.claude.byHandTitle')
    expect(oauth.claude.steps.at(-1)).toEqual({ kind: 'text', title: 'heading.connectAi.oauth.approveTitle', body: 'heading.connectAi.oauth.claude.approveBody' })
  })

  it('offers a connect link to Claude only', () => {
    for (const [key, connect] of Object.entries(oauth)) {
      expect(Boolean(connect.connect)).toBe(key === 'claude')
      expect(Boolean(connect.stepsTitle)).toBe(key === 'claude')
    }
  })
})

describe('tool groups', () => {
  // A `t` that returns the default value, like the translation setup does for a key the backend does not have yet.
  const tDefault = (key: string, options?: { defaultValue?: string }): string => options?.defaultValue ?? key

  it('lists the six tiles in order, with the two tabbed tiles', () => {
    expect(TOOL_GROUPS.map(group => group.key)).toEqual(['claude', 'chatgpt', 'cursor', 'vscode', 'windsurf', 'other'])
    expect(TOOL_GROUPS[0].variants).toEqual(['claude', 'claudecode'])
    expect(TOOL_GROUPS[1].variants).toEqual(['chatgpt', 'codex'])
  })

  it('puts every tool in exactly one group', () => {
    const all = TOOL_GROUPS.flatMap(group => [...group.variants])
    expect(all.toSorted()).toEqual([...TOOL_KEYS].toSorted())
    for (const key of TOOL_KEYS) {
      expect(TOOL_GROUPS.filter(group => (group.variants as readonly string[]).includes(key))).toHaveLength(1)
      expect((groupOf(key).variants as readonly string[]).includes(key)).toBe(true)
    }
  })

  it('starts on Claude with one click and on Claude Code without', () => {
    expect(startTool(true)).toBe('claude')
    expect(startTool(false)).toBe('claudecode')
  })

  it('picks the first tool of a tile, and Claude Code for Claude without one click', () => {
    const [claude, chatgpt, cursor] = TOOL_GROUPS
    expect(pickTool(claude, 'cursor', true)).toBe('claude')
    expect(pickTool(claude, 'cursor', false)).toBe('claudecode')
    expect(pickTool(chatgpt, 'claude', true)).toBe('chatgpt')
    expect(pickTool(chatgpt, 'claude', false)).toBe('chatgpt')
    expect(pickTool(cursor, 'codex', true)).toBe('cursor')
  })

  it('picks nothing when the tile already holds the current tool', () => {
    const [claude, chatgpt] = TOOL_GROUPS
    expect(pickTool(claude, 'claude', true)).toBeNull()
    expect(pickTool(claude, 'claudecode', false)).toBeNull()
    expect(pickTool(chatgpt, 'codex', true)).toBeNull()
  })

  it('labels the tabs: "app" for the two apps, the tool name for the terminal tools', () => {
    expect(variantLabel(tDefault, 'claude')).toBe('Claude App')
    expect(variantLabel(tDefault, 'chatgpt')).toBe('ChatGPT App')
    expect(variantLabel(tDefault, 'claudecode')).toBe('Claude Code')
    expect(variantLabel(tDefault, 'codex')).toBe('Codex')
    expect(variantLabel(t, 'claude')).toBe('heading.connectAi.variant.claudeApp')
    expect(variantLabel(t, 'claudecode')).toBe('heading.connectAi.toolNames.claudeCode')
  })

  it('gives each tile its English text by default', () => {
    expect(TOOL_GROUPS.map(group => tileText(tDefault, group.key))).toEqual([
      'Claude App or Claude Code',
      'ChatGPT App or Codex',
      'AI Code Editor',
      'GitHub Copilot in VS Code',
      'AI Code Editor',
      'Any Tool That Supports MCP',
    ])
    expect(tileText(t, 'cursor')).toBe('heading.connectAi.tiles.cursor')
  })

  it('gives the token fallback as the token step and the config code', () => {
    const MCP = 'https://panel.example.com/mcp'
    const steps = tokenFallbackSteps(t, MCP)
    expect(steps).toEqual([
      { kind: 'token', title: 'heading.connectAi.tool.generateToken' },
      { kind: 'code', title: 'heading.connectAi.oauth.options.configTitle', code: tokenConfig(MCP) },
    ])
  })
})
