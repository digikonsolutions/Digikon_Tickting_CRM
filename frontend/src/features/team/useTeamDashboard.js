import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { useTimerChanged } from '../time/timeEvents'
import { today } from './teamTasks'

/** The numbers every Team page draws on. The period only matters to the hours, but is kept here so the picker can sit on any page. */
export function useTeamDashboard() {
  const [range, setRange] = useState(() => ({ period: 'week', date: today() }))
  const result = useAsync(useCallback(() => authService.getTeamDashboard(range), [range]))
  useTimerChanged(result.reload)
  return { ...result, range, setRange }
}
