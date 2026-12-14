import { Marked, type Token, type Tokens } from 'marked'
import { escapeHtml } from '@/shared/format/escape-html'
import { MARKDOWN_IMAGE_PREFIX, sanitizeHtml } from './sanitize-html'

// Markdown of a language model (AI Console answers) to HTML. `marked` only builds the markup; what reaches the DOM goes through the
// `markdown` profile of `sanitizeHtml` (`v-safe-html:markdown`). Two more limits are set here, before the sanitizer sees anything:
// raw HTML in the source is shown as text (a model answer has no reason to write tags), and an image is kept only when it points
// at the console's own files.

/** A run of the answer: sanitizable HTML, or a fenced / indented code block the view renders itself (with a copy button). */
export type MarkdownSegment
  = | { kind: 'html', html: string }
    | { kind: 'code', code: string, lang: string }

const marked = new Marked({
  gfm: true,
  breaks: false,
  async: false,
  renderer: {
    html ({ text }: Tokens.HTML | Tokens.Tag): string {
      return escapeHtml(text)
    },
    image ({ href, text, title }: Tokens.Image): string {
      if (!href.startsWith(MARKDOWN_IMAGE_PREFIX)) {
        return escapeHtml(text)
      }
      const titleAttribute = title ? ` title="${escapeHtml(title)}"` : ''
      return `<img src="${escapeHtml(href)}" alt="${escapeHtml(text)}"${titleAttribute}>`
    },
  },
})

/** The markup `marked` builds for `tokens`, not sanitized yet. */
function parse (tokens: Token[]): string {
  return marked.parser(tokens)
}

/**
 * Splits the answer into HTML runs and code blocks, in order. The HTML is the raw `marked` output: render it with
 * `v-safe-html:markdown`, which sanitizes it.
 */
export function markdownSegments (source: string | null | undefined): MarkdownSegment[] {
  if (!source) {
    return []
  }
  const segments: MarkdownSegment[] = []
  let pending: Token[] = []
  const flush = (): void => {
    if (pending.length > 0) {
      const html = parse(pending)
      if (html.trim() !== '') {
        segments.push({ kind: 'html', html })
      }
      pending = []
    }
  }
  for (const token of marked.lexer(source)) {
    if (token.type === 'code') {
      flush()
      const code = token as Tokens.Code
      segments.push({ kind: 'code', code: code.text, lang: (code.lang ?? '').trim().split(/\s+/, 1)[0] ?? '' })
    } else {
      pending.push(token)
    }
  }
  flush()
  return segments
}

/** The whole answer as sanitized HTML (code blocks as `<pre><code>`): for a place without copy buttons, like a summary tooltip. */
export function renderMarkdown (source: string | null | undefined): string {
  if (!source) {
    return ''
  }
  return sanitizeHtml(parse(marked.lexer(source)), 'markdown')
}
