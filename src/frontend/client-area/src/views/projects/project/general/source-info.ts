import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
import type { InstanceResource, InstanceSource } from '@/entities/project/instance-resource'
import type { ProjectSource } from '@/entities/project/project-source.api'
import { toRepositoryHref } from '@/views/projects/project/advanced/git/git-status'
import { type AdvancedHostingSource, isAdvancedHostingSectionVisible } from '@/views/projects/project/advanced/hosting-context/advanced-hosting-sections'

// What the two source cards of a
// custom project show (repository, branch, live "behind" status, database, stack + archive size, deploy time) and which action button
// they offer. Pure functions; the cards only render the result.

/** The database column of both cards: `present` is a boolean, `label` an empty string when missing. */
export interface SourceDatabase {
  present: boolean
  label: string
}

/** `/projects` under a `/projects` route, otherwise `/instances`. */
export function resourceBase (path: string): '/projects' | '/instances' {
  return path.startsWith('/projects') ? '/projects' : '/instances'
}

/** The link of the "Manage" row: `${resourceBase}/${id}/advanced/containers`. */
export function containersPath (path: string, id: number | string): string {
  return `${resourceBase(path)}/${id}/advanced/containers`
}

export function repoName (source: InstanceSource | null | undefined): string {
  return source?.repo_name || ''
}

/** The branch of a connected repository wins over `source.branch`. */
export function sourceBranch (
  source: InstanceSource | null | undefined,
  gitRepository: Pick<NonNullable<InstanceResource['git_repository']>, 'connected' | 'branch'> | null | undefined,
): string {
  if (gitRepository?.connected === true && gitRepository.branch) {
    return gitRepository.branch
  }
  return source?.branch || ''
}

/** Strictly `git_repository.connected === true`. */
export function isGitConnected (gitRepository: { connected?: boolean } | null | undefined): boolean {
  return gitRepository?.connected === true
}

/** `data.commits_behind`, `null`/`undefined` stay `null`, anything else is a number. */
export function parseCommitsBehind (data: { commits_behind?: unknown } | null | undefined): number | null {
  const value = data?.commits_behind
  return value === null || value === undefined ? null : Number(value)
}

/** The live status line state of the Git card (`statusLoading`, `statusLoaded`, `liveCommitsBehind`). */
export interface GitLiveStatus {
  loading: boolean
  loaded: boolean
  commitsBehind: number | null
}

/** A connected repository starts in the loading state before the first request. */
export function initialGitLiveStatus (connected: boolean): GitLiveStatus {
  return { loading: connected, loaded: false, commitsBehind: null }
}

export function showUpToDate (status: Pick<GitLiveStatus, 'loaded' | 'commitsBehind'>): boolean {
  return status.loaded && status.commitsBehind === 0
}

/** `liveCommitsBehind > 0`; `null` is not behind. */
export function showBehind (status: Pick<GitLiveStatus, 'loaded' | 'commitsBehind'>): boolean {
  return status.loaded && status.commitsBehind !== null && status.commitsBehind > 0
}

/** The footer button of the Git card: manage git (not connected), redeploy (connected), or none without the privilege. */
export type GitCardAction = 'manage' | 'redeploy' | null

/** The footer actions of the card and the pair of buttons shown when the repository is not connected. */
export function gitCardAction (connected: boolean, privileges: { manageGit: boolean, redeploy: boolean }): GitCardAction {
  if (!connected) {
    return privileges.manageGit ? 'manage' : null
  }
  return privileges.redeploy ? 'redeploy' : null
}

/** Route name `ProjectGit` under `/projects/`, `Git` otherwise. */
export function gitPageRouteName (path: string): 'ProjectGit' | 'Git' {
  return path.includes('/projects/') ? 'ProjectGit' : 'Git'
}

// The cards read `GET /instances/{id}/source` first and fall back to the project payload (`instance.source` / `instance.details`) whenever
// the Engine could not answer: `available: false`, `null`, or a request that failed. The card never shows less than the payload did.

/** Deploy state the cards colour: `running`, `failed`, `finished`; any other status is `''`. */
export type SourceDeployState = '' | 'running' | 'failed' | 'finished'

/** The `deploy` part of `sourceCardView`: short commit, raw timestamp (the card formats it with `useDateFormat`), and whether the deploy
 * waits for a files project's archive (`waiting_for_files`, the Engine's create deploy of a files project). */
export interface SourceDeployView {
  state: SourceDeployState
  commit: string
  at: string
  waitingForFiles: boolean
}

/** What the Git and Files cards show of the source (`sourceCardView`). */
export interface SourceCardView {
  stackLabel: string
  database: SourceDatabase
  deploy: SourceDeployView
}

/** The first 7 characters of a commit hash, `''` for an empty hash. */
export function shortCommit (hash: string | null | undefined): string {
  return hash ? String(hash).slice(0, 7) : ''
}

/** A last deploy as the payload or `/source` sends it (`commit` exists only on `/source`). */
export interface SourceLastDeploy {
  status?: string | null
  commit?: string | null
  finished_at?: string | null
  waiting_for_files?: boolean
}

