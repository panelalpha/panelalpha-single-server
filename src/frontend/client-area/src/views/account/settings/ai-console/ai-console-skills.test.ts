import { describe, expect, it } from 'vitest'
import { shortCommit, skillSource, sourceLabelKey, sourceStatus } from './ai-console-skills'

describe('ai-console-skills', () => {
  it('reads a skill without a source (an older server) as a built-in one', () => {
    expect(skillSource({ name: 'deploy-app', description: 'x' })).toBe('built-in')
    expect(skillSource({ name: 'deploy-app', description: 'x', source: 'panelalpha' })).toBe('panelalpha')
    expect(skillSource({ name: 'deploy-app', description: 'x', source: 'other' as never })).toBe('built-in')
  })

  it('gives each source its chip colour and label', () => {
    expect(['built-in', 'panelalpha', 'custom'].map(source => sourceStatus(source as never))).toEqual(['gray', 'primary', 'purple'])
    expect(sourceLabelKey('panelalpha')).toBe('heading.aiConsole.skills.source.panelalpha')
    expect(sourceLabelKey('built-in')).toBe('heading.aiConsole.skills.source.builtIn')
    expect(sourceLabelKey('custom')).toBe('heading.aiConsole.skills.source.custom')
  })

  it('shortens a commit as GitHub does', () => {
    expect(shortCommit('0e0b7744c1d2e3f4a5b6c7d8e9f00112233445566')).toBe('0e0b774')
    expect(shortCommit(null)).toBe('')
  })
})
