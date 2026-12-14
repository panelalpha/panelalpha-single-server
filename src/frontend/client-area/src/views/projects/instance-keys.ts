import type { LegacySortHeader } from '@/shared/ui/data-iterator/sort-model'

/**
 * The table columns and, filtered by `sortable`, the options of the sort dropdown.
 * `text` is a copy key suffix (`form.option.<text>` in the dropdown, `table.header.<text>` in the table header).
 */
export interface InstanceKey extends LegacySortHeader {
  text: string
  groupable?: boolean
  align?: string
  customClass?: string
  isShowed?: boolean
}

/**
 * The Visitors column shows when a listed project has a visitors count. The Engine measures visitors per domain only, so the
 * list (one call per row) has none; a report provider sends them for its projects (`info.visitors.measured`).
 */
export function visitorsColumnShown (items: ReadonlyArray<{ info: { visitors: { measured: boolean } } }>): boolean {
  return items.some(item => item.info.visitors.measured)
}

/** Whether `keys` show the Visitors column (`isShowed` unset or true). */
export function showsVisitors (keys: readonly InstanceKey[]): boolean {
  return keys.some(key => key.value === 'visitors' && key.isShowed !== false)
}

export function buildInstanceKeys (collaborateEnabled: boolean, visitorsShown = true): InstanceKey[] {
  return [
    { text: '', value: 'select', sortable: false },
    { text: 'name', value: 'name', groupable: true, sortable: true, align: 'start', customClass: 'title' },
    { text: 'status', groupable: true, sortable: false, value: 'subInstances[0].status.value' },
    // No per-project visitor count to sort on.
    { text: 'visitors', groupable: true, sortable: false, value: 'visitors', isShowed: visitorsShown },
    { text: 'bandwidth', groupable: true, sortable: true, value: 'bandwidth' },
    { text: 'storage', groupable: true, sortable: true, value: 'storage' },
    { text: 'tags', value: 'tags', sortable: false },
    { text: 'shares', value: 'shares', sortable: false, align: 'center' },
    { text: 'collaborate', value: 'collaborate', sortable: false, align: 'center', isShowed: collaborateEnabled },
    { text: 'newest', value: 'created_at', sortable: true, align: 'center' },
    { text: 'actions', value: 'actions', sortable: false, align: 'end' },
  ]
}
