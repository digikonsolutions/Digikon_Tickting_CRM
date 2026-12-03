import { describe, expect, it } from 'vitest'
import { agencyFavicon, letterFavicon } from './favicon'

const decode = (href) => decodeURIComponent(href.replace('data:image/svg+xml,', ''))

describe('agency favicon', () => {
  it('uses the uploaded icon when there is one', () => {
    expect(agencyFavicon({ favicon_url: 'https://cdn.example.test/icon.png', primary_color: '#0F766E' }, 'Northwind')).toBe('https://cdn.example.test/icon.png')
  })

  it('otherwise draws the first letter on the agency colour, never the Digikon mark', () => {
    const href = agencyFavicon({ favicon_url: null, primary_color: '#C2410C' }, 'sunrise')
    const svg = decode(href)

    expect(href.startsWith('data:image/svg+xml,')).toBe(true)
    expect(svg).toContain('fill="#C2410C"')
    expect(svg).toContain('>S<')
    expect(href).not.toMatch(/favicon\.svg/i)
  })

  it('escapes the name and falls back to a neutral colour and a placeholder letter', () => {
    expect(decode(letterFavicon('<Acme>', null))).toContain('&lt;')
    const blank = decode(letterFavicon('', 'not-a-colour'))
    expect(blank).toContain('fill="#475569"')
    expect(blank).toContain('>?<')
  })

  it('picks dark text on a light colour', () => {
    expect(decode(letterFavicon('A', '#FDE68A'))).toContain('fill="#111827"')
  })
})
