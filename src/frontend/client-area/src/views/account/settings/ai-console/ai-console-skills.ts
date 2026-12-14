import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
import type { ConsoleSkill, SkillSource } from '@/entities/ai-console/ai-console-settings.api'

// Settings > AI Console > Skills: how a skill's source is shown, and the commit as GitHub shortens it.

/** The chip colour of each source: the built-in fallback grey, PanelAlpha's own the brand colour, the server's own purple. */
const SOURCE_STATUS: Record<SkillSource, StatusLabelStatus> = {
  'built-in': 'gray',
  'panelalpha': 'primary',
  'custom': 'purple',
}

/** A skill without a source (an older server) is a built-in one: before the sync there were only those and the server's own. */
export function skillSource (skill: ConsoleSkill): SkillSource {
  return skill.source && skill.source in SOURCE_STATUS ? skill.source : 'built-in'
}

export function sourceStatus (source: SkillSource): StatusLabelStatus {
  return SOURCE_STATUS[source]
}

/** The translation key of a source's label. */
export function sourceLabelKey (source: SkillSource): string {
  return {
    'built-in': 'heading.aiConsole.skills.source.builtIn',
    'panelalpha': 'heading.aiConsole.skills.source.panelalpha',
    'custom': 'heading.aiConsole.skills.source.custom',
  }[source]
}

/** The seven characters GitHub shows of a commit. */
export function shortCommit (commit: string | null | undefined): string {
  return commit ? commit.slice(0, 7) : ''
}
