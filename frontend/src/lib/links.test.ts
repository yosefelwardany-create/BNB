import { describe, expect, it } from 'vitest'
import { describeLink } from '@/lib/links'

/**
 * Naming a link from its address.
 *
 * The chip leans on this whenever the document's own title is not known yet,
 * so it has to say something true and short about every address a person
 * might paste — including ones that are not web addresses at all.
 */
describe('describing a link', () => {
  it('names the Google files people link to by what they are', () => {
    expect(describeLink('https://docs.google.com/document/d/1AbC/edit')).toMatchObject({
      kind: 'doc',
      label: 'docs.google.com · Document',
      openable: true,
    })
    expect(describeLink('https://docs.google.com/spreadsheets/d/1AbC/edit#gid=0').label).toBe(
      'docs.google.com · Spreadsheet',
    )
    expect(describeLink('https://docs.google.com/presentation/d/1AbC/edit').kind).toBe('slides')
    expect(describeLink('https://drive.google.com/file/d/1AbC/view').label).toBe('drive.google.com · Drive file')
  })

  it('names a picture by its file, and anything else by its host and first folder', () => {
    expect(describeLink('https://cdn.example.com/agents/alex.jpg')).toMatchObject({
      kind: 'image',
      label: 'cdn.example.com · alex.jpg',
    })
    expect(describeLink('https://www.example.com/house-manual/v2?x=1')).toMatchObject({
      kind: 'link',
      host: 'example.com',
      label: 'example.com · house-manual',
    })
    expect(describeLink('https://example.com/').label).toBe('example.com')
  })

  it('shows what was typed when it is not an address, and never offers to open it', () => {
    expect(describeLink('not a link')).toMatchObject({ kind: 'link', host: null, label: 'not a link', openable: false })
    expect(describeLink('javascript:alert(1)').openable).toBe(false)
  })

  it('survives a malformed escape in a pasted address', () => {
    expect(describeLink('https://example.com/%E0%A4%A/page').label).toBe('example.com · %E0%A4%A')
  })
})
