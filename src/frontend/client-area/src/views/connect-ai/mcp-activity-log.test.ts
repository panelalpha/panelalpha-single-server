import { describe, expect, it } from 'vitest'
import { LOG_HEADERS, logPages, logToolLabel, showLogsFooter } from './mcp-activity-log'

describe('mcp-activity-log', () => {
  it('has the four legacy columns, none sortable, status right-aligned', () => {
    expect(LOG_HEADERS.map(header => header.value)).toEqual(['created_at', 'token_name', 'tool', 'status'])
    expect(LOG_HEADERS.some(header => header.sortable)).toBe(false)
    expect(LOG_HEADERS.map(header => header.align)).toEqual([undefined, undefined, undefined, 'end'])
  })

  it('counts pages of 10, at least one', () => {
    expect(logPages(0)).toBe(1)
    expect(logPages(10)).toBe(1)
    expect(logPages(11)).toBe(2)
    expect(logPages(25)).toBe(3)
  })

  it('hides the footer for a single page', () => {
    expect(showLogsFooter(1)).toBe(false)
    expect(showLogsFooter(3)).toBe(true)
  })

  it('labels a tool, and a call refused before it named one with a dash', () => {
    const t = (key: string, options?: Record<string, unknown>): string => `${key}|${String(options?.defaultValue)}`
    expect(logToolLabel('project_list', t)).toBe('apiAccess.tools.project_list|Project list')
    expect(logToolLabel(null, t)).toBe('—')
  })
})
