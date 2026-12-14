// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(resolve(__dirname, 'OnboardingChooseDomainModal.vue'), 'utf8')

describe('OnboardingChooseDomainModal: the free subdomain on a phone', () => {
  // At 375px the subdomain field, the dot and the base-domain select must not share one row, which cuts both halves of the
  // address to 3-4 characters.
  it('puts its own class on the subdomain row', () => {
    expect(source).toMatch(/class="d-flex align-center free-domain-row"/)
  })

  it('wraps the row under 550px and gives the select the whole second row', () => {
    const narrow = source.match(/@media \(max-width: 549px\) \{([\s\S]*?)\n {2}\}/)
    expect(narrow).not.toBeNull()
    const rules = narrow![1]
    expect(rules).toMatch(/\.free-domain-row \{\s*flex-wrap: wrap;/)
    expect(rules).toMatch(/\.free-domain-row \.free-domain-name \{\s*flex: 1 1 0;/)
    expect(rules).toMatch(/\.free-domain-row \.v-select \{\s*flex: 1 1 100%;/)
  })
})
