import type { ProPlan } from '@/shared/pro-features/pro-features'

/**
 * One line of a check list: a text, a bold title with a text, a text with a hint (shown in a tooltip behind an (i) button), or a text with
 * a small plan tag after it (the License points). The tag reads the plan name and takes the plan's colors.
 */
export type FeatureCheckItem = string | { title: string, text: string } | { text: string, hint: string } | { text: string, plan: ProPlan }

/**
 * Splits a text at its last whitespace that has a character after it. `head` is the text up to and including that whitespace,
 * `last` is the rest (the last word). A text without such whitespace is all `last`. `head + last` is always the text.
 */
export function splitLastWord (text: string): { head: string, last: string } {
  const match = /^([\s\S]*\s)(\S[\s\S]*)$/.exec(text)
  if (!match) {
    return { head: '', last: text }
  }
  return { head: match[1]!, last: match[2]! }
}
