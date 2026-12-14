import type { ProPlan } from './pro-features'

// The texts of the upgrade offer: the License points of the navbar popover. The keys are new, so
// every `t()` call carries the English text from `UPGRADE_PLAN_DEFAULTS` as `defaultValue`.

/** A point of the License part of the Hub popover, tagged with the plan that adds it. */
export interface LicensePoint {
  key: string
  plan: ProPlan
}

export const LICENSE_POINTS: LicensePoint[] = [
  { key: 'heading.navbar.license.points.users', plan: 'pro' },
  { key: 'heading.navbar.license.points.sharing', plan: 'pro' },
  { key: 'heading.navbar.license.points.dns', plan: 'pro' },
  { key: 'heading.navbar.license.points.branding', plan: 'business' },
  { key: 'heading.navbar.license.points.stripe', plan: 'business' },
]

/** The English text of each key above and of `upgrade.compare`, for `t(key, { defaultValue })`. */
export const UPGRADE_PLAN_DEFAULTS: Record<string, string> = {
  'heading.navbar.license.points.users': 'Unlimited users and admins',
  'heading.navbar.license.points.sharing': 'Project sharing and custom privileges',
  'heading.navbar.license.points.dns': 'DNS management with 5 integrations',
  'heading.navbar.license.points.branding': 'White-label Branding',
  'heading.navbar.license.points.stripe': 'Stripe Integration',
  'upgrade.compare': 'Compare All Plans',
}
