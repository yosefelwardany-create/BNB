import { useState } from 'react'
import { describe, expect, it, vi } from 'vitest'
import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { LinkChip, LinkField } from '@/components/LinkChip'

/**
 * A link shown as what it is.
 *
 * The address itself must never be more than a hover or a focus away — the
 * chip is a shorter way of showing it, not a way of hiding it — and editing it
 * has to put the whole address back in front of the person changing it.
 */
const DOC = 'https://docs.google.com/document/d/1AbCdEf/edit'

describe('the link chip', () => {
  it('uses the known title, opens in a new tab and carries the full address', () => {
    render(<LinkChip url={DOC} title="House manual" />)

    const link = screen.getByRole('link', { name: 'House manual' })

    expect(link).toHaveAttribute('href', DOC)
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    expect(link).toHaveAttribute('title', DOC)
    // Read out on focus, which a `title` alone is not.
    expect(link).toHaveAccessibleDescription(DOC)
  })

  it('falls back to a friendly name when no title is known', () => {
    render(<LinkChip url={DOC} title={null} />)

    expect(screen.getByRole('link', { name: 'docs.google.com · Document' })).toBeInTheDocument()
  })

  it('shows something that is not a web address without making it a link', () => {
    render(<LinkChip url="javascript:alert(1)" />)

    expect(screen.queryByRole('link')).not.toBeInTheDocument()
    expect(screen.getByText('javascript:alert(1)', { selector: '.link-chip__label' })).toBeInTheDocument()
  })

  it('offers a pencil only when it can be edited', async () => {
    const onEdit = vi.fn()
    const { rerender } = render(<LinkChip url={DOC} />)

    expect(screen.queryByRole('button')).not.toBeInTheDocument()

    rerender(<LinkChip url={DOC} onEdit={onEdit} editLabel="Change the document" />)
    await userEvent.click(screen.getByRole('button', { name: 'Change the document' }))

    expect(onEdit).toHaveBeenCalledOnce()
  })
})

function Field({ initial = '', disabled = false }: { initial?: string; disabled?: boolean }) {
  const [value, setValue] = useState(initial)

  return (
    <LinkField
      id="kb"
      label="Its knowledge base"
      value={value}
      onChange={setValue}
      disabled={disabled}
      editLabel="Change the link"
    />
  )
}

describe('a link setting', () => {
  it('is a plain box while empty, and a chip once something is entered', async () => {
    render(<Field />)

    const input = screen.getByRole('textbox', { name: 'Its knowledge base' })
    await userEvent.type(input, 'https://example.com/house-manual')

    // Still a box while it is being typed in.
    expect(screen.getByRole('textbox', { name: 'Its knowledge base' })).toHaveFocus()

    await userEvent.tab()

    expect(screen.getByRole('link', { name: 'example.com · house-manual' })).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })

  it('brings the whole address back to edit it', async () => {
    render(<Field initial={DOC} />)

    expect(screen.getByRole('group', { name: 'Its knowledge base' })).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: 'Change the link' }))

    const input = screen.getByRole('textbox', { name: 'Its knowledge base' })
    expect(input).toHaveValue(DOC)
    await waitFor(() => expect(input).toHaveFocus())
  })

  it('cannot be edited when the setting is read-only', () => {
    render(<Field initial={DOC} disabled />)

    expect(screen.getByRole('link', { name: 'docs.google.com · Document' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Change the link' })).not.toBeInTheDocument()
  })
})
