import type { ApiAccessLevel } from './api-access.api'
import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'

/** The damage an MCP command or a REST operation can do, the same groups in every picker. */
export type RiskGroup = 'read' | 'create' | 'update' | 'delete' | 'secret' | 'other'

export type RiskLevel = 'safe' | 'medium' | 'high' | 'unclassified'

/** The order the groups are shown in, safest first, the unknown last. */
export const RISK_GROUPS: readonly RiskGroup[] = ['read', 'create', 'update', 'delete', 'secret', 'other']

const LEVELS: Record<RiskGroup, RiskLevel> = {
  read: 'safe',
  create: 'medium',
  update: 'medium',
  delete: 'high',
  secret: 'high',
  other: 'unclassified',
}

const STATUSES: Record<RiskGroup, StatusLabelStatus> = {
  read: 'success',
  create: 'info',
  update: 'warning',
  delete: 'error',
  secret: 'error',
  other: 'gray',
}

const DELETE_WORDS = new Set(['delete', 'remove', 'destroy', 'purge', 'unset', 'uninstall', 'drop', 'wipe'])
const CREATE_WORDS = new Set(['create', 'add', 'install', 'clone', 'import', 'generate', 'issue', 'upload', 'register'])
const UPDATE_WORDS = new Set(['update', 'set', 'edit', 'change', 'rename', 'enable', 'disable', 'toggle', 'configure', 'move', 'reset', 'replace'])

/** What the classification reads from a catalog row; `method` is absent on an MCP command of an older Engine. */
export interface RiskInput {
  name: string
  method?: string | null
  access: ApiAccessLevel
  deletes: boolean
}

function nameHas (name: string, words: ReadonlySet<string>): boolean {
  return name.toLowerCase().split(/[^a-z0-9]+/).some(word => words.has(word))
}

/** The group by the HTTP method, the access level and the delete flag; without a method, by the verbs in the name. */
export function riskGroup (row: RiskInput): RiskGroup {
  const method = row.method?.toUpperCase() ?? null
  if (row.deletes || method === 'DELETE' || (method === null && nameHas(row.name, DELETE_WORDS))) {
    return 'delete'
  }
  if (row.access === 'secret') {
    return 'secret'
  }
  if (method === 'POST' || (method === null && nameHas(row.name, CREATE_WORDS))) {
    return 'create'
  }
  if (method === 'PUT' || method === 'PATCH' || (method === null && nameHas(row.name, UPDATE_WORDS))) {
    return 'update'
  }
  if (method === 'GET' || method === 'HEAD' || row.access === 'read') {
    return 'read'
  }
  return 'other'
}

export function riskLevel (group: RiskGroup): RiskLevel {
  return LEVELS[group]
}

export function riskStatus (group: RiskGroup): StatusLabelStatus {
  return STATUSES[group]
}

/** The translation key part of a command name or an operation key: lower case, every run of other characters one `_`. */
export function labelSlug (value: string): string {
  return value.toLowerCase().replaceAll(/[^a-z0-9]+/g, '_').replaceAll(/^_+|_+$/g, '')
}

/** A readable name when neither a translation nor the Engine's summary exists: `project_list` is "Project list". */
export function humanise (value: string): string {
  const words = value.replaceAll(/\{[^}]*\}/g, ' ').split(/[^A-Z0-9]+/i).filter(word => word !== '').map(word => word.toLowerCase())
  const text = words.join(' ')
  return text === '' ? value : text.charAt(0).toUpperCase() + text.slice(1)
}

export function toolLabelKey (name: string): string {
  return `apiAccess.tools.${labelSlug(name)}`
}

export function operationLabelKey (key: string): string {
  return `apiAccess.operations.${labelSlug(key)}`
}

export interface RiskSection<T> {
  risk: RiskGroup
  items: T[]
}

/** The items under their risk group, the groups in `RISK_GROUPS` order, each keeping the given order; an empty group is left out. */
export function groupByRisk<T extends { risk: RiskGroup }> (items: readonly T[]): RiskSection<T>[] {
  return RISK_GROUPS
    .map(risk => ({ risk, items: items.filter(item => item.risk === risk) }))
    .filter(section => section.items.length > 0)
}
