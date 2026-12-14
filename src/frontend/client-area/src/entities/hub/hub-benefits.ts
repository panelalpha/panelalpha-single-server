import type { Translate } from '@/shared/i18n/translate'

// The benefits of the Hub with the hint of each one (the (i) tooltip): the wizard card uses them now, the Hub popover of the navbar
// later. The keys are new, so every `t()` call carries the English text as `defaultValue`.
export const HUB_BENEFITS = {
  login: {
    text: 'One login for all your servers',
    hint: 'Use the same Hub account to sign in to every server connected to Hub. You do not need a separate password for each panel.',
  },
  social: {
    text: 'Sign in with GitHub or Google',
    hint: 'Sign in to Hub with your GitHub or Google account. You can also use your email address and password.',
  },
  secure: {
    text: 'Two-step verification for your account',
    hint: 'Your account is stored in PanelAlpha Hub, not on this server. If two-step verification is enabled, Hub asks for a code from your authenticator app when you sign in.',
  },
  go: {
    text: 'Quick install apps from PanelAlpha GO!',
    hint: 'PanelAlpha GO! is a catalog of verified apps. Apps from the catalog can be installed only on servers connected to Hub.',
  },
}

/** The benefits in the order of the card, translated. */
export function hubBenefits (t: Translate): Array<{ text: string, hint: string }> {
  return (Object.keys(HUB_BENEFITS) as Array<keyof typeof HUB_BENEFITS>).map(key => ({
    text: t(`setup.wizard.connect.card.points.${key}.text`, { defaultValue: HUB_BENEFITS[key].text }),
    hint: t(`setup.wizard.connect.card.points.${key}.hint`, { defaultValue: HUB_BENEFITS[key].hint }),
  }))
}
