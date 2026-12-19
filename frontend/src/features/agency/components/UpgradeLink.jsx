import { Icon } from '../../../components/ui'
import { formatMoney } from '../../../lib/format'

const CYCLE = { monthly: '/mo', quarterly: '/quarter', yearly: '/yr', annual: '/yr' }

/**
 * "Upgrade to <plan> · $1,499/mo": opens the next plan's own checkout (Whop) in a new tab, so the owner buys the
 * upgrade themselves instead of asking for it. `upgrade` is the contract's `upgrade` from the server.
 */
export function UpgradeLink({ upgrade, size = 'sm', primary = false, className = '' }) {
  if (!upgrade?.payment_url) return null
  const price = upgrade.price != null ? `${formatMoney(upgrade.price, upgrade.currency ?? 'USD')}${CYCLE[upgrade.billing_cycle] ?? ''}` : null
  return (
    <a
      className={`ui-button ui-button-${primary ? 'primary' : 'secondary'} ui-button-${size} ${className}`.trim()}
      href={upgrade.payment_url}
      target="_blank"
      rel="noopener noreferrer"
    >
      Upgrade to {upgrade.name}{price ? ` · ${price}` : ''}
      <Icon name="external" size={14} />
      <span className="sr-only"> (opens the secure checkout in a new tab)</span>
    </a>
  )
}
