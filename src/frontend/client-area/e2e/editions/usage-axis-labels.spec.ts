import type { Page } from '@playwright/test'
import { EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// My Server graphs: no x axis label may cover its neighbour, on the wide CPU graph or the four half-width ones. The first label
// carries the date, so it is the widest.
// Run: `E2E_PORT=4194 npx playwright test e2e/editions/usage-axis-labels.spec.ts`.

test.use({ timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

const GRAPH_KEYS = ['cpu-percent', 'disk-throughput', 'disk-iops', 'network-traffic', 'network-pps']

interface LabelBox {
  text: string
  left: number
  right: number
}

async function axisLabels (page: Page, key: string): Promise<LabelBox[]> {
  return page.getByTestId(`graphs-chart-${key}`).locator('.apexcharts-xaxis-texts-g text').evaluateAll(elements => elements
    .filter(element => (element.textContent ?? '').trim() !== '')
    .map(element => {
      const box = element.getBoundingClientRect()
      const lines = [...element.querySelectorAll('tspan')].map(line => line.textContent ?? '')
      return { text: lines.join(' / '), left: box.left, right: box.right }
    })
    .toSorted((a, b) => a.left - b.left))
}

for (const width of [1920, 1440, 1280, 1024, 960, 390]) {
  test(`x axis labels do not overlap at ${width} px`, async ({ page, editions }) => {
    await page.setViewportSize({ width, height: 900 })
    await openAs(page, editions, EDITIONS.community, '/my-server')
    for (const key of GRAPH_KEYS) {
      await expect(page.getByTestId(`graphs-chart-${key}`).locator('.apexcharts-xaxis-texts-g text').first()).toBeAttached()
      const labels = await axisLabels(page, key)
      expect(labels.length, `${key}: labels shown`).toBeGreaterThanOrEqual(2)
      for (let index = 1; index < labels.length; index++) {
        const previous = labels[index - 1]!
        const label = labels[index]!
        expect(label.left, `${key}: "${previous.text}" covers "${label.text}"`).toBeGreaterThanOrEqual(previous.right + 4)
      }
    }
  })
}
