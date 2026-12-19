import type { HomeResponse } from '@/shared/session/session.api'
import { isDemoMode } from '@/shared/session/demo-mode'

// The public demo's own shell (legacy `App.vue`, `Navbar.vue`, `DemoFooter.vue`, `DemoSendFeedbackButton.vue`): a link to the
// PanelAlpha website, a feedback button and a footer with the newsletter and the social links.

export const DEMO_WEBSITE_URL = 'https://www.panelalpha.com/'

export const DEMO_FEEDBACK_MAILTO = `mailto:feedback@panelalpha.com?subject=${encodeURIComponent('PanelAlpha Demo Feedback')}`

/**
 * Mailchimp's own subscribe form, posted in a new tab: legacy's JSONP call ran Mailchimp's script inside the panel.
 * `NEWSLETTER_HONEYPOT` is the list's bot trap, sent empty.
 */
export const DEMO_NEWSLETTER_ACTION = 'https://panelalpha.us5.list-manage.com/subscribe/post?u=0e4b32254c7887ae2458fb3aa&id=8888e0c1c1'

export const NEWSLETTER_HONEYPOT = 'b_0e4b32254c7887ae2458fb3aa_8888e0c1c1'

export const DEMO_SOCIAL_LINKS = [
  { icon: '$twitter', href: 'https://twitter.com/PanelAlpha', label: 'PanelAlpha on X (Twitter)' },
  { icon: '$fb', href: 'https://www.facebook.com/PanelAlpha', label: 'PanelAlpha on Facebook' },
] as const

/** A demo panel: the backend's `DEMO_MODE` (`app.demo_mode`) or a demo build (`VITE_DEMO_MODE`, legacy `VUE_APP_DEMO_MODE`). */
export function isDemoPanel (home: Pick<HomeResponse, 'app'> | null | undefined, demoBuild: boolean = isDemoMode()): boolean {
  return home?.app?.demo_mode === true || demoBuild
}

/** Legacy's copyright stopped at 2023; it runs to the current year. */
export function demoCopyright (now: Date = new Date()): string {
  return `© 2021 - ${now.getFullYear()} PanelAlpha. All rights reserved.`
}
