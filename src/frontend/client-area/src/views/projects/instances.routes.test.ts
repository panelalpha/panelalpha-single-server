// At 375 px a mobile Add Project button floats over the first project card's WP Admin button, so a tap on that
// button starts the Add Project flow. The list has no floating button; it adds a project from
// its title row (`instances-add-project`), the way the other screens' page titles do.
import { describe, expect, it } from 'vitest'
import { instancesRoutes } from './instances.routes'

describe('projects list route entries', () => {
  for (const path of ['/projects', '/instances']) {
    it(`registers ${path} as an authenticated page with the navbar`, () => {
      const route = instancesRoutes.find(entry => entry.path === path)

      expect(route).toBeDefined()
      expect(route?.meta).toMatchObject({ requiresAuth: true, displayNavbar: true })
    })

    it(`hides the mobile Add Project button on ${path}, which covered the first card's buttons at 375 px (pitest26 N3)`, () => {
      const route = instancesRoutes.find(entry => entry.path === path)

      expect(route?.meta?.hideFloatingButton).toBe(true)
    })
  }
})
