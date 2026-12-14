import { describe, expect, it } from 'vitest'
import { hubBenefits } from './hub-benefits'

const KEYS = ['login', 'social', 'secure', 'go']

describe('hubBenefits', () => {
  it('returns the four benefits in order with the English texts and hints when the keys are missing', () => {
    const items = hubBenefits((_key, options) => String(options?.defaultValue))
    expect(items).toEqual([
      {
        text: 'One login for all your servers',
        hint: 'Use the same Hub account to sign in to every server connected to Hub. You do not need a separate password for each panel.',
      },
      {
        text: 'Sign in with GitHub or Google',
        hint: 'Sign in to Hub with your GitHub or Google account. You can also use your email address and password.',
      },
      {
        text: 'Two-step verification for your account',
        hint: 'Your account is stored in PanelAlpha Hub, not on this server. If two-step verification is enabled, Hub asks for a code from your authenticator app when you sign in.',
      },
      {
        text: 'Quick install apps from PanelAlpha GO!',
        hint: 'PanelAlpha GO! is a catalog of verified apps. Apps from the catalog can be installed only on servers connected to Hub.',
      },
    ])
  })

  it('asks for setup.wizard.connect.card.points.<key>.text and .hint', () => {
    const items = hubBenefits(key => key)
    expect(items).toEqual(KEYS.map(key => ({
      text: `setup.wizard.connect.card.points.${key}.text`,
      hint: `setup.wizard.connect.card.points.${key}.hint`,
    })))
  })
})
