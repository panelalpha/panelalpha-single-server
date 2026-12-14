import type { ApiAccessLevel, McpCommand, RestOperation } from './api-access.api'
import type { Translate } from '@/shared/i18n/translate'
import { humanise, operationLabelKey, type RiskGroup, riskGroup, toolLabelKey } from './risk-groups'

/** One row of the picker: an MCP command or a REST operation with its risk group and the translation key of its label. */
export interface PickerItem {
  key: string
  group: string
  labelKey: string
  summary?: string
  method?: string
  access: ApiAccessLevel
  deletes: boolean
  risk: RiskGroup
}

export type GroupState = 'all' | 'some' | 'none'

export type ApiTokenStatus = 'active' | 'revoked' | 'expired'

/** The expiry choices of a new token, shortest first; `never` is sent as `null`. */
export const EXPIRY_CHOICES = ['30d', '90d', '365d', 'never'] as const

export type ExpiryChoice = typeof EXPIRY_CHOICES[number]

export const DEFAULT_EXPIRY: ExpiryChoice = '90d'

const FALLBACK_EXAMPLE_PATH = '/projects'

function summaryOf (summary: string | null | undefined): { summary?: string } {
  const text = summary?.trim() ?? ''
  return text === '' ? {} : { summary: text }
}

export function commandItems (commands: readonly McpCommand[]): PickerItem[] {
  return commands.map(command => ({
    key: command.name,
    group: command.toolset,
    labelKey: toolLabelKey(command.name),
    ...summaryOf(command.summary),
    ...(command.method ? { method: command.method.toUpperCase() } : {}),
    access: command.access,
    deletes: command.deletes,
    risk: riskGroup(command),
  }))
}

export function operationItems (operations: readonly RestOperation[]): PickerItem[] {
  return operations.map(operation => ({
    key: operation.key,
    group: operation.group,
    labelKey: operationLabelKey(operation.key),
    ...summaryOf(operation.summary),
    method: operation.method.toUpperCase(),
    access: operation.access,
    deletes: operation.deletes,
    risk: riskGroup({ name: operation.path, method: operation.method, access: operation.access, deletes: operation.deletes }),
  }))
}

/** The translated label, else the Engine's summary, else the humanised name. */
export function itemLabel (item: PickerItem, t: Translate): string {
  return t(item.labelKey, { defaultValue: item.summary ?? humanise(item.key) })
}

/** Alphabetical by label, then by key. */
export function alphabetical<T extends { key: string, label: string }> (rows: readonly T[]): T[] {
  // eslint-disable-next-line unicorn/no-array-sort -- `toSorted` is not in the app tsconfig lib (es2022); the spread is already a copy
  return [...rows].sort((a, b) => a.label.localeCompare(b.label) || a.key.localeCompare(b.key))
}

/** Case-insensitive match on the name or the description (label, summary, key, group); an empty term matches everything. */
export function matchesTerm (item: PickerItem, label: string, term: string): boolean {
  const needle = term.trim().toLocaleLowerCase()
  if (needle === '') {
    return true
  }
  return [item.key, label, item.summary ?? '', item.group].some(value => value.toLocaleLowerCase().includes(needle))
}

export function groupState (keys: readonly string[], selected: ReadonlySet<string>): GroupState {
  const count = keys.filter(key => selected.has(key)).length
  if (count === 0) {
    return 'none'
  }
  return count === keys.length ? 'all' : 'some'
}

/** `selected` with `keys` added or taken out, without duplicates. */
export function toggleKeys (selected: readonly string[], keys: readonly string[], on: boolean): string[] {
  if (!on) {
    const removed = new Set(keys)
    return selected.filter(key => !removed.has(key))
  }
  const next = [...selected]
  for (const key of keys) {
    if (!next.includes(key)) {
      next.push(key)
    }
  }
  return next
}

/** Where a picker starts: every offered item for `null`, else the token's keys still offered. */
export function initialSelection (granted: readonly string[] | null, offered: readonly PickerItem[]): string[] {
  if (granted === null) {
    return offered.map(item => item.key)
  }
  const keys = new Set(granted)
  return offered.filter(item => keys.has(item.key)).map(item => item.key)
}

/** What is sent: `null` for everything, else the picked keys still offered, in the Engine's order. */
export function selectionPayload (everything: boolean, selected: readonly string[], offered: readonly PickerItem[]): string[] | null {
  if (everything) {
    return null
  }
  const keys = new Set(selected)
  return offered.filter(item => keys.has(item.key)).map(item => item.key)
}

/** Two lists are the same choice when both are `null` or hold the same keys. */
export function sameSelection (a: readonly string[] | null, b: readonly string[] | null): boolean {
  if (a === null || b === null) {
    return a === b
  }
  const keys = new Set(a)
  return keys.size === new Set(b).size && b.every(key => keys.has(key))
}

export function tokenStatus (token: { revoked_at: string | null, expires_at: string | null }, now: Date = new Date()): ApiTokenStatus {
  if (token.revoked_at) {
    return 'revoked'
  }
  if (token.expires_at && new Date(token.expires_at).getTime() <= now.getTime()) {
    return 'expired'
  }
  return 'active'
}

/** A path of an operation the token may call without parameters, for the example; `/projects` when none is known. */
export function examplePath (routes: readonly string[] | null, operations: readonly RestOperation[]): string {
  const allowed = routes === null ? null : new Set(routes)
  const candidates = operations.filter(operation => operation.method.toUpperCase() === 'GET'
    && !operation.path.includes('{')
    && (allowed === null || allowed.has(operation.key)))
  return candidates.find(operation => operation.path === FALLBACK_EXAMPLE_PATH)?.path ?? candidates[0]?.path ?? FALLBACK_EXAMPLE_PATH
}

export function expiresIn (choice: ExpiryChoice): string | null {
  return choice === 'never' ? null : choice
}

export function curlExample (baseUrl: string, token: string, path: string): string {
  return `curl -H "Authorization: Bearer ${token}" ${baseUrl.replace(/\/+$/, '')}${path}`
}

/** Claude Code's command that adds the panel's MCP server with the token. */
export function mcpAddExample (url: string, token: string): string {
  return `claude mcp add --transport http panelalpha ${url} --header "Authorization: Bearer ${token}"`
}
