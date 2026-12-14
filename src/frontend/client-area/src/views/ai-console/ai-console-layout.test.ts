import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { AI_CONSOLE_SETTINGS, CONSOLE_BOTTOM_GAP, consoleHeight, MIN_CONSOLE_HEIGHT, MOBILE_BOTTOM_GAP } from './ai-console-layout'

describe('consoleHeight', () => {
  it('fills the window below the thread top, less the bottom gap', () => {
    expect(consoleHeight(250, 900)).toBe(900 - 250 - CONSOLE_BOTTOM_GAP)
    expect(consoleHeight(120.4, 1000)).toBe(Math.round(1000 - 120.4 - CONSOLE_BOTTOM_GAP))
  })

  it('keeps the composer above the floating Add New button on a phone', () => {
    expect(consoleHeight(200, 812, true)).toBe(812 - 200 - MOBILE_BOTTOM_GAP)
  })

  it('never goes below the minimum height on a short window', () => {
    expect(consoleHeight(300, 600)).toBe(MIN_CONSOLE_HEIGHT)
  })
})

describe('AI_CONSOLE_SETTINGS', () => {
  it('opens the AI Console tab of Settings', () => {
    expect(AI_CONSOLE_SETTINGS).toEqual({ path: '/settings', query: { tab: 'ai-console' } })
  })
})

// The rule of one selector in a component's style block (the block from the selector to its closing brace at the line start).
function rule (file: string, selector: string): string {
  const text = readFileSync(join(import.meta.dirname, file), 'utf8')
  const start = text.indexOf(`\n${selector} {`)
  expect(start, `${file}: ${selector}`).toBeGreaterThan(-1)
  return text.slice(start, text.indexOf('\n}', start))
}

describe('the chat on the page', () => {
  it('has no card around the thread: no border, background or rounded box', () => {
    const area = rule('AiConsoleView.vue', '.ai-console')
    expect(area).not.toMatch(/\b(?:border|background|border-radius|box-shadow)\s*:/)
    expect(area).toContain('--ai-console-column: 960px')
  })

  it('gives the messages and the composer the same centred column', () => {
    expect(rule('AiConsoleThread.vue', '.ai-thread__content')).toContain('max-width: var(--ai-console-column, 960px)')
    expect(rule('AiConsoleComposer.vue', '.ai-composer')).toContain('max-width: var(--ai-console-column, 960px)')
    expect(rule('AiConsoleThread.vue', '.ai-thread__scroller')).toContain('scrollbar-gutter: stable both-edges')
  })

  it('keeps prose to a readable line while the tool groups and cards take the column', () => {
    expect(rule('AiConsoleAssistantTurn.vue', '.ai-assistant-turn__text')).toContain('max-width: 80ch')
  })
})
