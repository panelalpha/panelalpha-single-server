import type { LocationQuery } from 'vue-router'

/** My Account's tabs in order: Personal Information, Active Devices, and API where `/home` offers it (`account_api`). */
export function accountTabs (api: boolean): readonly string[] {
  return api ? ['user', 'devices', 'api'] : ['user', 'devices']
}

/** `?tab=<name>` opens that tab when the page has it, else Personal Information. */
export function accountTabIndex (tab: unknown, tabs: readonly string[]): number {
  const name = Array.isArray(tab) ? tab[0] : tab
  return Math.max(tabs.indexOf(name as string), 0)
}

/**
 * The query that puts the open tab into the URL (Personal Information is the default: no `tab`), the rest kept but the API tab's own
 * list (`tokens`), which goes with that tab. `null` when the URL already says so.
 */
export function accountTabQuery (index: number, query: LocationQuery, tabs: readonly string[]): LocationQuery | null {
  const tab = index === 0 ? undefined : tabs[index]
  const next = { ...query }
  if (tab) {
    next.tab = tab
  } else {
    delete next.tab
  }
  if (tab !== 'api') {
    delete next.tokens
  }
  return next.tab === query.tab && next.tokens === query.tokens ? null : next
}
