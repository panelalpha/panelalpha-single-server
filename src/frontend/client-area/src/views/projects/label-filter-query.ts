import type { LabelChipItem } from '@/shared/ui/labels/labels.types'

// The projects list filtered by one label, as a link: a project's top bar sends a clicked label here. Legacy passed the label
// as the route's `params.filter`, which vue-router 4 drops (the path has no such param), so the link carries it in the query:
// `label` is the title the list filters by, `label_color` the colour of its chip.

const LABEL_QUERY = 'label'
const LABEL_COLOR_QUERY = 'label_color'

/** The list at `base` filtered by the label, for a `router.push`. */
export function labelFilterLocation (base: string, label: Pick<LabelChipItem, 'title' | 'color'>): { path: string, query: Record<string, string> } {
  const query: Record<string, string> = { [LABEL_QUERY]: label.title }
  if (label.color) {
    query[LABEL_COLOR_QUERY] = label.color
  }
  return { path: base, query }
}

const first = (value: unknown): unknown => Array.isArray(value) ? value[0] : value

/** The label a link asks the list to filter by, or `undefined` without a title. */
export function routeFilterLabel (query: Record<string, unknown>): LabelChipItem | undefined {
  const title = first(query[LABEL_QUERY])
  if (typeof title !== 'string' || title === '') {
    return undefined
  }
  const color = first(query[LABEL_COLOR_QUERY])
  return typeof color === 'string' && color !== '' ? { title, color } : { title }
}

/** The query without the label link, so a reload after the filter is removed does not bring it back. */
export function withoutLabelFilter (query: Record<string, unknown>): Record<string, unknown> {
  return Object.fromEntries(Object.entries(query).filter(([key]) => key !== LABEL_QUERY && key !== LABEL_COLOR_QUERY))
}
