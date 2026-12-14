import { api } from '@/shared/api/client'

// Calls of the Community panel, same contract as legacy (app-lite only).

export interface FreeTaskProject {
  id: number
  name: string
  domain?: string | null
}

/**
 * A row of `GET /community/tasks`. `status` stays a string: an unknown one is rendered raw. `id` is the Engine's task id, or
 * `"<engineId>:<taskId>"` where the panel has several Engines (a task id is unique on its Engine only).
 */
export interface FreeTask {
  id: number | string
  action: string | null
  /** Which way a staging `push` went (`to_staging` / `to_live`); absent from an older panel. */
  push_direction?: 'to_staging' | 'to_live' | null
  job_type: string | null
  status: string
  error: string | null
  username: string | null
  project: FreeTaskProject | null
  queued_at: string | null
  started_at: string | null
  finished_at: string | null
}

export interface ListFreeTasksQuery {
  page: number
  perPage: number
  status?: string
  action?: string
  /** Project id (`project` query of `GET /community/tasks`). */
  project?: number
}

interface FreeTasksResponse {
  data?: FreeTask[]
  meta?: { total?: number, last_page?: number }
}

/** `GET /community/tasks`; `status` and `action` are sent only when set. */
export async function listFreeTasks (
  { page, perPage, status, action, project }: ListFreeTasksQuery,
): Promise<{ items: FreeTask[], total: number, lastPage: number }> {
  const params: Record<string, string | number> = { page, per_page: perPage }
  if (status) {
    params.status = status
  }
  if (action) {
    params.action = action
  }
  if (project) {
    params.project = project
  }
  const { data } = await api.get<FreeTasksResponse>('/community/tasks', { params })
  return {
    items: data.data || [],
    total: data.meta?.total || 0,
    lastPage: data.meta?.last_page || 1,
  }
}

/** One line of a task's log (`GET /community/tasks/{id}/logs`). `level` and `stage` are set on deploy lines only. */
export interface FreeTaskLogLine {
  id: number
  log: string
  level: string | null
  stage: string | null
  created_at: string | null
}

export interface FreeTaskLogPage {
  status: string | null
  lines: FreeTaskLogLine[]
  /** The id to pass as `after_id` for the next page; the same as the one sent when nothing new came. */
  nextAfterId: number
}

/** `GET /community/tasks/{id}/logs`: one page of the task's log after `afterId`, oldest first. The id is the row's, `"<engine>:<task>"` included. */
export async function getFreeTaskLog (id: number | string, afterId = 0): Promise<FreeTaskLogPage> {
  const params: Record<string, number> = afterId > 0 ? { after_id: afterId } : {}
  const { data } = await api.get<{ data?: { status?: string | null, lines?: FreeTaskLogLine[], next_after_id?: number } }>(
    `/community/tasks/${encodeURIComponent(String(id))}/logs`,
    { params },
  )
  return {
    status: data.data?.status ?? null,
    lines: data.data?.lines ?? [],
    nextAfterId: data.data?.next_after_id ?? afterId,
  }
}
