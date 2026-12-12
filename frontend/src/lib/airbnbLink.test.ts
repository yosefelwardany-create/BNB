import { describe, expect, it } from 'vitest'
import { airbnbLinkProblem } from '@/lib/airbnbLink'

/** The same rules the server applies, said before the request goes. Ids are made up. */
describe('airbnbLinkProblem', () => {
  it.each([
    'https://www.airbnb.com/rooms/12345678',
    'https://airbnb.co.uk/rooms/12345678?adults=2',
    'https://www.airbnb.fr/rooms/plus/12345678',
    'https://abnb.me/AbCdEf123',
    '  https://WWW.AIRBNB.COM/rooms/12345678  ',
  ])('accepts %s', (url) => {
    expect(airbnbLinkProblem(url)).toBeNull()
  })

  it.each([
    ['http://www.airbnb.com/rooms/1', 'https://'],
    ['https://www.example.com/rooms/1', 'Only airbnb.com'],
    ['https://airbnb.com.example.net/rooms/1', 'Only airbnb.com'],
    ['https://myairbnb.com/rooms/1', 'Only airbnb.com'],
    ['https://user:secret@www.airbnb.com/rooms/1', 'login'],
    ['https://www.airbnb.com:8443/rooms/1', 'port'],
    ['airbnb.com/rooms/1', 'web address'],
    ['javascript:alert(1)', 'web address'],
    ['https://www.airbnb.com/rooms/1 2', 'spaces'],
    ['', 'Paste'],
  ])('refuses %s', (url, reason) => {
    expect(airbnbLinkProblem(url)).toContain(reason)
  })
})
