// Pure layout logic of the AI Console page (`AiConsoleView.vue`).

/** The console card is never shorter than this (a short window scrolls the page instead). */
export const MIN_CONSOLE_HEIGHT = 440
/** Room left under the card in the window, like the gap other pages keep above the shell footer. */
export const CONSOLE_BOTTOM_GAP = 24
/** On a phone the shell floats its Add New button 16px over the bottom of the window: the composer stays above it. */
export const MOBILE_BOTTOM_GAP = 76

/**
 * The height of the console card whose top is `top` px from the top of the document: it reaches the bottom of the window, less the
 * gap (`MOBILE_BOTTOM_GAP` on a phone).
 */
export function consoleHeight (top: number, windowHeight: number, mobile = false): number {
  const gap = mobile ? MOBILE_BOTTOM_GAP : CONSOLE_BOTTOM_GAP
  return Math.max(MIN_CONSOLE_HEIGHT, Math.round(windowHeight - top - gap))
}

/** Where the console's model is set (Settings > AI Console, a single-user panel): the menu's "Model settings" and "Set up model". */
export const AI_CONSOLE_SETTINGS = { path: '/settings', query: { tab: 'ai-console' } } as const
