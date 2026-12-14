import { api } from '@/shared/api/client'

// CPU and memory of a container project (`/instances/{id}/containers/metrics`). The client rewrites
// `instances` to `projects`. Reads are open to anyone with access to the project.

/** One container, latest sample. `cpu_percent` counts one core as 100. Every value is `null` while there is no sample. */
export interface ContainerMetric {
  name: string | null
  service: string | null
  cpu_percent: number | null
  memory_bytes: number | null
  memory_limit_bytes: number | null
}

function listOf<T> (body: { data?: T[] } | T[] | null | undefined): T[] {
  const list = Array.isArray(body) ? body : body?.data
  return Array.isArray(list) ? list : []
}

/** `GET /instances/{id}/containers/metrics`: the Engine answers `{ data: [...] }`; a bare list is read too. */
export async function listContainerMetrics (instanceId: number | string): Promise<ContainerMetric[]> {
  const { data } = await api.get<{ data?: ContainerMetric[] } | ContainerMetric[]>(`/instances/${instanceId}/containers/metrics`)
  return listOf(data)
}
