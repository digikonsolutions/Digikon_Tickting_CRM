import { describe, expect, it } from 'vitest'
import { formatHoursOf, projectHoursTotal } from './format'

describe('project hours', () => {
  it('uses the planned total, then the estimate, and nothing when neither is given', () => {
    expect(projectHoursTotal({ hours: { total: 12 }, estimated_hours: '8.00' })).toBe(12)
    expect(projectHoursTotal({ planned_hours: 5, estimated_hours: '0.00' })).toBe(5)
    expect(projectHoursTotal({ estimated_hours: '8.00' })).toBe(8)
    expect(projectHoursTotal({ hours: { total: 0 }, estimated_hours: '0.00' })).toBeNull()
    expect(projectHoursTotal(undefined)).toBeNull()
  })

  it('never reads "of 0 h"', () => {
    expect(formatHoursOf(3, 8)).toBe('3 h of 8 h')
    expect(formatHoursOf('1.50', '4.00', { between: ' / ' })).toBe('1.5 h / 4 h')
    expect(formatHoursOf(0, '0.00')).toBe('0 h logged')
    expect(formatHoursOf(2, null, { between: ' / ', alone: '' })).toBe('2 h')
  })
})
