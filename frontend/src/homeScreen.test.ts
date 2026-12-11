import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * What an iPhone (and Android) reads when Habitat is added to a home screen.
 * These are static files, so the test reads them as shipped: a renamed icon
 * or a name drifting back to "Habitat PMS" would otherwise only show up on
 * somebody's phone.
 */
const root = process.cwd()
const html = readFileSync(resolve(root, 'index.html'), 'utf8')
const manifest = JSON.parse(readFileSync(resolve(root, 'public/manifest.webmanifest'), 'utf8')) as {
  name: string
  short_name: string
  start_url: string
  scope: string
  display: string
  theme_color: string
  background_color: string
  icons: { src: string; sizes: string; type: string; purpose: string }[]
}

/** A PNG's width and height, from its header. */
function pngSize(path: string): [number, number] {
  const bytes = readFileSync(resolve(root, 'public', path))
  expect(bytes.subarray(1, 4).toString('latin1')).toBe('PNG')

  return [bytes.readUInt32BE(16), bytes.readUInt32BE(20)]
}

describe('home-screen web app', () => {
  it('is called Habitat everywhere a phone looks', () => {
    expect(manifest.name).toBe('Habitat')
    expect(manifest.short_name).toBe('Habitat')
    expect(html).toContain('<meta name="apple-mobile-web-app-title" content="Habitat" />')
    expect(html).toContain('<title>Habitat</title>')
    expect(html).not.toContain('Habitat PMS')
  })

  it('opens on its own, inside the app, in the brand colour', () => {
    expect(manifest.display).toBe('standalone')
    expect(manifest.start_url).toBe('/app/')
    expect(manifest.scope).toBe('/app/')
    expect(manifest.theme_color).toBe('#1e271b')
    expect(manifest.background_color).toBe('#1e271b')
    expect(html).toContain('<meta name="apple-mobile-web-app-capable" content="yes" />')
    expect(html).toContain('<meta name="theme-color" content="#1e271b" />')
    expect(html).toContain('<link rel="manifest" href="/manifest.webmanifest" />')
  })

  it('gives iOS a 180px square icon', () => {
    expect(html).toContain('<link rel="apple-touch-icon" sizes="180x180" href="/icons/apple-touch-icon.png" />')
    expect(pngSize('icons/apple-touch-icon.png')).toEqual([180, 180])
  })

  it('lists 192 and 512 icons and a maskable one, at the sizes they claim', () => {
    const png = manifest.icons.filter((icon) => icon.type === 'image/png')

    expect(png.map((icon) => `${icon.sizes} ${icon.purpose}`)).toEqual([
      '192x192 any',
      '512x512 any',
      '512x512 maskable',
    ])

    for (const icon of png) {
      const [width, height] = icon.sizes.split('x').map(Number)
      expect(pngSize(icon.src)).toEqual([width, height])
    }
  })
})
