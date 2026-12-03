// The tab icon for an agency that has not uploaded one: its first letter on its colour. The Digikon mark is only for the
// platform's own pages, so it never shows on an agency's portal, nor for an agency's users and employees.
function readableOn(hex) {
  const match = /^#?([0-9a-f]{6})$/i.exec(String(hex ?? ''))
  if (!match) return '#ffffff'
  const value = Number.parseInt(match[1], 16)
  const channel = (shift) => {
    const c = ((value >> shift) & 255) / 255
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
  }
  const luminance = 0.2126 * channel(16) + 0.7152 * channel(8) + 0.0722 * channel(0)
  return luminance > 0.5 ? '#111827' : '#ffffff'
}

const escapeXml = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')

export function letterFavicon(name, color) {
  const letter = escapeXml(String(name ?? '').trim().charAt(0).toUpperCase() || '?')
  const background = /^#[0-9a-f]{6}$/i.test(color ?? '') ? color : '#475569'
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="14" fill="${background}"/><text x="32" y="45" font-size="38" font-family="Arial, Helvetica, sans-serif" font-weight="700" text-anchor="middle" fill="${readableOn(background)}">${letter}</text></svg>`
  return `data:image/svg+xml,${encodeURIComponent(svg)}`
}

/** What the tab icon should be for an agency brand: its uploaded favicon, else the letter icon. */
export function agencyFavicon(brand, name) {
  return brand?.favicon_url || letterFavicon(name ?? brand?.display_name, brand?.primary_color)
}