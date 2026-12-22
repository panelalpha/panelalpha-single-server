import type { Translate } from '@/shared/i18n/translate'
import type { LegacySortHeader } from '@/shared/ui/data-iterator/sort-model'
import { humanise, toolLabelKey } from '@/entities/api-access/risk-groups'

/** Nothing sorts, the status column is right-aligned. */
export const LOG_HEADERS: Array<LegacySortHeader & { text: string, align?: 'end' }> = [
  { text: 'heading.connectAi.logTime', value: 'created_at', sortable: false },
  { text: 'heading.connectAi.logToken', value: 'token_name', sortable: false },
  { text: 'heading.connectAi.logTool', value: 'tool', sortable: false },
  { text: 'heading.connectAi.logStatus.title', value: 'status', sortable: false, align: 'end' },
]

/** The API pages by 10 (`ApiActivityLog::PER_PAGE`). */
export const LOGS_PER_PAGE = 10

/** One list style, one size. */
export const POSSIBLE_LOGS_PER_PAGE: number[][] = [[LOGS_PER_PAGE]]

export function logPages (total: number): number {
  return Math.ceil(total / LOGS_PER_PAGE) || 1
}

/** Legacy hides the footer, and the divider above it, for a single page. */
export function showLogsFooter (pages: number): boolean {
  return pages !== 1
}

/** The Tool cell: the tool's translated label; a call refused before it named a tool has none. */
export function logToolLabel (tool: string | null, t: Translate): string {
  return tool ? t(toolLabelKey(tool), { defaultValue: humanise(tool) }) : '—'
}
