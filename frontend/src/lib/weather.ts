import {
  Cloud,
  CloudDrizzle,
  CloudFog,
  CloudLightning,
  CloudMoon,
  CloudRain,
  CloudSnow,
  CloudSun,
  Moon,
  Sun,
  type LucideIcon,
} from 'lucide-react'

/**
 * The weather where the properties are, as the dashboard writes it.
 *
 * Temperatures arrive from the server in °C. Each person reads them in the
 * unit chosen in Settings > Display; "Automatic" is decided by the server
 * from the account's country and arrives with the answer.
 */

export type TemperatureUnit = 'auto' | 'c' | 'f'

export const TEMPERATURE_UNIT_OPTIONS: { value: TemperatureUnit; label: string; example: string }[] = [
  { value: 'auto', label: 'Automatic', example: 'From the account’s country' },
  { value: 'c', label: 'Celsius', example: '21°C' },
  { value: 'f', label: 'Fahrenheit', example: '70°F' },
]

export function isTemperatureUnit(value: unknown): value is TemperatureUnit {
  return value === 'auto' || value === 'c' || value === 'f'
}

/** "21°C" or "70°F", rounded to the whole degree; "−4°C" with a real minus sign. */
export function formatTemperature(celsius: number, unit: 'c' | 'f'): string {
  const value = Math.round(unit === 'f' ? (celsius * 9) / 5 + 32 : celsius)
  // Never "-0°".
  const shown = Object.is(value, -0) ? 0 : value

  return `${shown < 0 ? '−' : ''}${Math.abs(shown)}°${unit === 'f' ? 'F' : 'C'}`
}

/** An icon for a WMO weather code, by day or by night. */
export function weatherIcon(code: number, isDay: boolean): LucideIcon {
  if (code === 0) return isDay ? Sun : Moon
  if (code === 1 || code === 2) return isDay ? CloudSun : CloudMoon
  if (code === 3) return Cloud
  if (code === 45 || code === 48) return CloudFog
  if (code >= 51 && code <= 57) return CloudDrizzle
  if ((code >= 61 && code <= 67) || (code >= 80 && code <= 82)) return CloudRain
  if ((code >= 71 && code <= 77) || code === 85 || code === 86) return CloudSnow
  if (code >= 95) return CloudLightning

  return Cloud
}
