/*
 * Makes all browser icons in public/ from the master logo.
 *
 * Run: node scripts/brand/make-browser-icons.ts
 *
 * Reads src/shared/ui/assets/brand/panelalpha-logo-black.svg, keeps the icon (paths 1 and 2),
 * crops it to a square and draws PNGs with headless Chrome.
 * Set CHROME_BIN to use another browser binary (default: google-chrome).
 * No npm dependency.
 */
import { spawnSync } from 'node:child_process'
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'

const root = resolve(import.meta.dirname, '..', '..')
const masterFile = join(root, 'src/shared/ui/assets/brand/panelalpha-logo-black.svg')
const outDir = join(root, 'public')
const chrome = process.env.CHROME_BIN || 'google-chrome'

// Square box around the icon. Same value as the viewBox of `panelalpha-mark.svg`.
const SQUARE_VIEWBOX = '-0.42 -1.02 50 50'

const PNG_FILES: Record<string, number> = {
  'favicon-16.png': 16,
  'favicon-32.png': 32,
  'favicon-64.png': 64,
  'favicon-96.png': 96,
  'favicon-120.png': 120,
  'favicon-152.png': 152,
  'favicon-196.png': 196,
  'apple-touch-icon.png': 180,
  'android-chrome-192x192.png': 192,
  'android-chrome-512x512.png': 512,
  'mstile-150x150.png': 270,
}
const ICO_SIZES = [48, 32, 16]

let tmp: string | null = null

function fail (message: string): never {
  if (tmp) {
    rmSync(tmp, { recursive: true, force: true })
  }
  throw new Error(`make-browser-icons: ${message}`)
}

// read the master
const master = readFileSync(masterFile, 'utf8')
const pathTags = master.match(/<path\b[^>]*>/g)
if (!pathTags || pathTags.length < 2) {
  fail('master has fewer than 2 paths')
}
const iconPaths = pathTags.slice(0, 2)
const gradients = master.match(/<linearGradient\b[\s\S]*?<\/linearGradient>/g)
if (!gradients || gradients.length < 2) {
  fail('master has no gradients')
}
const defs = `<defs>${gradients.slice(0, 2).join('')}</defs>`
const dOf = (tag: string): string | undefined => /\sd="([^"]+)"/.exec(tag)?.[1]
const iconD = dOf(iconPaths[0]!)
const glyphD = dOf(iconPaths[1]!)
if (!iconD || !glyphD) {
  fail('path data not found')
}

const iconSvg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${SQUARE_VIEWBOX}" width="50" height="50">${defs}${iconPaths.join('')}</svg>`

// draw PNGs with headless Chrome
const sizes = Array.from(new Set([...Object.values(PNG_FILES), ...ICO_SIZES])).toSorted((a, b) => a - b)
const workDir = mkdtempSync(join(tmpdir(), 'pa-icons-'))
tmp = workDir
const svgUri = `data:image/svg+xml;base64,${Buffer.from(iconSvg).toString('base64')}`
const html = '<!doctype html><meta charset="utf-8"><body><pre id="out">pending</pre><script>'
  + `const sizes=${JSON.stringify(sizes)};`
  + 'const img=new Image();'
  + 'img.onload=()=>{const r={};for(const s of sizes){const c=document.createElement("canvas");'
  + 'c.width=s;c.height=s;const x=c.getContext("2d");x.imageSmoothingQuality="high";'
  + 'x.drawImage(img,0,0,s,s);r[s]=c.toDataURL("image/png");}'
  + 'document.getElementById("out").textContent=JSON.stringify(r);};'
  + 'img.onerror=()=>{document.getElementById("out").textContent="error";};'
  + `img.src="${svgUri}";`
  + '</script>'
const htmlFile = join(workDir, 'draw.html')
writeFileSync(htmlFile, html)

