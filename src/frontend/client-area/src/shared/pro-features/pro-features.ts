// What a teaser shows for a feature the Community panel does not have. Later slices add an entry here, not a component.
// The keys are new, so every `t()` call carries the English text as `defaultValue`.
export type ProPlan = 'pro' | 'business'

/** The locked features. A later slice adds its key here and its entry to `PRO_FEATURES`. */
export type ProFeatureKey = 'admin-area' | 'project-sharing' | 'dns' | 'email'

/** One item of the grid in a teaser: an icon, a name with the plan badge and a short text. */
export interface ProFeatureHighlight {
  icon: string
  nameKey: string
  textKey: string
  plan: ProPlan
}

export interface ProFeature {
  plan: ProPlan
  /** Vuetify icon alias of the modal header. */
  icon: string
  titleKey: string
  textKey: string
  pointKeys: string[]
  /** A teaser with a screenshot and a grid of items, in place of the gray box with points. Only `admin-area` sets it. */
  highlights?: {
    titleKey: string
    previewAltKey: string
    items: ProFeatureHighlight[]
  }
  /** The English text of each key above, for `t(key, { defaultValue })`. */
  defaults: Record<string, string>
}

export const PRICING_URL = 'https://panelalpha.com/pricing/'

export const PRO_FEATURES: Record<ProFeatureKey, ProFeature> = {
  'admin-area': {
    plan: 'pro',
    icon: '$user',
    titleKey: 'proFeature.adminArea.title',
    textKey: 'proFeature.adminArea.text',
    pointKeys: [],
    highlights: {
      titleKey: 'proFeature.adminArea.highlights.title',
      previewAltKey: 'proFeature.adminArea.highlights.previewAlt',
      items: [
        { icon: '$collaborate', nameKey: 'proFeature.adminArea.highlights.users.name', textKey: 'proFeature.adminArea.highlights.users.text', plan: 'pro' },
        { icon: '$folder', nameKey: 'proFeature.adminArea.highlights.projects.name', textKey: 'proFeature.adminArea.highlights.projects.text', plan: 'pro' },
        { icon: '$clock', nameKey: 'proFeature.adminArea.highlights.logs.name', textKey: 'proFeature.adminArea.highlights.logs.text', plan: 'pro' },
        { icon: '$plug', nameKey: 'proFeature.adminArea.highlights.integrations.name', textKey: 'proFeature.adminArea.highlights.integrations.text', plan: 'pro' },
        { icon: '$keyIcon', nameKey: 'proFeature.adminArea.highlights.api.name', textKey: 'proFeature.adminArea.highlights.api.text', plan: 'pro' },
        { icon: '$plans', nameKey: 'proFeature.adminArea.highlights.plans.name', textKey: 'proFeature.adminArea.highlights.plans.text', plan: 'business' },
        { icon: '$stars', nameKey: 'proFeature.adminArea.highlights.branding.name', textKey: 'proFeature.adminArea.highlights.branding.text', plan: 'business' },
        { icon: '$creditcard', nameKey: 'proFeature.adminArea.highlights.stripe.name', textKey: 'proFeature.adminArea.highlights.stripe.text', plan: 'business' },
      ],
    },
    defaults: {
      'proFeature.adminArea.title': 'Admin Area',
      'proFeature.adminArea.text': 'Manage the whole panel from one place. This includes the people who use it, their access and the panel settings.',
      'proFeature.adminArea.highlights.title': 'What You Get in the Admin Area',
      'proFeature.adminArea.highlights.previewAlt': 'The dashboard of the PanelAlpha Admin Area with the number of projects, users and services',
      'proFeature.adminArea.highlights.users.name': 'Users and Admins',
      'proFeature.adminArea.highlights.users.text': 'Add the people who use the panel. Pro has no limit on users.',
      'proFeature.adminArea.highlights.projects.name': 'Projects and Services',
      'proFeature.adminArea.highlights.projects.text': 'See and manage the projects and services of every user.',
      'proFeature.adminArea.highlights.logs.name': 'Activity Logs',
      'proFeature.adminArea.highlights.logs.text': 'Follow what happens in the panel. Pro adds advanced logs.',
      'proFeature.adminArea.highlights.integrations.name': 'Integrations',
      'proFeature.adminArea.highlights.integrations.text': 'Connect the outside services the panel works with.',
      'proFeature.adminArea.highlights.api.name': 'API and MCP Access',
      'proFeature.adminArea.highlights.api.text': 'Manage how scripts and tools reach the panel.',
      'proFeature.adminArea.highlights.plans.name': 'Hosting Plans',
      'proFeature.adminArea.highlights.plans.text': 'Create as many hosting plans as you need.',
      'proFeature.adminArea.highlights.branding.name': 'White-label Branding',
      'proFeature.adminArea.highlights.branding.text': 'Show your own logo and colors to your clients.',
      'proFeature.adminArea.highlights.stripe.name': 'Stripe Integration',
      'proFeature.adminArea.highlights.stripe.text': 'Charge your clients for hosting plans with Stripe.',
    },
  },
  // A project is shared only where a panel has more than one user (`general.manage_shared_access`, not in Community).
  'project-sharing': {
    plan: 'pro',
    icon: '$shareIcon',
    titleKey: 'proFeature.projectSharing.title',
    textKey: 'proFeature.projectSharing.text',
    pointKeys: [
      'proFeature.projectSharing.points.users',
      'proFeature.projectSharing.points.privileges',
    ],
    defaults: {
      'proFeature.projectSharing.title': 'Share This Project',
      'proFeature.projectSharing.text': 'Invite a teammate or a client to this project and choose what they can do in it.',
      'proFeature.projectSharing.points.users': 'Unlimited users',
      'proFeature.projectSharing.points.privileges': 'Project sharing and custom privileges',
    },
  },
  'dns': {
    plan: 'pro',
    icon: '$globe',
    titleKey: 'proFeature.dns.title',
    textKey: 'proFeature.dns.text',
    pointKeys: [
      'proFeature.dns.points.integrations',
      'proFeature.dns.points.emailDns',
    ],
    defaults: {
      'proFeature.dns.title': 'DNS Zone',
      'proFeature.dns.text': 'Edit the DNS records of your domains here, without going to your DNS provider.',
      'proFeature.dns.points.integrations': 'DNS management with 5 integrations',
      'proFeature.dns.points.emailDns': 'Email DNS records',
    },
  },
  'email': {
    plan: 'pro',
    icon: '$mail',
    titleKey: 'proFeature.email.title',
    textKey: 'proFeature.email.text',
    pointKeys: [
      'proFeature.email.points.integrations',
      'proFeature.email.points.emailDns',
    ],
    defaults: {
      'proFeature.email.title': 'Email Accounts',
      'proFeature.email.text': 'Create mailboxes for your domains. Community sends outgoing mail only.',
      'proFeature.email.points.integrations': 'Email management with 2 integrations',
      'proFeature.email.points.emailDns': 'Email DNS records',
    },
  },
}

export function planLabel (plan: ProPlan): string {
  return plan === 'business' ? 'Business' : 'Pro'
}
