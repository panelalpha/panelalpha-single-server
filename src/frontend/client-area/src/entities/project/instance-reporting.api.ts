import type { AnalyticsPeriod } from '@/entities/project/instance-analytics'
import { api } from '@/shared/api/client'

// The analytics calls of the General screen: both paths start at `/instances/` so the client rewrites
// them to `/projects` under single server. The period is one of `last-week`, `last-month`, `last-year`.
// The Monitoring screen uses the same calls: `getVisitorsReport` for its visitors card.
// Each report can be asked for one of the project's domains (`?domain=`, from `getReportingDomains`); without one it is
// the project's own domain's, and the bandwidth the whole project's.

/** One metric over the period: `records` keyed by date, `total` for the period, `previous_total` for the period before it. */
export interface ReportVisits {
  records?: Record<string, number | null> | null
  total?: number | null
  previous_total?: number | null
}

/** `GET /instances/{id}/reporting/visitors/{period}` -> `{ visits, visits_length }` (the unique visits and the session time). */
export interface VisitorsReport {
  visits?: ReportVisits | null
  visits_length?: ReportVisits | null
}

/** `GET /instances/{id}/reporting/bandwidth/{period}` -> `{ records, total }` (bytes). */
export interface BandwidthReport {
  records?: Record<string, number | null> | null
  total?: number | null
}

/** The nine `visits-by-*` breakdowns of the Monitoring screen. */
export type VisitsBreakdownMetric = 'page' | 'country' | 'continent' | 'region' | 'referrer' | 'device' | 'device-brand' | 'device-os' | 'device-browser'

/** One row of a `visits-by-*` answer. `code` (country) and `country_code` (region) feed the flag image. */
export interface VisitsBreakdownRecord {
  label: string
  visits: number
  code?: string
  country_code?: string
}

// Without a reporting provider the backend answers `data: []` (`ReportingController.php`). Both screens read it like a report with no
// data, so a list or a missing `data` comes back as `{}`.
function reportOrEmpty<T extends object> (report: T | unknown[] | null | undefined): T | Record<string, never> {
  return report && !Array.isArray(report) ? report : {}
}

// A report of one domain carries it as `?domain=`; the project's own (null) sends none, so the request is the same as before.
async function getReport<T> (url: string, domain: string | null | undefined): Promise<{ data: T }> {
  return domain ? api.get<T>(url, { params: { domain } }) : api.get<T>(url)
}

/**
 * `GET /instances/{id}/reporting/domains` -> `{ data: string[] }`: the domains a report can be asked for, the project's own
 * first. Anything but a list of names is no domains.
 */
export async function getReportingDomains (id: number): Promise<string[]> {
  const { data } = await api.get<{ data: unknown }>(`/instances/${id}/reporting/domains`)
  return Array.isArray(data.data) ? data.data.filter((domain): domain is string => typeof domain === 'string' && domain !== '') : []
}

/** `GET /instances/{id}/reporting/visitors/{period}[?domain=]`. */
export async function getVisitorsReport (id: number, period: AnalyticsPeriod, domain?: string | null): Promise<VisitorsReport> {
  const { data } = await getReport<{ data: VisitorsReport | unknown[] | null }>(`/instances/${id}/reporting/visitors/${period}`, domain)
  return reportOrEmpty(data.data)
}

/** `GET /instances/{id}/reporting/bandwidth/{period}[?domain=]`. */
export async function getBandwidthReport (id: number, period: AnalyticsPeriod, domain?: string | null): Promise<BandwidthReport> {
  const { data } = await getReport<{ data: BandwidthReport | unknown[] | null }>(`/instances/${id}/reporting/bandwidth/${period}`, domain)
  return reportOrEmpty(data.data)
}

/**
 * `GET /instances/{id}/reporting/visits-by-{metric}/{period}[?domain=]`, the raw `data.data`. The shape is not checked
 * here: `breakdownItems` in `views/projects/project/monitoring/monitoring.ts` maps it and treats anything but a list as legacy's throw.
 */
export async function getVisitsBreakdown (id: number, metric: VisitsBreakdownMetric, period: AnalyticsPeriod, domain?: string | null): Promise<unknown> {
  const { data } = await getReport<{ data: unknown }>(`/instances/${id}/reporting/visits-by-${metric}/${period}`, domain)
  return data.data
}
