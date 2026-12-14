import type { Translate } from '@/shared/i18n/translate'

export const TOOL_KEYS = ['claudecode', 'chatgpt', 'codex', 'claude', 'cursor', 'windsurf', 'vscode', 'other'] as const
export type ToolKey = typeof TOOL_KEYS[number]

/** The three views under "Manage" in the sidebar. */
export const MANAGE_KEYS = ['tokens', 'capabilities', 'activity-log'] as const
export type ManageKey = typeof MANAGE_KEYS[number]

export type ViewKey = ToolKey | ManageKey

export function isToolKey (key: string): key is ToolKey {
  return (TOOL_KEYS as readonly string[]).includes(key)
}

/** The six tiles of the picker. A tile may hold two tools, shown as tabs ("Claude app" / "Claude Code"). */
export const TOOL_GROUPS = [
  { key: 'claude', variants: ['claude', 'claudecode'] },
  { key: 'chatgpt', variants: ['chatgpt', 'codex'] },
  { key: 'cursor', variants: ['cursor'] },
  { key: 'vscode', variants: ['vscode'] },
  { key: 'windsurf', variants: ['windsurf'] },
  { key: 'other', variants: ['other'] },
] as const satisfies readonly { key: string, variants: readonly ToolKey[] }[]

export type ToolGroup = typeof TOOL_GROUPS[number]
export type ToolGroupKey = ToolGroup['key']

/** The tile a tool belongs to. */
export function groupOf (key: ToolKey): ToolGroup {
  return TOOL_GROUPS.find(group => (group.variants as readonly ToolKey[]).includes(key)) ?? TOOL_GROUPS[0]
}

/** The tool selected first: Claude (one click) when OAuth is on, otherwise Claude Code. */
export function startTool (oneClick: boolean): ToolKey {
  return oneClick ? 'claude' : 'claudecode'
}

/**
 * The tool a tile click selects, or `null` when the tile already holds the current tool.
 * Claude without one click starts on Claude Code, because the Claude app has no token steps.
 */
export function pickTool (group: ToolGroup, current: ToolKey, oneClick: boolean): ToolKey | null {
  if ((group.variants as readonly ToolKey[]).includes(current)) {
    return null
  }
  if (group.key === 'claude' && !oneClick) {
    return 'claudecode'
  }

  return group.variants[0]
}

/** A code step may offer a second way under the first: a line of text and its own code block. */
export type ToolStep
  = | { kind: 'token', title: string }
    | { kind: 'url', title: string }
    | { kind: 'code', title: string, code: string, or?: { body: string, code: string } }
    | { kind: 'text', title: string, body: string }

export interface ToolConfig {
  name: string
  tag: string
  docs?: string
  special?: 'claude'
  steps: ToolStep[]
}

/** Sidebar label key of each tool. */
const TOOL_NAME_KEYS: Record<ToolKey, string> = {
  claudecode: 'heading.connectAi.toolNames.claudeCode',
  chatgpt: 'heading.connectAi.toolNames.chatgpt',
  codex: 'heading.connectAi.toolNames.codex',
  claude: 'heading.connectAi.toolNames.claude',
  cursor: 'heading.connectAi.toolNames.cursor',
  windsurf: 'heading.connectAi.toolNames.windsurf',
  vscode: 'heading.connectAi.toolNames.vscode',
  other: 'heading.connectAi.toolNames.other',
}

/** English defaults for the names that have no key in the backend file yet. */
const TOOL_NAME_DEFAULTS: Partial<Record<ToolKey, string>> = {
  claudecode: 'Claude Code',
  codex: 'Codex',
}

/** Tab label of a tool inside its tile. The two app variants say "app", the terminal tools use their own name. */
export function variantLabel (t: Translate, key: ToolKey): string {
  if (key === 'claude') {
    return t('heading.connectAi.variant.claudeApp', { defaultValue: 'Claude App' })
  }
  if (key === 'chatgpt') {
    return t('heading.connectAi.variant.chatgptApp', { defaultValue: 'ChatGPT App' })
  }

  return t(TOOL_NAME_KEYS[key], { defaultValue: TOOL_NAME_DEFAULTS[key] ?? key })
}

