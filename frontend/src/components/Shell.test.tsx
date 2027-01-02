import { afterEach, describe, expect, it, vi } from 'vitest'
import { act, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Home, Inbox } from 'lucide-react'
import { AppearancePanel } from '@/components/AppearancePanel'
import { Shell } from '@/components/Shell'
import { setMenuFolds } from '@/lib/menuFolds'
import { session } from '@/test/fixtures'
import { renderWithProviders } from '@/test/render'
import { stubApi } from '@/test/server'

/**
 * A bare page, which is Home: no top bar, and a menu that folds away to its
 * icons. Every other page keeps the shell it had.
 */

async function renderShell({ bare = false, settings = false } = {}) {
  stubApi({ 'GET auth/me': { body: session() }, 'GET notifications/unread-count': { body: { data: { unread: 0 } } } })
  const view = renderWithProviders(
    <Shell
      bare={bare}
      header={<strong>Demo Hospitality Group</strong>}
      footer={null}
      commands={[]}
      groups={[
        {
          section: 'Operate',
          items: [
            { to: '/', label: 'Home', icon: Home, end: true },
            { to: '/inbox', label: 'Inbox', icon: Inbox },
          ],
        },
      ]}
    >
      {settings ? <AppearancePanel /> : <p>The page</p>}
    </Shell>,
  )
  const shell = view.container.querySelector('.shell') as HTMLElement
  await screen.findByRole('navigation', { name: 'Main' })

  return { shell, menu: screen.getByRole('navigation', { name: 'Main' }), ...view }
}

afterEach(() => {
  act(() => setMenuFolds(true))
  localStorage.clear()
  vi.unstubAllGlobals()
})

describe('a bare page', () => {
  it('opens with the menu folded and no top bar, and has the bar’s things in the menu', async () => {
    const { shell, menu } = await renderShell({ bare: true })

    expect(shell).toHaveClass('shell--bare', 'shell--collapsed')
    expect(shell.querySelector('.topbar')).toBeNull()
    expect(shell.querySelector('.backdrop')).toBeNull()
    expect(within(menu).getByRole('button', { name: /Open the command palette/ })).toBeInTheDocument()
    expect(within(menu).getByText('Demo Hospitality Group')).toBeInTheDocument()
    await waitFor(() => expect(within(menu).getByRole('button', { name: /^Notifications/ })).toBeInTheDocument())
  })

  it('has the plain palette only while it is open', async () => {
    const { unmount } = await renderShell({ bare: true })
    expect(document.documentElement).toHaveAttribute('data-bare')

    unmount()
    expect(document.documentElement).not.toHaveAttribute('data-bare')
  })

  it('brings the menu out while it is pointed at, and folds it again after', async () => {
    const user = userEvent.setup()
    const { shell, menu } = await renderShell({ bare: true })

    await user.hover(within(menu).getByRole('link', { name: 'Inbox' }))
    expect(shell).toHaveClass('shell--peek')
    expect(shell).not.toHaveClass('shell--collapsed')

    await user.unhover(menu)
    await user.hover(screen.getByText('The page'))
    expect(shell).toHaveClass('shell--collapsed')
    expect(shell).not.toHaveClass('shell--peek')
  })

  it('keeps the menu out once it is asked to', async () => {
    const user = userEvent.setup()
    const { shell, menu } = await renderShell({ bare: true })

    await user.click(within(menu).getByRole('button', { name: 'Expand sidebar' }))
    await user.hover(screen.getByText('The page'))

    expect(shell).not.toHaveClass('shell--collapsed')
    expect(within(menu).getByRole('button', { name: 'Collapse sidebar' })).toBeInTheDocument()
  })
})

describe('any other page', () => {
  it('keeps its top bar and its menu as they were', async () => {
    const { shell } = await renderShell()

    expect(shell).toHaveClass('shell', { exact: true })
    expect(shell.querySelector('.topbar')).not.toBeNull()
    expect(shell.querySelector('.backdrop')).not.toBeNull()
    expect(document.documentElement).not.toHaveAttribute('data-bare')
  })

  it('folds only by its own button, and stays folded when pointed at, whatever Home does', async () => {
    const user = userEvent.setup()
    act(() => setMenuFolds(false))
    const { shell, menu } = await renderShell()

    await user.click(within(menu).getByRole('button', { name: 'Collapse sidebar' }))
    await user.hover(within(menu).getByRole('link', { name: 'Inbox' }))

    expect(shell).toHaveClass('shell shell--collapsed', { exact: true })
    expect(within(menu).getByRole('button', { name: 'Expand sidebar' })).toHaveTextContent('Collapse')
  })
})

describe('the setting for it', () => {
  it('keeps the menu open on Home when it is off, and is remembered in this browser', async () => {
    const user = userEvent.setup()
    const { shell } = await renderShell({ bare: true, settings: true })
    const setting = screen.getByRole('switch', { name: /Fold the menu away on Home/ })
    expect(setting).toBeChecked()
    expect(shell).toHaveClass('shell--collapsed')

    await user.click(setting)
    expect(shell).not.toHaveClass('shell--collapsed')
    expect(screen.queryByRole('button', { name: /(Collapse|Expand) sidebar/ })).not.toBeInTheDocument()
    expect(localStorage.getItem('habitat.menu')).toBe('open')

    await user.click(setting)
    expect(shell).toHaveClass('shell--collapsed')
    expect(localStorage.getItem('habitat.menu')).toBeNull()
  })
})
