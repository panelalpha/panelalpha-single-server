// The English labels of the MCP commands and REST operations (`apiAccess.tools.<slug>`, `apiAccess.operations.<slug>` in the
// client-area translation.json), built from a dump of the Engine catalog: the Engine's summary, else the humanised name. The slug and
// the humanised name are the ones `src/entities/api-access/risk-groups.ts` uses; `tool-labels.test.ts` keeps the two in step.

export interface CatalogDump {
  mcp: ReadonlyArray<{ name: string, summary?: string | null }>
  rest: ReadonlyArray<{ key: string, summary?: string | null }>
}

export type Labels = Record<string, string>

export interface Translation {
  [key: string]: unknown
  apiAccess?: Record<string, unknown>
}

export interface MergeResult {
  translation: Translation
  added: number
  changed: number
  removed: number
}

export function labelSlug (value: string): string {
  return value.toLowerCase().replaceAll(/[^a-z0-9]+/g, '_').replaceAll(/^_+|_+$/g, '')
}

export function humanise (value: string): string {
  const words = value.replaceAll(/\{[^}]*\}/g, ' ').split(/[^A-Z0-9]+/i).filter(word => word !== '').map(word => word.toLowerCase())
  const text = words.join(' ')
  return text === '' ? value : text.charAt(0).toUpperCase() + text.slice(1)
}

function labelOf (name: string, summary: string | null | undefined): string {
  const text = summary?.trim() ?? ''
  return text === '' ? humanise(name) : text
}

function sorted (labels: Labels): Labels {
  return Object.fromEntries(Object.entries(labels).toSorted(([a], [b]) => a.localeCompare(b)))
}

function collect<T> (rows: readonly T[], name: (row: T) => string, summary: (row: T) => string | null | undefined): Labels {
  const labels: Labels = {}
  for (const row of rows) {
    const slug = labelSlug(name(row))
    if (slug in labels) {
      throw new Error(`Two catalog entries share the label key "${slug}" (${name(row)}).`)
    }
    labels[slug] = labelOf(name(row), summary(row))
  }
  return sorted(labels)
}

export function toolLabels (dump: CatalogDump): Labels {
  return collect(dump.mcp, row => row.name, row => row.summary)
}

export function operationLabels (dump: CatalogDump): Labels {
  return collect(dump.rest, row => row.key, row => row.summary)
}

function count (before: Labels, after: Labels): { added: number, changed: number, removed: number } {
  const keys = Object.keys(after)
  return {
    added: keys.filter(key => !(key in before)).length,
    changed: keys.filter(key => key in before && before[key] !== after[key]).length,
    removed: Object.keys(before).filter(key => !(key in after)).length,
  }
}

/**
 * The translation with `apiAccess.tools` and `apiAccess.operations` set from the dump, every other key untouched. Without `prune`
 * a label the dump no longer has stays (an older Engine may still serve it).
 */
export function mergeLabels (translation: Translation, dump: CatalogDump, prune = false): MergeResult {
  const apiAccess = { ...translation.apiAccess }
  const oldTools = (apiAccess.tools ?? {}) as Labels
  const oldOperations = (apiAccess.operations ?? {}) as Labels
  const tools = sorted(prune ? toolLabels(dump) : { ...oldTools, ...toolLabels(dump) })
  const operations = sorted(prune ? operationLabels(dump) : { ...oldOperations, ...operationLabels(dump) })
  const a = count(oldTools, tools)
  const b = count(oldOperations, operations)
  apiAccess.tools = tools
  apiAccess.operations = operations
  return {
    translation: { ...translation, apiAccess },
    added: a.added + b.added,
    changed: a.changed + b.changed,
    removed: a.removed + b.removed,
  }
}

/** The file as the repository keeps it: four spaces, UTF-8 as is, a final newline. */
export function formatTranslation (translation: Translation): string {
  return `${JSON.stringify(translation, null, 4)}\n`
}
