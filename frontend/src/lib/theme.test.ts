import { describe, expect, it } from 'vitest'
import { DARK_LIFT_DEFAULT, DARK_LIFT_MAX, initTheme, setDarkLift, setThemePreference, toggleTheme } from '@/lib/theme'

/**
 * Light and dark.
 *
 * The theme is an attribute on the document root that every colour in the
 * stylesheet keys off, and a preference remembered per browser.
 */
describe('theme', () => {
  it('starts from the system, which here has no preference, so light', () => {
    initTheme()

    expect(document.documentElement.dataset.theme).toBe('light')
  })

  it('applies and remembers an explicit choice', () => {
    setThemePreference('dark')

    expect(document.documentElement.dataset.theme).toBe('dark')
    expect(localStorage.getItem('habitat.theme')).toBe('dark')
  })

  it('toggles between the two', () => {
    setThemePreference('light')
    toggleTheme()

    expect(document.documentElement.dataset.theme).toBe('dark')

    toggleTheme()

    expect(document.documentElement.dataset.theme).toBe('light')
  })

  it('restores the remembered choice on the next visit', () => {
    localStorage.setItem('habitat.theme', 'dark')

    initTheme()

    expect(document.documentElement.dataset.theme).toBe('dark')
  })

  it('lightens the dark theme a little by default, on the root before the first render', () => {
    initTheme()

    expect(document.documentElement.style.getPropertyValue('--dark-lift')).toBe(`${DARK_LIFT_DEFAULT}%`)
    expect(DARK_LIFT_DEFAULT).toBeGreaterThan(0)
  })

  it('applies and remembers a brightness, kept within its range, and forgets the default', () => {
    setDarkLift(9)
    expect(document.documentElement.style.getPropertyValue('--dark-lift')).toBe('9%')
    expect(localStorage.getItem('habitat.theme.darkLift')).toBe('9')

    setDarkLift(99)
    expect(document.documentElement.style.getPropertyValue('--dark-lift')).toBe(`${DARK_LIFT_MAX}%`)

    setDarkLift(DARK_LIFT_DEFAULT)
    expect(localStorage.getItem('habitat.theme.darkLift')).toBeNull()
  })

  it('restores the remembered brightness on the next visit, and ignores nonsense', () => {
    localStorage.setItem('habitat.theme.darkLift', '0')
    initTheme()
    expect(document.documentElement.style.getPropertyValue('--dark-lift')).toBe('0%')

    localStorage.setItem('habitat.theme.darkLift', 'very dark')
    initTheme()
    expect(document.documentElement.style.getPropertyValue('--dark-lift')).toBe(`${DARK_LIFT_DEFAULT}%`)
  })
})
