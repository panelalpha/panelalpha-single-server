import { describe, expect, it } from 'vitest'
import { markdownSegments, renderMarkdown } from './markdown'
import { isMarkdownHref, sanitizeHtml } from './sanitize-html'

function parse (html: string): HTMLDivElement {
  const root = document.createElement('div')
  root.innerHTML = html
  return root
}

describe('renderMarkdown', () => {
  it('renders the usual Markdown of an answer', () => {
    const root = parse(renderMarkdown('# Title\n\nSome **bold** and *em* text with `code`.\n\n- one\n- two\n\n> quote\n\n| a | b |\n|---|---|\n| 1 | 2 |'))
    expect(root.querySelector('h1')?.textContent).toBe('Title')
    expect(root.querySelector('strong')?.textContent).toBe('bold')
    expect(root.querySelector('em')?.textContent).toBe('em')
    expect(root.querySelector('code')?.textContent).toBe('code')
    expect(root.querySelectorAll('li')).toHaveLength(2)
    expect(root.querySelector('blockquote')).not.toBeNull()
    expect(root.querySelectorAll('td')).toHaveLength(2)
  })

  it('strips a script and shows raw HTML as text', () => {
    const html = renderMarkdown('Hello <script>alert(1)</script> <b onclick="x()">b</b>')
    const root = parse(html)
    expect(root.querySelector('script')).toBeNull()
    expect(root.querySelector('b')).toBeNull()
    expect(root.textContent).toContain('<script>alert(1)</script>')
    expect(root.querySelectorAll('[onclick]')).toHaveLength(0)
    expect(html).not.toMatch(/<b\b/)
  })

  it('drops an external image and keeps one from the console files', () => {
    const root = parse(renderMarkdown('![pixel](https://evil.test/p.gif)\n\n![shot](/api/ai-console/conversations/c1/files/tool-1.png)'))
    const images = [...root.querySelectorAll('img')]
    expect(images).toHaveLength(1)
    expect(images[0]!.getAttribute('src')).toBe('/api/ai-console/conversations/c1/files/tool-1.png')
    expect(root.textContent).toContain('pixel')
  })

  it('opens links in a new tab and drops other schemes', () => {
    const root = parse(renderMarkdown('[docs](https://panelalpha.com) [rel](/projects) [bad](javascript:alert(1)) [data](data:text/html,x)'))
    const links = [...root.querySelectorAll('a')]
    expect(links[0]!.getAttribute('href')).toBe('https://panelalpha.com')
    expect(links[0]!.getAttribute('target')).toBe('_blank')
    expect(links[0]!.getAttribute('rel')).toBe('noopener noreferrer')
    expect(links[1]!.getAttribute('href')).toBe('/projects')
    expect(links.slice(2).map(link => link.getAttribute('href'))).toEqual([null, null])
  })

  it('keeps a code block as pre > code', () => {
    const root = parse(renderMarkdown('```bash\nls -la\n```'))
    expect(root.querySelector('pre code')?.textContent).toBe('ls -la\n')
  })
})

describe('markdownSegments', () => {
  it('splits code blocks out of the HTML runs, in order', () => {
    const segments = markdownSegments('Run this:\n\n```sh\nnpm ci\n```\n\nThen done.')
    expect(segments.map(segment => segment.kind)).toEqual(['html', 'code', 'html'])
    expect(segments[1]).toEqual({ kind: 'code', code: 'npm ci', lang: 'sh' })
    expect(sanitizeHtml((segments[0] as { html: string }).html, 'markdown')).toBe('<p>Run this:</p>\n')
  })

  it('gives nothing for an empty answer', () => {
    expect(markdownSegments('')).toEqual([])
    expect(markdownSegments(null)).toEqual([])
  })
})

describe('sanitizeHtml markdown profile', () => {
  it('drops an image outside the console files, also through a path trick or a data URL', () => {
    expect(sanitizeHtml('<img src="https://evil.test/x.png">', 'markdown')).toBe('')
    expect(sanitizeHtml('<img src="/api/ai-console/../admin/x.png">', 'markdown')).toBe('')
    expect(sanitizeHtml('<img src="data:image/png;base64,AAAA">', 'markdown')).toBe('')
    expect(sanitizeHtml('<img src=x onerror=alert(1)>', 'markdown')).toBe('')
  })

  it('keeps no class or style', () => {
    expect(sanitizeHtml('<p class="position-fixed" style="color:red">x</p>', 'markdown')).toBe('<p>x</p>')
  })

  it('accepts http, https and relative links only', () => {
    expect(['https://a.test', 'https://a.test', '/x', 'x/y', '#top', '?q=1'].every(href => isMarkdownHref(href))).toBe(true)
    expect(['javascript:x', 'mailto:a@b.c', '//evil.test', 'data:text/html,x'].some(href => isMarkdownHref(href))).toBe(false)
  })
})
