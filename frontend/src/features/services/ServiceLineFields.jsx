import { useId, useState } from 'react'
import { Select } from '../../components/ui'
import { ServiceFields } from './ServiceFields'
import { catalogForLine, lineOf, typeOf } from './serviceCatalog'

/**
 * Pick the kind of work (GoHighLevel, web development, ads...) first, then a service of that kind. Takes the same props
 * as ServiceFields. `defaultService` is a service key whose line to start on, for example the project's first service.
 */
export function ServiceLineFields({ catalog, serviceType, onChange, defaultService, disabled = false, ...rest }) {
  const id = useId().replaceAll(':', '')
  const [picked, setPicked] = useState(null)
  const lines = catalog?.lines ?? []
  // A chosen service decides the line; until then it is what the person picked, or where this form starts.
  const chosen = typeOf(catalog, serviceType)
  const line = chosen ? lineOf(chosen) : (picked ?? lineOf(typeOf(catalog, defaultService)))

  function changeLine(next) {
    setPicked(next)
    if (serviceType) onChange({ serviceType: null, details: {} })
  }

  return (
    <>
      {lines.length > 1 && (
        <Select id={`${id}-line`} label="Kind of work" value={line} disabled={disabled} onChange={(event) => changeLine(event.target.value)}>
          {lines.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
        </Select>
      )}
      <ServiceFields {...rest} catalog={lines.length > 1 ? catalogForLine(catalog, line) : catalog} serviceType={serviceType} onChange={onChange} disabled={disabled} />
    </>
  )
}