const DEPLOY_STATES: ReadonlyArray<SourceDeployState> = ['running', 'failed', 'finished']

function deployView (lastDeploy: SourceLastDeploy | null | undefined): SourceDeployView {
  if (!lastDeploy) {
    return { state: '', commit: '', at: '', waitingForFiles: false }
  }
  const state = DEPLOY_STATES.find(item => item === lastDeploy.status) ?? ''
  return {
    state,
    commit: shortCommit(lastDeploy.commit),
    at: lastDeploy.finished_at || '',
    waitingForFiles: state === 'running' && lastDeploy.waiting_for_files === true,
  }
}

/** `/source` values when `available === true`, otherwise the project payload. */
export function sourceCardView (
  source: ProjectSource | null | undefined,
  instance: Pick<InstanceResource, 'source' | 'details'>,
): SourceCardView {
  const payload: InstanceSource = instance.source ?? {}
  const detected = (instance.details?.detected_stack ?? {}) as { label?: string }
  const real = source && source.available === true ? source : null

  const stack = real?.stack ?? null
  const database: { present?: boolean, label?: string | null } = real?.database || payload.database || {}

  return {
    stackLabel: stack?.label || detected.label || '',
    database: { present: Boolean(database.present), label: database.label || '' },
    deploy: deployView(real?.last_deploy || payload.last_deploy),
  }
}

/** The status chip of a source card: `key` is the full i18n key, the card turns it into text (`count` feeds the plural). */
export interface SourceChip {
  /** English text for a key that the backend may not serve yet (inline i18n default). */
  defaultValue?: string
  key: string
  status: StatusLabelStatus
  icon?: string
  count?: number
}

const SOURCE_KEY = 'heading.instance.siteDetails.source'

const DEPLOYING_CHIP: SourceChip = { key: `${SOURCE_KEY}.deploying`, status: 'info' }
const DEPLOY_FAILED_CHIP: SourceChip = { key: `${SOURCE_KEY}.deployFailed`, status: 'error', icon: '$alerterror' }
const UP_TO_DATE_CHIP: SourceChip = { key: `${SOURCE_KEY}.upToDate`, status: 'success', icon: '$check' }

/** Git card chip: deploying, failed, new commits, up to date. No chip when the repository is not connected or the status is unknown. */
export function gitSourceChip (connected: boolean, deploy: SourceDeployView, live: GitLiveStatus): SourceChip | null {
  if (!connected) {
    return null
  }
  if (deploy.state === 'running') {
    return { ...DEPLOYING_CHIP }
  }
  if (deploy.state === 'failed') {
    return { ...DEPLOY_FAILED_CHIP }
  }
  if (showBehind(live)) {
    return { key: `${SOURCE_KEY}.newCommits`, status: 'warning', icon: '$arrowdown', count: live.commitsBehind ?? 0 }
  }
  if (showUpToDate(live)) {
    return { ...UP_TO_DATE_CHIP }
  }
  return null
}

/** Files card chip: waiting for files, deploying, failed, deployed. */
export function filesSourceChip (deploy: SourceDeployView): SourceChip | null {
  if (deploy.waitingForFiles) {
    return { key: `${SOURCE_KEY}.waitingForFiles`, status: 'gray', icon: '$clock' }
  }
  if (deploy.state === 'running') {
    return { ...DEPLOYING_CHIP }
  }
  if (deploy.state === 'failed') {
    return { ...DEPLOY_FAILED_CHIP }
  }
  if (deploy.state === 'finished' || deploy.at !== '') {
    return { key: `${SOURCE_KEY}.deployed`, status: 'success', icon: '$check' }
  }
  return null
}

/** WordPress card chip: install failed, update in progress, update available, up to date. */
export function installationChip (state: {
  installFailed: boolean
  updateInProgress: boolean
  updateAvailable: boolean
  wordpressVersion: string
}): SourceChip | null {
  if (state.installFailed) {
    return { key: 'message.status.install.failed', status: 'error', icon: '$alerterror' }
  }
  if (state.updateInProgress) {
    return { key: 'message.status.update.inProgress', status: 'info' }
  }
  if (state.updateAvailable) {
    return { key: 'heading.instance.siteDetails.installation.updateAvailable', status: 'error', icon: '$arrowup', defaultValue: 'Update Available' }
  }
  if (state.wordpressVersion) {
    return { ...UP_TO_DATE_CHIP }
  }
  return null
}

/** `owner/name` of an https or ssh repository URL (no `.git`), otherwise the fallback. */
export function repositoryFullName (repoUrl: string | null | undefined, fallback: string): string {
  const href = toRepositoryHref(repoUrl)
  if (!href) {
    return fallback
  }
  let path: string
  try {
    path = new URL(href).pathname
  } catch {
    return fallback
  }
  const parts = path.split('/').filter(Boolean)
  return parts.length >= 2 ? parts.slice(-2).join('/') : fallback
}

/** The Manage row button: the database exists and the Containers page really opens for this project. */
export function canManageContainers (
  database: SourceDatabase,
  instance: AdvancedHostingSource,
  offeredSections: readonly string[],
): boolean {
  return database.present && isAdvancedHostingSectionVisible(instance, offeredSections, 'containers')
}
