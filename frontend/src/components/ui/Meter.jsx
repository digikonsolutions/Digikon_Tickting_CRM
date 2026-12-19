/**
 * A thin usage bar: brand colour, amber from 80 % and red at 100 %. `label` is read out by screen readers.
 */
export function Meter({ value, max, label, className = '' }) {
  const percent = max > 0 ? Math.min(100, Math.round((value / max) * 100)) : 0
  const tone = percent >= 100 ? ' is-hot' : percent >= 80 ? ' is-warm' : ''
  return (
    <div className={`ui-meter${tone} ${className}`.trim()} role="progressbar" aria-label={label} aria-valuemin="0" aria-valuemax={max} aria-valuenow={value}>
      <span style={{ width: `${percent}%` }} />
    </div>
  )
}
