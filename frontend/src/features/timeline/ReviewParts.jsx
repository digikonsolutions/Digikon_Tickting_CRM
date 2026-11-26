import { Card } from '../../components/ui'
import { ProjectServicesView } from '../agency/components/projectCreate/ProjectServicesView'

// What the agency asked for: services with their answers, and their own words.
export function AskedCard({ project, requester, attachments, downloadUrl }) {
  return (
    <div className="tl-asked">
      {project.services?.length > 0
        ? <ProjectServicesView services={project.services.map((service) => ({ ...service, answers: Object.keys(service.details ?? {}).length }))} />
        : <Card title="What was asked"><p className="ui-muted">No services were listed. Read the description below.</p></Card>}
      <Card title="In their words">
        <p className="tl-notes">{project.description || 'No notes.'}</p>
        {requester?.note && <p className="tl-request-note">“{requester.note}”</p>}
        {attachments.length > 0 && <ul className="tl-files">{attachments.map((file) => <li key={file.id}><a href={downloadUrl(file.id)}>{file.name}</a></li>)}</ul>}
      </Card>
    </div>
  )
}
