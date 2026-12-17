import { api } from '@/shared/api/client'

// The AI Console's model settings (package `panelalpha/ai-console`, `/api/ai-console`, session auth): what the console page shows of
// them and what Settings > AI Console edits. Every answer is `{ data }`; the calls unwrap it.

const BASE = '/ai-console'

export interface ConsoleProvider {
  driver: string
  model: string
  compaction_model: string | null
  url: string | null
  has_key: boolean
  /** The own provider's API key is saved in the panel (what Remove key deletes), also while the free PanelAlpha AI is chosen. */
  has_saved_key?: boolean
  configured: boolean
  /** The panel setting of the model's context window (tokens); `null`: the server's default applies (`compaction.context_window`). */
  context_window?: number | null
  /** The panel setting of the share of the window at which compaction starts (0.1–0.95); `null`: the server's default. */
  compaction_threshold?: number | null
}

/** The values in effect (the panel settings, else the server's defaults). */
export interface ConsoleCompaction {
  enabled: boolean
  context_window: number
  threshold?: number
  compact_at: number
}

/** Where a skill comes from: the package's own, PanelAlpha's GitHub repository (synced), or the server's own directory. */
export type SkillSource = 'built-in' | 'panelalpha' | 'custom'

/** A skill the agent has (the one of its name that wins: custom > panelalpha > built-in). */
export interface ConsoleSkill {
  name: string
  description: string
  source?: SkillSource
}

/** The skill updates from PanelAlpha's GitHub repository (`skill_updates`). */
export interface SkillUpdates {
  /** "Get skill updates from PanelAlpha" (`ai-console-skills-remote`). */
  enabled: boolean
  repository: string
  ref: string
  path: string
  /** The folder on GitHub. */
  url: string
  /** The commit of the installed set (`null`: none yet, or from another source). */
  commit: string | null
  commit_url: string | null
  /** The installed set is in use (on, and synced). */
  active: boolean
  /** ISO times: the set was last installed / GitHub was last asked. */
  synced_at: string | null
  checked_at: string | null
  /** Why the last check changed nothing; the current skills stay. */
  error: string | null
  /** Skills of the repository the panel refused, with why. */
  rejected: Array<{ name: string, reason: string }>
}

/** How "Check for updates" ended. */
export interface SkillSyncResult {
  status: 'updated' | 'unchanged' | 'failed' | 'disabled' | 'busy'
  message: string
  commit: string | null
}

/** A model the free PanelAlpha AI offers (the Hub's list, `ai-console-panelalpha-key`). */
export interface PanelAlphaAiModel {
  id: string
  name?: string
  context_length?: number
  vision?: boolean
}

/** The Hub's limits of the free PanelAlpha AI; each `null` when the Hub names none. */
export interface PanelAlphaAiLimits {
  budget_usd: number | null
  period: string | null
  resets_at: string | null
  rpm: number | null
  max_output_tokens: number | null
  max_steps: number | null
}

/** The free PanelAlpha AI (`driver: panelalpha`): a key the PanelAlpha Hub issues to a paired panel. Never the key itself. */
export interface PanelAlphaAiState {
  /** The panel can be paired with PanelAlpha at all. */
  available: boolean
  paired: boolean
  terms_accepted: boolean
  terms_version: string
  has_key: boolean
  models: PanelAlphaAiModel[]
  default_model: string | null
  /** `free`: the limit message offers the upgrade. */
  plan: 'free' | 'paid' | null
  limits: PanelAlphaAiLimits | null
}

/** `GET /panelalpha/usage`: what the account spent of its budget this period (the Hub's answer, kept a minute). */
export interface PanelAlphaAiUsage {
  spent_usd: number
  budget_usd: number | null
  resets_at: string | null
}

