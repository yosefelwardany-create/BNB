import { describe, expect, it } from 'vitest'
import { Cloud, CloudLightning, CloudMoon, CloudRain, CloudSnow, CloudSun, Moon, Sun } from 'lucide-react'
import { formatTemperature, isTemperatureUnit, weatherIcon } from '@/lib/weather'

/**
 * The dashboard's weather, as each person reads it. Temperatures arrive in
 * °C; the unit is theirs.
 */
describe('temperatures', () => {
  it('writes Celsius rounded to the degree', () => {
    expect(formatTemperature(21.4, 'c')).toBe('21°C')
    expect(formatTemperature(21.5, 'c')).toBe('22°C')
  })

  it('converts to Fahrenheit for those who read it', () => {
    expect(formatTemperature(21, 'f')).toBe('70°F')
    expect(formatTemperature(-40, 'f')).toBe('−40°F')
    expect(formatTemperature(0, 'f')).toBe('32°F')
  })

  it('writes cold with a real minus sign, and never "-0°"', () => {
    expect(formatTemperature(-3.6, 'c')).toBe('−4°C')
    expect(formatTemperature(-0.3, 'c')).toBe('0°C')
  })

  it('knows its three choices', () => {
    expect(isTemperatureUnit('auto')).toBe(true)
    expect(isTemperatureUnit('f')).toBe(true)
    expect(isTemperatureUnit('kelvin')).toBe(false)
    expect(isTemperatureUnit(undefined)).toBe(false)
  })
})

describe('the sky’s icon', () => {
  it('shows the sun by day and the moon by night when it is clear', () => {
    expect(weatherIcon(0, true)).toBe(Sun)
    expect(weatherIcon(0, false)).toBe(Moon)
    expect(weatherIcon(2, true)).toBe(CloudSun)
    expect(weatherIcon(2, false)).toBe(CloudMoon)
  })

  it('reads rain, snow and storms from their WMO codes', () => {
    expect(weatherIcon(63, true)).toBe(CloudRain)
    expect(weatherIcon(81, false)).toBe(CloudRain)
    expect(weatherIcon(73, true)).toBe(CloudSnow)
    expect(weatherIcon(95, true)).toBe(CloudLightning)
  })

  it('falls back to a cloud for a code it does not know', () => {
    expect(weatherIcon(42, true)).toBe(Cloud)
  })
})
