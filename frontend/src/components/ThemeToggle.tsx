import { Moon, Sun } from 'lucide-react'
import { useTheme } from '@/lib/theme'
import { switchTheme } from '@/lib/themeSwitch'

export function ThemeToggle() {
  const { theme } = useTheme()
  const next = theme === 'dark' ? 'light' : 'dark'

  return (
    <button
      type="button"
      className="icon-btn theme-toggle"
      onClick={switchTheme}
      aria-label={`Switch to ${next} theme`}
      title={`Switch to ${next} theme`}
    >
      {/* Keyed by theme, so the new icon turns in whenever it changes. */}
      <span key={theme} className="theme-toggle__icon">
        {theme === 'dark' ? <Sun size={17} /> : <Moon size={17} />}
      </span>
    </button>
  )
}
