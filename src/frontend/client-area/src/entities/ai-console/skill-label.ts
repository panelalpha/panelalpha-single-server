// A skill has an id, not a label: its folder name (`domains-and-ssl`, the `name:` of its `SKILL.md`), and the console shows it
// as the words of that name. A word the name writes lowercase is not always a word: `ssl`, `dns` and `api` are acronyms and
// read wrong title-cased ("Domains and ssl").

/**
 * The words of a skill id with their own spelling. An acronym (`ssl`) stays uppercase, a brand keeps its own capitals
 * (`wordpress` → `WordPress`). Every other word is lowercase, and the first one is capitalised. Add an entry when a skill needs one.
 */
export const SKILL_WORDS: Readonly<Record<string, string>> = {
  ai: 'AI',
  api: 'API',
  cdn: 'CDN',
  css: 'CSS',
  db: 'DB',
  dns: 'DNS',
  ftp: 'FTP',
  github: 'GitHub',
  html: 'HTML',
  http: 'HTTP',
  https: 'HTTPS',
  js: 'JS',
  json: 'JSON',
  mcp: 'MCP',
  mysql: 'MySQL',
  panelalpha: 'PanelAlpha',
  php: 'PHP',
  seo: 'SEO',
  sftp: 'SFTP',
  smtp: 'SMTP',
  sql: 'SQL',
  ssh: 'SSH',
  ssl: 'SSL',
  sso: 'SSO',
  tls: 'TLS',
  url: 'URL',
  woo: 'Woo',
  woocommerce: 'WooCommerce',
  wp: 'WP',
  wordpress: 'WordPress',
}

/**
 * The label of a skill id: its words, each with its own spelling and the first letter of the sentence capitalised.
 * `domains-and-ssl` → `Domains and SSL`, `deploy-app` → `Deploy app`, `wordpress-mcp` → `WordPress MCP`.
 */
export function skillLabel (name: string): string {
  const words = name
    .split(/[-_\s]+/)
    .filter(word => word !== '')
    .map(word => SKILL_WORDS[word.toLowerCase()] ?? word.toLowerCase())

  if (words.length === 0) {
    return ''
  }

  const first = words[0]!
  // A brand or an acronym keeps its capitals ("WordPress MCP" stays, "ssl" alone still reads "SSL").
  words[0] = first === first.toUpperCase() ? first : first.charAt(0).toUpperCase() + first.slice(1)

  return words.join(' ')
}
