import { DropdownMenu, Icon } from '../../components/ui'
import { createItemsFor } from './createItems'

/** The one "Create" button in the header, like Jira and ClickUp: every new thing starts here. */
export function CreateMenu({ role }) {
  const items = createItemsFor(role)
  if (items.length === 0) return null
  return (
    <div className="shell-create">
      <DropdownMenu
        label="Create"
        triggerLabel="Create"
        triggerIcon={<Icon name="plus" size={16} />}
        items={items.map((item) => ({ label: item.label, to: item.to }))}
      />
    </div>
  )
}
