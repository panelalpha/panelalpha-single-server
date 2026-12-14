import type { ServerAccountUsage } from './plan-usage.api'
import { formatBytes } from '@/shared/format/format-bytes'
import { hasPrivilege, HOSTING_PRIVILEGES as P } from './hosting-privileges'

// `GET /server-accounts/{id}/usage` as the tiles and rows of the plan usage card (legacy hosting Summary).

export interface UsageMetric {
  usage: number
  maximum: number | null
}

export type UsageData = ServerAccountUsage['data']
export type SupportedMetrics = ServerAccountUsage['supported_metrics']

export const INFINITY = '∞'

/** `null` (no limit) is the infinity sign. */
export function formatBytesOrInfinity (bytes: number | null): string {
  return bytes === null ? INFINITY : formatBytes(bytes)
}

export function formatAmount (amount: number | null): string | number {
  return amount === null ? INFINITY : amount
}

export interface AvailableSpaceItem {
  title: 'disk' | 'email'
  icon: string
  available: number | null
  availableText: string
  value: number
  valueText: string
}

const NO_USAGE: UsageMetric = { usage: 0, maximum: null }

/**
 * The disk tile, then one e-mail tile: the storage when supported, else the account count. `emailAccounts: false` leaves the
 * count out, for a view that lists the accounts as a row.
 */
export function buildPlanUsageHeader (usage: UsageData, supported: SupportedMetrics, { emailAccounts = true } = {}): AvailableSpaceItem[] {
  const disk = usage.disk_usage ?? NO_USAGE
  const header: AvailableSpaceItem[] = [
    {
      title: 'disk',
      icon: 'diskspaceIcon',
      available: disk.maximum,
      availableText: formatBytesOrInfinity(disk.maximum),
      value: disk.usage,
      valueText: formatBytesOrInfinity(disk.usage),
    },
  ]

  if (supported.email_storage) {
    const storage = usage.email_storage ?? NO_USAGE
    header.push({
      title: 'email',
      icon: 'emailaccountsIcon',
      available: storage.maximum,
      availableText: formatBytesOrInfinity(storage.maximum),
      value: storage.usage,
      valueText: formatBytesOrInfinity(storage.usage),
    })
  } else if (emailAccounts && supported.email_accounts) {
    const accounts = usage.email_accounts ?? NO_USAGE
    header.push({
      title: 'email',
      icon: 'emailaccountsIcon',
      available: accounts.maximum,
      availableText: String(formatAmount(accounts.maximum)),
      value: accounts.usage,
      valueText: String(formatAmount(accounts.usage)),
    })
  }
  return header
}

export interface UsageRow {
  name: string
  icon: string
  /** The usage as an integer. */
  value: number
  valueText: string | number
  /** The maximum as an integer: `NaN` for no limit. */
  maxValue: number
  maxValueText: string | number
  /** Target of the Manage link. */
  url?: string
  /** Privilege the row needs (bandwidth has none). */
  privilege?: string
}

interface RowSpec {
  metric: string
  name: string
  icon: string
  bytes?: boolean
  /** The legacy Manage target; kept only where the frame has that page (`buildPlanUsage`). */
  url?: string
  privilege?: string
}

// Legacy order. Every row needs `supported_metrics[metric]`; bandwidth is the only one without a privilege.
const ROWS: RowSpec[] = [
  { metric: 'bandwidth', name: 'bandwidth', icon: 'bandwidthIcon', bytes: true },
  { metric: 'ftp_accounts', name: 'ftp', icon: 'ftpaccountsIcon', url: '/hosting/ftp', privilege: P.MANAGE_FTP },
  { metric: 'sftp_accounts', name: 'sftp', icon: 'ftpaccountsIcon', url: '/hosting/sftp', privilege: P.MANAGE_SFTP },
  { metric: 'mysql_databases', name: 'mysql', icon: 'mysqldatabasesIcon', url: '/hosting/databases', privilege: P.MANAGE_MYSQL },
  { metric: 'addon_domains', name: 'addonDomains', icon: 'addondomainsIcon', url: '/hosting/domains', privilege: P.MANAGE_DOMAINS },
  { metric: 'subdomains', name: 'subdomains', icon: 'subdomainsIcon', url: '/hosting/domains', privilege: P.MANAGE_DOMAINS },
  { metric: 'aliases', name: 'aliases', icon: 'subdomainsIcon', url: '/hosting/domains', privilege: P.MANAGE_DOMAINS },
  { metric: 'email_accounts', name: 'email', icon: 'emailaccountsIcon', url: '/hosting/email-addresses', privilege: P.MANAGE_EMAIL },
  { metric: 'email_storage', name: 'email_storage', icon: 'storage', bytes: true, url: '/hosting/email-addresses', privilege: P.MANAGE_EMAIL },
]

/**
 * The rows of the supported metrics. `linkable` lists the pages the frame menu offers: FTP, SFTP, databases and domains are project
 * sections now, so their rows have no Manage link. No usage at all gives no rows.
 */
export function buildPlanUsage (usage: UsageData, supported: SupportedMetrics, linkable: readonly string[] = []): UsageRow[] {
  if (Object.keys(usage).length === 0) {
    return []
  }
  const rows: UsageRow[] = []
  for (const spec of ROWS) {
    if (!supported[spec.metric]) {
      continue
    }
    const metric = usage[spec.metric] ?? NO_USAGE
    rows.push({
      name: spec.name,
      icon: spec.icon,
      value: Number.parseInt(String(metric.usage)),
      valueText: spec.bytes ? formatBytesOrInfinity(metric.usage) : metric.usage,
      maxValue: Number.parseInt(String(metric.maximum)),
      maxValueText: spec.bytes ? formatBytesOrInfinity(metric.maximum) : formatAmount(metric.maximum),
      ...(spec.url !== undefined && linkable.includes(spec.url) ? { url: spec.url } : {}),
      ...(spec.privilege === undefined ? {} : { privilege: spec.privilege }),
    })
  }
  return rows
}

/** Bandwidth shows always, any other row only with its privilege on the service. */
export function isRowVisible (row: UsageRow, service: { privileges?: string[] }): boolean {
  return row.name === 'bandwidth' || hasPrivilege(service, row.privilege ?? '')
}

/** Rounded up, as legacy. No limit gives `Infinity` or `NaN`, which the tile shows as an icon. */
export function usedPercent (value: number, available: number | null): number {
  return Math.ceil((value / (available as number)) * 100)
}

export type UsageLevel = 'none' | 'normal' | 'near' | 'full'

/** No limit (`null` or `NaN`), under 80 %, from 80 %, or at the limit. Nothing used of a zero limit is normal. */
export function usageLevel (value: number, maximum: number | null): UsageLevel {
  if (maximum === null || !Number.isFinite(maximum)) {
    return 'none'
  }
  if (maximum <= 0) {
    return value > 0 ? 'full' : 'normal'
  }
  const ratio = value / maximum
  if (ratio >= 1) {
    return 'full'
  }
  return ratio >= 0.8 ? 'near' : 'normal'
}

/** The theme colour of a level. */
export const LEVEL_COLORS: Record<UsageLevel, 'success' | 'warning' | 'error' | undefined> = {
  none: undefined,
  normal: 'success',
  near: 'warning',
  full: 'error',
}
