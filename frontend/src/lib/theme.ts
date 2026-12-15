import { useSyncExternalStore } from 'react'

/**
 * Light and dark themes.
 *
 * A module-level store rather than a context provider, so any component can
 * read or change the theme without the tree having to be wrapped — which also
 * keeps the test harness, which renders screens with the real providers only,
 * unchanged.
 *
 * The preference is remembered per browser. "system" follows the operating
 * system and keeps following it if it changes while the app is open.
 */

export type ThemePreference = 'light' | 'dark' | 'system'
export type Theme = 'light' | 'dark'

const STORAGE_KEY = 'habitat.theme'

const listeners = new Set<() => void>()

function readPreference(): ThemePreference {
  try {
    const stored = localStorage.getItem(STORAGE_KEY)
    if (stored === 'light' || stored === 'dark' || stored === 'system') return stored
  } catch {
    // Storage can be unavailable (private windows, blocked site data).
  }
  return 'system'
}

function systemTheme(): Theme {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return 'light'
  return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
}

let preference: ThemePreference = 'system'
let resolved: Theme = 'light'

function apply() {
  resolved = preference === 'system' ? systemTheme() : preference
  document.documentElement.dataset.theme = resolved
  document
    .querySelector('meta[name="theme-color"]')
    ?.setAttribute('content', resolved === 'dark' ? '#141a11' : '#1e271b')
  listeners.forEach((listener) => listener())
}

/*
 * How light the dark theme's backgrounds and surfaces are.
 *
 * A percentage of white mixed into the dark palette (see tokens.css), set as
 * `--dark-lift` on the document root. 0 is the original, deepest palette; the
 * default sits a little above it, because the original read as too dark on
 * most screens. The faint and muted text is lifted with the surfaces, so it
 * keeps its contrast at every step. Remembered per browser, like the theme,
 * and applied at start-up with it, so the page never flashes the default.
 */
export const DARK_LIFT_DEFAULT = 4
export const DARK_LIFT_MIN = 0
export const DARK_LIFT_MAX = 12

const LIFT_KEY = 'habitat.theme.darkLift'
let darkLift = DARK_LIFT_DEFAULT

function readDarkLift(): number {
  try {
    const stored = localStorage.getItem(LIFT_KEY)
    if (stored !== null && stored !== '') {
      const value = Number(stored)
      if (Number.isFinite(value)) return clampLift(value)
    }
  } catch {
    // Storage can be unavailable; the default stands.
  }
  return DARK_LIFT_DEFAULT
}

function clampLift(value: number): number {
  return Math.min(DARK_LIFT_MAX, Math.max(DARK_LIFT_MIN, Math.round(value)))
}

function applyDarkLift() {
  document.documentElement.style.setProperty('--dark-lift', `${darkLift}%`)
  listeners.forEach((listener) => listener())
}

/** Change the dark theme's lightness, from {@link DARK_LIFT_MIN} (darkest) to {@link DARK_LIFT_MAX}. */
export function setDarkLift(next: number) {
  darkLift = clampLift(next)
  try {
    if (darkLift === DARK_LIFT_DEFAULT) localStorage.removeItem(LIFT_KEY)
    else localStorage.setItem(LIFT_KEY, String(darkLift))
  } catch {
    // Not remembered, but still applied for this visit.
  }
  applyDarkLift()
}

export function useDarkLift(): number {
  return useSyncExternalStore(subscribe, () => darkLift, () => DARK_LIFT_DEFAULT)
}

/** Called once at start-up, before the first render, so nothing flashes. */
export function initTheme() {
  preference = readPreference()
  darkLift = readDarkLift()
  document.documentElement.style.setProperty('--dark-lift', `${darkLift}%`)
  apply()

  if (typeof window.matchMedia === 'function') {
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
      if (preference === 'system') apply()
    })
  }
}

export function setThemePreference(next: ThemePreference) {
  preference = next
  try {
    localStorage.setItem(STORAGE_KEY, next)
  } catch {
    // Not remembered, but still applied for this visit.
  }
  apply()
}

export function toggleTheme() {
  setThemePreference(resolved === 'dark' ? 'light' : 'dark')
}

function subscribe(listener: () => void) {
  listeners.add(listener)
  return () => listeners.delete(listener)
}

export function useTheme(): { theme: Theme; preference: ThemePreference } {
  const theme = useSyncExternalStore(subscribe, () => resolved, (): Theme => 'light')
  const pref = useSyncExternalStore(subscribe, () => preference, (): ThemePreference => 'system')

  return { theme, preference: pref }
}