/** The part of `GET /ai-console` the settings read. */
export interface ConsoleSettingsState {
  provider: ConsoleProvider
  drivers: string[]
  /** Drivers the base URL is required for (`ConsoleProvider::URL_REQUIRED`). */
  url_required?: string[]
  /** Drivers that run without an API key. */
  keyless?: string[]
  /** The model settings may be changed here (a single-user panel); elsewhere the server administrator sets them. */
  can_configure: boolean
  compaction: ConsoleCompaction
  /** The model is sent the screenshots its tools answer with (`ai-console-vision`). */
  vision?: boolean
  /** The skills in effect, by name, with their source. */
  skills?: ConsoleSkill[]
  skill_updates?: SkillUpdates
  /** The free PanelAlpha AI; absent on a backend without it. */
  panelalpha?: PanelAlphaAiState
}

/** A model the provider lists (`/models`), with its context length when the provider names it. */
export interface ProviderModel {
  id: string
  name?: string
  context_length?: number
}

/** `POST /models`: what the settings form holds; an empty `api_key` uses the stored one (for the saved provider only). */
export interface ModelListInput {
  driver: string
  url?: string
  api_key?: string
  /** Ask the provider again instead of the list cached for a few minutes. */
  refresh?: boolean
}

/** `PUT /settings`: an empty `api_key` keeps the stored one. */
export interface ConsoleSettingsInput {
  driver: string
  /** Empty for the free PanelAlpha AI: the Hub's default model. */
  model: string
  /** The free PanelAlpha AI's terms, accepted with this save. */
  accept_terms?: boolean
  compaction_model?: string
  url?: string
  api_key?: string
  /** Tokens; `null` goes back to the server's default, absent keeps the stored value. */
  context_window?: number | null
  compaction_threshold?: number | null
  /** Absent keeps the stored value. */
  vision?: boolean
}

export async function getConsoleSettings (): Promise<ConsoleSettingsState> {
  const { data } = await api.get<{ data: ConsoleSettingsState }>(BASE)
  return data.data
}

export async function updateConsoleSettings (input: ConsoleSettingsInput): Promise<ConsoleSettingsState> {
  const { data } = await api.put<{ data: ConsoleSettingsState }>(`${BASE}/settings`, input)
  return data.data
}

/** Remove key (`DELETE /settings/key`): saving an empty key field keeps the saved key, so deleting it is its own request. */
export async function removeConsoleKey (): Promise<ConsoleSettingsState> {
  const { data } = await api.delete<{ data: ConsoleSettingsState }>(`${BASE}/settings/key`)
  return data.data
}

/** The models the provider lists: with the form's `input`, else with the saved settings. 422 names why the provider did not list them. */
export async function listModels (input?: ModelListInput): Promise<ProviderModel[]> {
  const { data } = input
    ? await api.post<{ data: ProviderModel[] }>(`${BASE}/models`, input)
    : await api.get<{ data: ProviderModel[] }>(`${BASE}/models`)
  return data.data ?? []
}

/** Turn the skill updates from PanelAlpha's GitHub repository on or off (`PUT /skills`). */
export async function updateSkillUpdates (updates: boolean): Promise<ConsoleSettingsState> {
  const { data } = await api.put<{ data: ConsoleSettingsState }>(`${BASE}/skills`, { updates })
  return data.data
}

/** Check for skill updates now (`POST /skills/sync`): a failed check answers 200 with the reason; 422 while the updates are off. */
export async function checkSkillUpdates (): Promise<{ state: ConsoleSettingsState, result: SkillSyncResult }> {
  const { data } = await api.post<{ data: ConsoleSettingsState, result: SkillSyncResult }>(`${BASE}/skills/sync`)
  return { state: data.data, result: data.result }
}

/** The free PanelAlpha AI's spend this period. 409 `hub_not_connected` when the panel is not paired, 503 when PanelAlpha is down. */
export async function getPanelAlphaAiUsage (): Promise<PanelAlphaAiUsage> {
  const { data } = await api.get<{ data: PanelAlphaAiUsage }>(`${BASE}/panelalpha/usage`)
  return data.data
}
