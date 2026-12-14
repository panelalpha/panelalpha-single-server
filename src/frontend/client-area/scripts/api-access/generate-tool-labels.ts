// `node scripts/api-access/generate-tool-labels.ts <engine-catalog.json> <translation.json> [--prune]`: writes the English labels of
// the Engine's MCP commands and REST operations into the translation file. The dump is `{"mcp": [{name, summary}], "rest": [{key, summary}]}`
// (the rows of `GET /mcp-tokens/commands` and `GET /api-tokens/operations`); `--prune` also drops labels the dump no longer has.
import { readFileSync, writeFileSync } from 'node:fs'
import { type CatalogDump, formatTranslation, mergeLabels, type Translation } from './tool-labels.ts'

const args = process.argv.slice(2)
const prune = args.includes('--prune')
const [dumpPath, translationPath] = args.filter(arg => arg !== '--prune')

if (!dumpPath || !translationPath) {
  console.error('Usage: node scripts/api-access/generate-tool-labels.ts <engine-catalog.json> <translation.json> [--prune]')
  process.exitCode = 2
} else {
  const dump = JSON.parse(readFileSync(dumpPath, 'utf8')) as CatalogDump
  const translation = JSON.parse(readFileSync(translationPath, 'utf8')) as Translation
  const result = mergeLabels(translation, dump, prune)
  writeFileSync(translationPath, formatTranslation(result.translation))
  console.log(`apiAccess.tools: ${dump.mcp.length}, apiAccess.operations: ${dump.rest.length}; added ${result.added}, changed ${result.changed}, removed ${result.removed}.`)
}
