import { Select } from '../../../components/ui'
import { statusOptions } from '../teamTasks'

/** The five statuses, each followed by the space's own steps inside it. */
export function StatusSelect({ steps, ...props }) {
  return (
    <Select {...props}>
      {statusOptions(steps).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
    </Select>
  )
}
