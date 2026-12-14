// @vitest-environment node
import { resolve } from 'node:path'
import { compile } from 'sass-embedded'
import { describe, expect, it } from 'vitest'

// The DNS record steps (DnsOptions in the domain dialogs) sit in a phone dialog card. With the desktop paddings the list was
// about half the card wide, so these rules give it the card's width below sm.
const css = compile(resolve(__dirname, '_collapse.scss')).css

/** Declarations of the rule whose selector ends with `tail`, inside the below-sm media query. */
function phoneRule (tail: string): string {
  const phone = [...css.matchAll(/@media \(max-width: 767\.98px\) \{([\s\S]*?)\n\}/g)].map(m => m[1]).join('\n')
  const escaped = tail.replace(/[.*+?^${}()|[\]\\]/g, String.raw`\$&`)
  const rule = phone.match(new RegExp(String.raw`\.v-expansion-panels--dns[^{}]*${escaped}\s*\{([^}]*)\}`))
  return rule?.[1] ?? ''
}

describe('DNS record steps in a phone dialog', () => {
  it('pads the open panel 12px at the sides below sm', () => {
    const wrapper = phoneRule('.v-expansion-panel-text__wrapper')
    expect(wrapper).toMatch(/padding-left: 12px;/)
    expect(wrapper).toMatch(/padding-right: 12px;/)
  })

  it('indents the numbered list only 16px below sm', () => {
    expect(phoneRule(' ol')).toMatch(/padding-left: 16px;/)
  })

  it('wraps a long record value inside its box below sm', () => {
    expect(phoneRule(' .well')).toMatch(/overflow-wrap: anywhere;/)
  })
})