const TILE_TEXT_DEFAULTS: Record<ToolGroupKey, string> = {
  claude: 'Claude App or Claude Code',
  chatgpt: 'ChatGPT App or Codex',
  cursor: 'AI Code Editor',
  vscode: 'GitHub Copilot in VS Code',
  windsurf: 'AI Code Editor',
  other: 'Any Tool That Supports MCP',
}

/** The short line under the name of a tile. */
export function tileText (t: Translate, groupKey: ToolGroupKey): string {
  return t(`heading.connectAi.tiles.${groupKey}`, { defaultValue: TILE_TEXT_DEFAULTS[groupKey] })
}

const MANAGE_LABEL_KEYS: Record<ManageKey, string> = {
  'tokens': 'heading.connectAi.tool.mcpUrlTokens',
  'capabilities': 'heading.connectAi.capabilities',
  'activity-log': 'heading.connectAi.activityLog',
}

export interface NavItem {
  key: ViewKey
  label: string
}

/** The three "Manage" entries. */
export function manageNavItems (t: Translate): Array<NavItem & { key: ManageKey }> {
  return MANAGE_KEYS.map(key => ({ key, label: t(MANAGE_LABEL_KEYS[key]) }))
}

/**
 * Docs URLs and snippets are hard-coded in legacy on purpose (not translated), and
 * the `icon` field is dropped: nothing renders it. `url` is the MCP URL (`mcp-url.ts`).
 */
export function connectAiTools (t: Translate, url: string): Record<ToolKey, ToolConfig> {
  return {
    claudecode: {
      name: t('heading.connectAi.toolNames.claudeCode'),
      tag: t('heading.connectAi.tags.claudeCode'),
      docs: 'https://code.claude.com/docs/en/mcp',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        {
          kind: 'code',
          title: t('heading.connectAi.steps.claudeCode.run'),
          code: `claude mcp add --transport http panelalpha \\\n  ${url} \\\n  --header "Authorization: Bearer YOUR_TOKEN"`,
        },
        { kind: 'text', title: t('heading.connectAi.instructions.verify'), body: t('heading.connectAi.instructions.verifyRestart') },
      ],
    },
    chatgpt: {
      name: t('heading.connectAi.toolNames.chatgpt'),
      tag: t('heading.connectAi.tags.chatgpt'),
      docs: 'https://developers.openai.com/apps-sdk/deploy/connect-chatgpt',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        { kind: 'text', title: t('heading.connectAi.steps.chatgpt.createConnector'), body: t('heading.connectAi.instructions.chatgpt.createConnector') },
        { kind: 'url', title: t('heading.connectAi.instructions.chatgpt.pasteUrl') },
        { kind: 'text', title: t('heading.connectAi.steps.chatgpt.setAuthTitle'), body: t('heading.connectAi.instructions.chatgpt.setAuth') },
        { kind: 'text', title: t('heading.connectAi.steps.chatgpt.createConnector2Title'), body: t('heading.connectAi.instructions.chatgpt.createConnector2') },
      ],
    },
    codex: {
      name: t('heading.connectAi.toolNames.codex'),
      tag: t('heading.connectAi.tags.codex'),
      docs: 'https://developers.openai.com/codex/mcp',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        {
          kind: 'code',
          title: t('heading.connectAi.instructions.codex.step1'),
          code: `# ~/.codex/config.toml\n[mcp_servers.panelalpha]\nurl = "${url}"\nhttp_headers = { "Authorization" = "Bearer YOUR_TOKEN" }`,
        },
        { kind: 'text', title: t('heading.connectAi.instructions.verify'), body: t('heading.connectAi.instructions.codex.verify') },
      ],
    },
    claude: {
      name: t('heading.connectAi.toolNames.claude'),
      tag: t('heading.connectAi.tags.claude'),
      special: 'claude',
      steps: [],
    },
    cursor: {
      name: t('heading.connectAi.toolNames.cursor'),
      tag: t('heading.connectAi.tags.cursor'),
      docs: 'https://cursor.com/docs/mcp',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        { kind: 'text', title: t('heading.connectAi.steps.cursor.openConfig'), body: t('heading.connectAi.steps.cursor.openConfigBody') },
        {
          kind: 'code',
          title: t('heading.connectAi.steps.addPanelAlpha'),
          code: `{\n  "mcpServers": {\n    "panelalpha": {\n      "url": "${url}",\n      "headers": {\n        "Authorization": "Bearer YOUR_TOKEN"\n      }\n    }\n  }\n}`,
        },
        { kind: 'text', title: t('heading.connectAi.steps.saveVerify'), body: t('heading.connectAi.instructions.verifyCursor') },
      ],
    },
    windsurf: {
      name: t('heading.connectAi.toolNames.windsurf'),
      tag: t('heading.connectAi.tags.windsurf'),
      docs: 'https://docs.devin.ai/windsurf/plugins/cascade/mcp',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        { kind: 'text', title: t('heading.connectAi.steps.windsurf.openRaw'), body: t('heading.connectAi.steps.windsurf.openRawBody') },
        {
          kind: 'code',
          title: t('heading.connectAi.steps.addPanelAlpha'),
          code: `{\n  "mcpServers": {\n    "panelalpha": {\n      "serverUrl": "${url}",\n      "headers": {\n        "Authorization": "Bearer YOUR_TOKEN"\n      }\n    }\n  }\n}`,
        },
        { kind: 'text', title: t('heading.connectAi.steps.saveVerify'), body: t('heading.connectAi.instructions.verifyRestart') },
      ],
    },
    vscode: {
      name: t('heading.connectAi.toolNames.vscode'),
      tag: t('heading.connectAi.tags.vscode'),
      docs: 'https://code.visualstudio.com/docs/agent-customization/mcp-servers',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        { kind: 'text', title: t('heading.connectAi.steps.vscode.addServer'), body: t('heading.connectAi.steps.vscode.addServerBody') },
        {
          kind: 'code',
          title: t('heading.connectAi.steps.vscode.useConfig'),
          code: `{\n  "servers": {\n    "panelalpha": {\n      "type": "http",\n      "url": "${url}",\n      "headers": {\n        "Authorization": "Bearer YOUR_TOKEN"\n      }\n    }\n  }\n}`,
        },
        { kind: 'text', title: t('heading.connectAi.instructions.verify'), body: t('heading.connectAi.instructions.verifyVscode') },
      ],
    },
    other: {
      name: t('heading.connectAi.toolNames.other'),
      tag: t('heading.connectAi.tags.other'),
      docs: 'https://modelcontextprotocol.io/specification/draft/basic/authorization',
      steps: [
        { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
        { kind: 'text', title: t('heading.connectAi.steps.other.addServer'), body: t('heading.connectAi.instructions.other.addServer') },
        { kind: 'url', title: t('heading.connectAi.instructions.other.pasteUrl') },
        { kind: 'code', title: t('heading.connectAi.steps.other.authHeader'), code: 'Authorization: Bearer YOUR_TOKEN' },
      ],
    },
  }
}

