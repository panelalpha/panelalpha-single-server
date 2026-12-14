import { describe, expect, it } from 'vitest'
import { editionLabel, panelAbout, panelEdition, panelVersion } from './edition'

const home = (edition: unknown) => ({ app: { edition } })

describe('panelEdition', () => {
  it('reads app.edition of /home', () => {
    expect(panelEdition(home('single-server-community'))).toBe('single-server-community')
    expect(panelEdition(home('multi-server-business'))).toBe('multi-server-business')
    expect(panelEdition(home('multi'))).toBe('multi')
  })

  it('is null while the edition is absent or not a non-empty string', () => {
    for (const source of [null, undefined, {}, { app: null }, { app: {} }, home(''), home(null), home(3), home(true), home({})]) {
      expect(panelEdition(source)).toBeNull()
    }
  })
})

describe('editionLabel', () => {
  it('names the Community edition for display', () => {
    expect(editionLabel(home('single-server-community'))).toEqual({ key: 'setup.wizard.summary.editionCommunity', defaultValue: 'Community' })
  })

  it('has no name for another edition, or without one', () => {
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business', 'single', 'multi', '', null]) {
      expect(editionLabel(home(edition))).toBeNull()
    }
  })
})

describe('panelVersion and panelAbout', () => {
  it('read app.version and name the edition with it', () => {
    const app = { edition: 'single-server-community', version: '2.0.0-beta' }
    expect(panelVersion({ app })).toBe('2.0.0-beta')
    expect(panelAbout({ app })).toEqual({ edition: { key: 'setup.wizard.summary.editionCommunity', defaultValue: 'Community' }, version: '2.0.0-beta' })
  })

  it('are null without a version or without an edition name', () => {
    for (const app of [{ edition: 'single-server-community' }, { edition: 'single-server-community', version: null }, { edition: 'single-server-community', version: '' }, { edition: 'multi', version: '2.0.0-beta' }]) {
      expect(panelAbout({ app })).toBeNull()
    }
    expect(panelVersion({ app: { version: 3 } })).toBeNull()
  })
})

describe('the module', () => {
  it('offers display helpers only: nothing to branch behaviour on', async () => {
    expect(Object.keys(await import('./edition')).toSorted()).toEqual(['editionLabel', 'panelAbout', 'panelEdition', 'panelVersion'])
  })
})