const run = spawnSync(chrome, [
  '--headless=new',
  '--no-sandbox',
  '--disable-gpu',
  `--user-data-dir=${join(workDir, 'profile')}`,
  '--virtual-time-budget=20000',
  '--timeout=20000',
  '--dump-dom',
  `file://${htmlFile}`,
], { encoding: 'utf8', maxBuffer: 256 * 1024 * 1024, timeout: 300_000 })
if (run.error) {
  fail(`cannot run ${chrome}: ${run.error.message}`)
}
const found = /<pre id="out">([\s\S]*?)<\/pre>/.exec(run.stdout)
if (!found || found[1] === 'pending' || found[1] === 'error') {
  fail(`Chrome did not draw the icons (${found ? found[1] : 'no output'})`)
}
const decoded = JSON.parse(found[1]!.replaceAll('&quot;', '"').replaceAll('&amp;', '&')) as Record<string, string>
const png = new Map<number, Buffer>()
for (const size of sizes) {
  const uri = decoded[String(size)]
  if (!uri?.startsWith('data:image/png;base64,')) {
    fail(`missing PNG for size ${size}`)
  }
  png.set(size, Buffer.from(uri.slice('data:image/png;base64,'.length), 'base64'))
}
rmSync(workDir, { recursive: true, force: true })
tmp = null

function pngOf (size: number): Buffer {
  return png.get(size) ?? fail(`missing PNG for size ${size}`)
}

// check before any write: every PNG is square and has the expected size
let bad = 0
for (const [name, size] of Object.entries(PNG_FILES)) {
  const buf = pngOf(size)
  const ok = buf.length > 24 && buf.toString('latin1', 1, 4) === 'PNG'
  const w = ok ? buf.readUInt32BE(16) : -1
  const h = ok ? buf.readUInt32BE(20) : -1
  if (w !== size || h !== size) {
    console.error(`${name}: expected ${size}x${size}, got ${w}x${h}`)
    bad++
  }
}
for (const size of ICO_SIZES) {
  const buf = pngOf(size)
  if (buf.length < 24 || buf.readUInt32BE(16) !== size || buf.readUInt32BE(20) !== size) {
    console.error(`favicon.ico frame ${size} has the wrong size`)
    bad++
  }
}
if (bad) {
  fail(`${bad} icon(s) have the wrong size, nothing was written`)
}

// write PNG files
for (const [name, size] of Object.entries(PNG_FILES)) {
  writeFileSync(join(outDir, name), pngOf(size))
}

// write favicon.ico (PNG frames)
const headerSize = 6 + 16 * ICO_SIZES.length
const header = Buffer.alloc(headerSize)
header.writeUInt16LE(0, 0) // reserved
header.writeUInt16LE(1, 2) // type: icon
header.writeUInt16LE(ICO_SIZES.length, 4)
let offset = headerSize
for (const [i, size] of ICO_SIZES.entries()) {
  const entry = 6 + 16 * i
  const frame = pngOf(size)
  header.writeUInt8(size >= 256 ? 0 : size, entry) // width
  header.writeUInt8(size >= 256 ? 0 : size, entry + 1) // height
  header.writeUInt8(0, entry + 2) // palette
  header.writeUInt8(0, entry + 3) // reserved
  header.writeUInt16LE(1, entry + 4) // planes
  header.writeUInt16LE(32, entry + 6) // bits per pixel
  header.writeUInt32LE(frame.length, entry + 8)
  header.writeUInt32LE(offset, entry + 12)
  offset += frame.length
}
writeFileSync(join(outDir, 'favicon.ico'), Buffer.concat([header, ...ICO_SIZES.map(size => pngOf(size))]))

// write safari-pinned-tab.svg (one colour, glyph cut out)
const pinned = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${SQUARE_VIEWBOX}" width="50" height="50">\n`
  + `  <path fill="#000000" fill-rule="evenodd" d="${iconD} ${glyphD}"/>\n`
  + '</svg>\n'
writeFileSync(join(outDir, 'safari-pinned-tab.svg'), pinned)

console.log(`Wrote ${Object.keys(PNG_FILES).length} PNG files, favicon.ico and safari-pinned-tab.svg to public/`)
