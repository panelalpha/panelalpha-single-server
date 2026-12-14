import { describe, expect, it } from 'vitest'
import { preferredSpaBase, preferredSpaBaseLabels } from './preferred-spa-base'

// The list is `/projects` in every edition (Community, Pro, Business and Multi).
describe('preferredSpaBase', () => {
  it('returns /projects in every edition', () => {
    expect(preferredSpaBase()).toBe('/projects')
  })
})

describe('preferredSpaBaseLabels', () => {
  it('names the projects list', () => {
    expect(preferredSpaBaseLabels()).toEqual({
      name: 'heading.navbar.tab.myProjects',
      back: 'button.projects.back',
    })
  })
})
