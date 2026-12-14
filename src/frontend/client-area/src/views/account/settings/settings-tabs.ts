import type { LocationQuery } from 'vue-router'

// The tabs in order; `?tab=<name>` opens one, anything else opens General. AI Console is last and only where the console's model may be
// set here (`can_configure`): the visible tabs are passed in.
export const SETTINGS_TABS: readonly string[] = ['general', 'backups', 'ai-console']

/** The tabs a panel shows: AI Console only with `aiConsole`. */
export function visibleTabs (aiConsole: boolean): readonly string[] {
  return aiConsole ? SETTINGS_TABS : SETTINGS_TABS.filter(name => name !== 'ai-console')
}

export function tabIndex (tab: unknown, tabs: readonly string[] = visibleTabs(false)): number {
  const name = Array.isArray(tab) ? tab[0] : tab
  return Math.max(tabs.indexOf(name as string), 0)
}

/**
 * The query that puts the open tab into the URL (General is the default: no `tab`), keeping the rest of it (`state` / `result`
 * belong to the Hub connection). `null` when the URL already says so: nothing to replace.
 */
export function tabQuery (index: number, query: LocationQuery, tabs: readonly string[] = visibleTabs(false)): LocationQuery | null {
  const tab = index === 0 ? undefined : tabs[index]
  if (query.tab === tab) {
    return null
  }
  const next = { ...query }
  if (tab) {
    next.tab = tab
  } else {
    delete next.tab
  }
  return next
}
