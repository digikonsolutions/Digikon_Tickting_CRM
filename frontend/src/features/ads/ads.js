export const PLATFORMS = [['meta', 'Meta ads'], ['google', 'Google ads']]
export const ACCESS = [['waiting', 'Invitation needed'], ['invited', 'Invitation sent'], ['active', 'Access working'], ['ended', 'Access ended']]
export const FIGURES = [['spend', 'Ad spend'], ['impressions', 'Impressions'], ['clicks', 'Clicks'], ['leads', 'Leads'], ['conversions', 'Conversions']]

export const monthName = (month) => new Date(`${month}-01T00:00:00Z`).toLocaleDateString('en-GB', { timeZone: 'UTC', month: 'long', year: 'numeric' })
export const money = (value, currency) => (value === null || value === undefined ? '—' : `${currency} ${Number(value).toLocaleString('en-GB', { maximumFractionDigits: 2 })}`)
export const count = (value) => (value === null || value === undefined ? '—' : Number(value).toLocaleString('en-GB'))

/** What the form sends: numbers as numbers, and nothing for what was left empty. */
export function accountBody(values) {
  return {
    platform: values.platform,
    name: values.name.trim(),
    account_ref: values.account_ref.trim() || null,
    monthly_budget: values.monthly_budget === '' ? null : Number(values.monthly_budget),
    currency: values.currency.trim() || 'USD',
  }
}