/**
 * "One-click connect" on the Community panel, which is the OAuth authorization server of its own `/mcp` (Laravel
 * Passport): the tool needs only the address and opens the panel to sign in and approve. `steps` reuse the manual
 * steps' kinds. Paid panels keep the "Coming soon" badge.
 */
export interface OAuthConnect {
  steps: ToolStep[]
  /** A link that opens the tool with the server filled in; `steps` are then the way by hand, under `stepsTitle`. */
  connect?: { label: string, hint: string, href: string }
  stepsTitle?: string
}

/** My Account's API tab, where the Community panel's owner turns MCP on and manages the MCP tokens (the default token tab). */
export const ACCOUNT_MCP_TOKENS = { name: 'my-account', query: { tab: 'api' } } as const

/** The name the server is added under in every tool. */
const SERVER_NAME = 'panelalpha'

/** Claude's "Add custom connector" dialog with the name and the server URL filled in. */
export function claudeConnectorUrl (url: string): string {
  return `https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=PanelAlpha&connectorUrl=${encodeURIComponent(url)}`
}

/** The common `mcpServers` configuration with the address and a token in the Authorization header. */
export function tokenConfig (url: string): string {
  return JSON.stringify({ mcpServers: { [SERVER_NAME]: { url, headers: { Authorization: 'Bearer YOUR_TOKEN' } } } }, null, 2)
}

/** Cursor's `mcp.json` with the address only: Cursor signs in with OAuth. */
export function cursorOAuthConfig (url: string): string {
  return JSON.stringify({ mcpServers: { [SERVER_NAME]: { url } } }, null, 2)
}

/** VS Code's `code --add-mcp` with the address only. */
export function vscodeAddCommand (url: string): string {
  return `code --add-mcp '${JSON.stringify({ name: SERVER_NAME, type: 'http', url })}'`
}

