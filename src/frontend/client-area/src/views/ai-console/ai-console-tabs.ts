import type { LocationQuery } from 'vue-router'

// The tabs of an open AI Console conversation (Chat, Activity, Files, Permissions) and the `?tab=` query that keeps the open one across a refresh.

export const AI_CONSOLE_TABS = ['chat', 'activity', 'files', 'permissions'] as const

export type AiConsoleTab = typeof AI_CONSOLE_TABS[number]

export const DEFAULT_TAB: AiConsoleTab = 'chat'

function isTab (value: unknown): value is AiConsoleTab {
  return (AI_CONSOLE_TABS as readonly unknown[]).includes(value)
}

/** The tab the query names; Chat for none, an unknown one, or a new chat (only the conversation has the other tabs). */
export function tabFromQuery (query: LocationQuery, conversation: boolean): AiConsoleTab {
  const value = Array.isArray(query.tab) ? query.tab[0] : query.tab
  return conversation && isTab(value) ? value : DEFAULT_TAB
}

/** The query with the tab: Chat, the default, leaves `tab` out. */
export function queryWithTab (query: LocationQuery, tab: AiConsoleTab): LocationQuery {
  const next: LocationQuery = { ...query }
  if (tab === DEFAULT_TAB) {
    delete next.tab
  } else {
    next.tab = tab
  }
  return next
}
