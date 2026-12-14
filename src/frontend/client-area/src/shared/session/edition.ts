/**
 * The panel edition's name, for display and telemetry only: `/home` sends it in `app.edition` (`single-server-community`,
 * `single-server-pro`, `single-server-business`, `multi-server-business`, or the legacy `single` / `multi`).
 *
 * Nothing decides behaviour or layout by it. The Client Area is one interface in every edition; what it offers on a panel is
 * `app.capabilities` (`@/shared/session/capabilities`), decided by the server. `scripts/arch-boundaries/no-edition-branching.test.ts` fails on a new edition
 * check.
 */

/** What the helper reads: `/home` (`HomeResponse`) or any object with its `app.edition`. */
export type EditionSource = { app?: { edition?: unknown, version?: unknown } | null } | null | undefined

/** `app.edition` of `/home`; `null` while it is absent or not a non-empty string. */
export function panelEdition (home: EditionSource): string | null {
  const edition = home?.app?.edition
  return typeof edition === 'string' && edition !== '' ? edition : null
}

/** A translatable name of an edition, for a line that shows it. */
export interface EditionLabel {
  key: string
  defaultValue: string
}

const EDITION_LABELS: Readonly<Record<string, EditionLabel>> = {
  'single-server-community': { key: 'setup.wizard.summary.editionCommunity', defaultValue: 'Community' },
}

/** The name to show for the panel's edition; `null` for an edition without a name of its own here (the line is left out). */
export function editionLabel (home: EditionSource): EditionLabel | null {
  const edition = panelEdition(home)
  return edition === null ? null : (EDITION_LABELS[edition] ?? null)
}

/** The panel's version from `/home` `app.version` (sent to the Community owner only); `null` while it is absent. */
export function panelVersion (home: EditionSource): string | null {
  const version = home?.app?.version
  return typeof version === 'string' && version !== '' ? version : null
}

/** What Settings says about the panel: its edition's name and its version, or `null` (the line is left out) without both. */
export function panelAbout (home: EditionSource): { edition: EditionLabel, version: string } | null {
  const edition = editionLabel(home)
  const version = panelVersion(home)
  return edition && version ? { edition, version } : null
}