/** VS Code's `.vscode/mcp.json` with the address only. */
export function vscodeOAuthConfig (url: string): string {
  return JSON.stringify({ servers: { [SERVER_NAME]: { type: 'http', url } } }, null, 2)
}

/** The token way, for every tool: create a token, then paste the `mcpServers` configuration. */
export function tokenFallbackSteps (t: Translate, url: string): ToolStep[] {
  return [
    { kind: 'token', title: t('heading.connectAi.tool.generateToken') },
    { kind: 'code', title: t('heading.connectAi.oauth.options.configTitle'), code: tokenConfig(url) },
  ]
}

export function oauthConnect (t: Translate, url: string): Record<ToolKey, OAuthConnect> {
  const approve: ToolStep = { kind: 'text', title: t('heading.connectAi.oauth.approveTitle'), body: t('heading.connectAi.oauth.approveBody') }
  const pasteUrl: ToolStep = { kind: 'url', title: t('heading.connectAi.instructions.other.pasteUrl') }
  const urlOnly: OAuthConnect = {
    steps: [
      pasteUrl,
      { kind: 'text', title: t('heading.connectAi.oauth.otherTitle'), body: t('heading.connectAi.oauth.otherBody') },
    ],
  }

  return {
    claudecode: {
      steps: [
        { kind: 'code', title: t('heading.connectAi.oauth.claudeCode.run'), code: `claude mcp add --transport http ${SERVER_NAME} ${url}` },
        { kind: 'text', title: t('heading.connectAi.oauth.signInTitle'), body: t('heading.connectAi.oauth.claudeCode.signIn') },
      ],
    },
    chatgpt: {
      steps: [
        { kind: 'text', title: t('heading.connectAi.steps.chatgpt.createConnector'), body: t('heading.connectAi.instructions.chatgpt.createConnector') },
        pasteUrl,
        { kind: 'text', title: t('heading.connectAi.steps.chatgpt.setAuthTitle'), body: t('heading.connectAi.oauth.chatgpt.setAuth') },
      ],
    },
    codex: {
      steps: [
        { kind: 'code', title: t('heading.connectAi.instructions.codex.step1'), code: `codex mcp add ${SERVER_NAME} --url ${url}` },
        { kind: 'code', title: t('heading.connectAi.oauth.signInTitle'), code: `codex mcp login ${SERVER_NAME}` },
      ],
    },
    claude: {
      connect: {
        label: t('heading.connectAi.oauth.claude.connectButton'),
        hint: t('heading.connectAi.oauth.claude.connectHint'),
        href: claudeConnectorUrl(url),
      },
      stepsTitle: t('heading.connectAi.oauth.claude.byHandTitle'),
      steps: [
        { kind: 'text', title: t('heading.connectAi.oauth.claude.addTitle'), body: t('heading.connectAi.oauth.claude.addBody') },
        pasteUrl,
        { kind: 'text', title: t('heading.connectAi.oauth.approveTitle'), body: t('heading.connectAi.oauth.claude.approveBody') },
      ],
    },
    cursor: {
      steps: [
        { kind: 'text', title: t('heading.connectAi.oauth.cursor.addTitle'), body: t('heading.connectAi.oauth.cursor.addBody') },
        { kind: 'code', title: t('heading.connectAi.steps.addPanelAlpha'), code: cursorOAuthConfig(url) },
        { kind: 'text', title: t('heading.connectAi.oauth.signInTitle'), body: t('heading.connectAi.oauth.cursor.signIn') },
        approve,
      ],
    },
    windsurf: urlOnly,
    vscode: {
      steps: [
        {
          kind: 'code',
          title: t('heading.connectAi.oauth.vscode.addTitle'),
          code: vscodeAddCommand(url),
          or: { body: t('heading.connectAi.oauth.vscode.orConfig'), code: vscodeOAuthConfig(url) },
        },
        { kind: 'text', title: t('heading.connectAi.oauth.vscode.startTitle'), body: t('heading.connectAi.oauth.vscode.startBody') },
        approve,
      ],
    },
    other: {
      steps: [
        { kind: 'text', title: t('heading.connectAi.steps.other.addServer'), body: t('heading.connectAi.instructions.other.addServer') },
        pasteUrl,
        approve,
      ],
    },
  }
}
