import { afterEach, describe, expect, it, vi } from 'vitest'
import { appLocale, getDateFormatPreference, setDateFormatPreference } from './locale'
import { formatDate, formatDateTime, formatMoney } from './format'

const browser = (languages) => {
  vi.spyOn(navigator, 'languages', 'get').mockReturnValue(languages)
  vi.spyOn(navigator, 'language', 'get').mockReturnValue(languages[0])
  setDateFormatPreference('auto')
}

afterEach(() => {
  vi.restoreAllMocks()
  setDateFormatPreference('auto')
})

describe('app locale', () => {
  it('keeps English words but takes the order from the browser region', () => {
    browser(['ur-PK'])
    expect(appLocale()).toBe('en-PK')
    browser(['en-GB'])
    expect(appLocale()).toBe('en-GB')
    browser(['de-DE', 'de'])
    expect(appLocale()).toBe('en-DE')
    browser(['fr'])
    expect(appLocale()).toBe('en-US')
  })

  it('lets a person pin day-first or month-first, kept in this browser', () => {
    browser(['en-US'])
    setDateFormatPreference('en-GB')
    expect(getDateFormatPreference()).toBe('en-GB')
    expect(formatDate('2026-11-14')).toBe('Sat 14 Nov')
    setDateFormatPreference('en-US')
    expect(formatDate('2026-11-14')).toBe('Sat, Nov 14')
  })
})

describe('money and time', () => {
  it('writes amounts with the currency symbol or code, cents only when there are any', () => {
    browser(['en-US'])
    expect(formatMoney(1200, 'USD')).toBe('$1,200')
    expect(formatMoney(99.5, 'eur')).toBe('€99.50')
    expect(formatMoney(46000, 'PKR', { cents: true }).replace(/ /g, ' ')).toBe('PKR 46,000.00')
    expect(formatMoney(null, 'USD')).toBe('—')
    expect(formatMoney(10, 'NOPE')).toBe('NOPE 10')
  })

  it('writes the time zone on every date and time', () => {
    browser(['en-US'])
    expect(formatDateTime('2026-11-14T10:05:00Z')).toMatch(/(GMT|UTC)/)
  })
})
