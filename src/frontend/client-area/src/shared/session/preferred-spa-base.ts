/**
 * Base SPA path after sign-in, and where `/` leads: `/projects` in every edition. The v1 panel names the resource "project"
 * everywhere; the `/instances/...` routes stay registered for old links.
 */
export function preferredSpaBase (): '/projects' {
  return '/projects'
}

/**
 * i18n keys of the list `/` leads to, for the two links that lead there without a text of their own: the top bar's logo
 * (`name`, the screen's own key, the same one its navbar tab shows) and a project page's back arrow (`back`).
 */
export function preferredSpaBaseLabels (): { name: string, back: string } {
  return { name: 'heading.navbar.tab.myProjects', back: 'button.projects.back' }
}
