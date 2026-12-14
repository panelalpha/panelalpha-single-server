import type { Locator } from '@playwright/test'
import { expect } from '@playwright/test'

interface HintMeasure {
  text: string
  iconOffset: number
  glyphOffset: number
  lineHeightGap: number | null
  box: { width: number, height: number }
  orphan: boolean
}

/**
 * Checks every `.feature-checks__hint` inside `container` in the real layout:
 * - the icon centre is on the centre of the last line box (within 0.5px) and on the centre of the last word's glyph box (within 1px;
 *   Chromium rounds the font ascent and descent, so the glyph box can sit up to about 1px off the line box centre),
 * - a one-line item is as high as its `line-height` (skipped with `allowWrap` when the text wraps),
 * - the button box is 24 x 24,
 * - the button sits on the line of the last word (the icon is not alone on a new line).
 * It fails with the measured offsets in the message.
 */
export async function expectHintsCentred (container: Locator, opts: { allowWrap?: boolean } = {}): Promise<void> {
  const hints = container.locator('.feature-checks__hint')
  expect(await hints.count(), 'the container shows at least one hint button').toBeGreaterThan(0)

  const measures = await container.evaluate((root): HintMeasure[] => {
    return Array.from(root.querySelectorAll<HTMLElement>('.feature-checks__hint')).map(button => {
      const tail = button.parentElement!
      const line = tail.parentElement!
      const textNode = Array.from(tail.childNodes).find(node => node.nodeType === Node.TEXT_NODE && (node.textContent ?? '').length > 0)!
      const range = document.createRange()
      range.selectNodeContents(textNode)
      const rects = Array.from(range.getClientRects())
      const lastRect = rects.at(-1)!
      const svg = button.querySelector('svg')!.getBoundingClientRect()
      const box = button.getBoundingClientRect()
      const lineHeight = Number.parseFloat(getComputedStyle(line).lineHeight)
      const glyphCentre = lastRect.top + lastRect.height / 2
      // The last line box: the text rect may sit a little off its line box (rounded font metrics), so the index comes from a rounded ratio.
      const lineTop = line.getBoundingClientRect().top
      const lineIndex = Math.max(0, Math.round((lastRect.top + lastRect.height / 2 - lineTop - lineHeight / 2) / lineHeight))
      const lineCentre = lineTop + (lineIndex + 0.5) * lineHeight
      return {
        text: line.textContent ?? '',
        iconOffset: svg.top + svg.height / 2 - lineCentre,
        glyphOffset: svg.top + svg.height / 2 - glyphCentre,
        // A wrapped item is about two line heights high: only a one-line item is compared with its line height.
        lineHeightGap: line.getBoundingClientRect().height < lineHeight * 1.5 ? line.getBoundingClientRect().height - lineHeight : null,
        box: { width: box.width, height: box.height },
        // The button must start inside the vertical range of the last text rect (a wrapped icon would start below it).
        orphan: box.top > lastRect.bottom - 0.5 || box.bottom < lastRect.top + 0.5,
      }
    })
  })

  for (const m of measures) {
    const label = `"${m.text}"`
    expect(Math.abs(m.iconOffset), `${label}: icon centre is ${m.iconOffset.toFixed(2)}px from the line centre`).toBeLessThanOrEqual(0.5)
    expect(Math.abs(m.glyphOffset), `${label}: icon centre is ${m.glyphOffset.toFixed(2)}px from the text centre`).toBeLessThanOrEqual(1)
    expect(m.box, `${label}: button box`).toEqual({ width: 24, height: 24 })
    expect(m.orphan, `${label}: the icon is not on the line of its last word`).toBe(false)
    if (!opts.allowWrap || m.lineHeightGap !== null) {
      expect(m.lineHeightGap, `${label}: the line must be one line high`).not.toBeNull()
      expect(Math.abs(m.lineHeightGap!), `${label}: line is ${m.lineHeightGap?.toFixed(2)}px off its line-height`).toBeLessThanOrEqual(0.5)
    }
  }
}
