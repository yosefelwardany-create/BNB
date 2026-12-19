import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * Habitat on a phone behaves like an app, not a zoomed-in web page.
 *
 * iOS zooms the whole page in when a field with text under 16px is focused,
 * and leaves it zoomed and shifted sideways: the inbox's reply box did that,
 * cutting the conversation off at the left. mobile.css lifts every field to
 * 16px on a touch screen with one !important rule, so a field added later is
 * covered without anyone remembering. Only another !important can beat it,
 * which is what these tests watch. And pinch zoom stays the reader's own: the
 * viewport never takes it away.
 */
// Read from disk: imported into a test, a stylesheet arrives empty. The
// suite runs from the frontend's own folder.
const styles = join(process.cwd(), 'src', 'styles')
const indexHtml = join(process.cwd(), 'index.html')

type Rule = { file: string; selector: string; body: string; at: string[] }

/** Every style rule in a stylesheet, with the at-rules (media queries) around it. */
function rulesOf(file: string, css: string): Rule[] {
  const text = css.replace(/\/\*[\s\S]*?\*\//g, '')
  const rules: Rule[] = []
  const open: { prelude: string; start: number }[] = []
  let mark = 0
  for (let i = 0; i < text.length; i++) {
    const char = text[i]
    if (char === '"' || char === "'") {
      const end = text.indexOf(char, i + 1)
      i = end < 0 ? text.length : end
    } else if (char === '{') {
      open.push({ prelude: text.slice(mark, i).trim(), start: i + 1 })
      mark = i + 1
    } else if (char === '}') {
      const block = open.pop()
      if (block !== undefined && !block.prelude.startsWith('@')) {
        rules.push({
          file,
          selector: block.prelude.replace(/\s+/g, ' '),
          body: text.slice(block.start, i),
          at: open.map((outer) => outer.prelude).filter((prelude) => prelude.startsWith('@')),
        })
      }
      mark = i + 1
    } else if (char === ';') {
      mark = i + 1
    }
  }
  return rules
}

function allRules(): Rule[] {
  return readdirSync(styles)
    .filter((file) => file.endsWith('.css'))
    .flatMap((file) => rulesOf(file, readFileSync(join(styles, file), 'utf8')))
}

/** The font size a rule sets, in px when it can tell, and whether it is !important. */
function fontSizeOf(rule: Rule): { px: number | null; important: boolean } | null {
  const match = rule.body.match(/(?:^|[;{\s])font-size\s*:\s*([^;!}]+?)\s*(!\s*important)?\s*(?:;|$)/)
  if (match === null) return null
  const value = (match[1] ?? '').trim()
  const px = /^[\d.]+px$/.test(value)
    ? parseFloat(value)
    : /^[\d.]+rem$/.test(value)
      ? parseFloat(value) * 16
      : null
  return { px, important: match[2] !== undefined }
}

// A text field, a select, a text area or an editable block: the element the
// selector styles (its last part) is one, not an ancestor of one.
const FIELD =
  /(?:^|[\s>+~(,])(?:input(?!\[type=['"]?(?:checkbox|radio|range|color|file|button|submit|reset|image|hidden)\b)|select|textarea)(?![\w-])|\[contenteditable/

function stylesAField(rule: Rule): boolean {
  return rule.selector
    .split(',')
    .map((part) => part.trim())
    .filter((part) => !part.includes('::'))
    .some((part) => FIELD.test(' ' + (part.split(/\s*[\s>+~]\s*/).pop() ?? '')))
}

describe('form text on a touch screen', () => {
  const rules = allRules()

  it('lifts every field to 16px with one rule for touch screens', () => {
    const lift = rules.filter(
      (rule) =>
        rule.file === 'mobile.css' &&
        rule.at.some((at) => /\(pointer:\s*coarse\)/.test(at) && /\(any-pointer:\s*coarse\)/.test(at)) &&
        ['input', 'select', 'textarea', 'contenteditable'].every((name) => rule.selector.includes(name)),
    )

    expect(lift).toHaveLength(1)
    const [rule] = lift
    expect(rule?.selector.startsWith(':where(')).toBe(true)
    expect(rule && fontSizeOf(rule)).toEqual({ px: 16, important: true })
  })

  it('has no field text under 16px that could win over it', () => {
    const small = rules
      .filter(stylesAField)
      .filter((rule) => {
        const size = fontSizeOf(rule)
        return size !== null && size.important && size.px !== null && size.px < 16
      })
      .map((rule) => `${rule.file}: ${rule.selector}`)

    expect(small).toEqual([])
  })

  it('keeps a field designed larger than 16px at its size, with !important', () => {
    const shrunk = rules
      .filter(stylesAField)
      .filter((rule) => {
        const size = fontSizeOf(rule)
        return size !== null && !size.important && size.px !== null && size.px > 16
      })
      .map((rule) => `${rule.file}: ${rule.selector}`)

    expect(shrunk).toEqual([])
    // The sign-in code is the one today.
    const code = rules.find((rule) => rule.selector === '.login__code')
    expect(code && fontSizeOf(code)).toEqual({ px: 20, important: true })
  })

  it('is loaded by the app', () => {
    expect(readFileSync(join(styles, 'app.css'), 'utf8')).toMatch(/@import\s+['"]\.\/mobile\.css['"]/)
  })
})

describe('the viewport', () => {
  const html = readFileSync(indexHtml, 'utf8').replace(/<!--[\s\S]*?-->/g, '')
  const metas = [...html.matchAll(/<meta\s+name=["']viewport["']\s+content=["']([^"']*)["']/g)]
  const content = metas[0]?.[1] ?? ''
  const settings: Record<string, string> = Object.fromEntries(
    content.split(',').map((pair) => {
      const [key = '', value = ''] = pair.split('=').map((part) => part.trim().toLowerCase())
      return [key, value]
    }),
  )

  it('is set once', () => {
    expect(metas).toHaveLength(1)
  })

  it('fits the device, edge to edge, and resizes for the keyboard', () => {
    expect(settings).toMatchObject({
      width: 'device-width',
      'viewport-fit': 'cover',
      'interactive-widget': 'resizes-content',
    })
    expect(Number(settings['initial-scale'])).toBe(1)
  })

  it('never takes pinch zoom away', () => {
    expect(settings).not.toHaveProperty('maximum-scale')
    expect(settings).not.toHaveProperty('user-scalable')
    expect(html).not.toMatch(/maximum-scale|user-scalable/i)
  })
})
