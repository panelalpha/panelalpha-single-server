/**
 * Instances <-> Projects path helpers. The v1 backend serves the Client Area API under `/projects/...` in every edition (only a few
 * hand-built URLs have an `/instances/...` alias), and v1 names the resource "project" everywhere, so API paths, SPA paths and the
 * copy use "projects" whatever the edition.
 */

/**
 * The `instances` segment of a request path becomes `projects`.
 * `/instances/1/git` -> `/projects/1/git`, `instances?page=1` -> `projects?page=1`.
 */
export function rewriteResourcePath (path: string): string {
  if (!path || typeof path !== 'string') {
    return path
  }
  return path.replace(/(^|\/)instances(?=\/|\?|$)/g, '$1projects')
}

/** A URL, an e-mail address, a host name or a path, which `rebrandCopy` keeps as written. */
const VERBATIM_SPAN = /[a-z][a-z0-9+.-]*:\/\/[^\s<>"'`]*|[\w.%+-]+@(?:[\w-]+\.)+[a-z]{2,}|(?:[\w-]+\.)+[a-z]{2,}|\/[\w.~%/@:=+-]*/gi

/** English Instance(s) -> Project(s). Unlike legacy, the article follows, "an instance" -> "a project". */
export function rebrandCopy (text: string): string {
  let result = ''
  let end = 0
  for (const span of text.matchAll(VERBATIM_SPAN)) {
    const start = span.index
    result += `${rebrandWords(text.slice(end, start))}${span[0]}`
    end = start + span[0].length
  }
  return result + rebrandWords(text.slice(end))
}

function rebrandWords (text: string): string {
  return text
    .replace(/\ban (Instances?|instances?)\b/g, (_m, noun: string) => `a ${noun.replace(/nstance/, 'roject').replace(/^I/, 'P').replace(/^i/, 'p')}`)
    .replace(/\bAn (Instances?|instances?)\b/g, (_m, noun: string) => `A ${noun.replace(/nstance/, 'roject').replace(/^I/, 'P').replace(/^i/, 'p')}`)
    .replace(/\bInstances\b/g, 'Projects')
    .replace(/\bInstance\b/g, 'Project')
    .replace(/\binstances\b/g, 'projects')
    .replace(/\binstance\b/g, 'project')
}

/** A string goes through `rebrandCopy`; other values pass through. */
export function rebrandResourceCopy<T> (text: T): T {
  if (typeof text !== 'string') {
    return text
  }
  return rebrandCopy(text) as T
}

/** `/projects/<rest>`, `/projects` for an empty rest. */
export function spaResourcePath (rest: string | number): string {
  const normalized = String(rest ?? '').replace(/^\/+/, '')
  return normalized ? `/projects/${normalized}` : '/projects'
}
