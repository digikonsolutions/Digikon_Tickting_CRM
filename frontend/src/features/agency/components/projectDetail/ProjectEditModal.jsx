import { Alert, FieldRow, FormActions, FormSection, Input, Modal, ProjectStatusBadge, Select, Textarea } from '../../../../components/ui'
import { guardSunday } from '../../../../lib/workdays'
import { ProjectBriefFields } from '../../../briefs'

/** Extracted modal for editing a project's basics, estimate, preferred employee, dates (when permitted), and brief. */
export function ProjectEditModal({
  project,
  projectEditor,
  isOpen,
  planned,
  canSchedule,
  isSaving,
  mutationError,
  onClose,
  onSubmit,
}) {
  return (
    <Modal
      open={Boolean(projectEditor)}
      onClose={() => !isSaving && onClose()}
      title="Edit project"
      footer={null}
    >
      {projectEditor && (
        <form className="ui-form" onSubmit={onSubmit}>
          <FormSection title="Basics">
            <Input
              name="title"
              label="Title"
              maxLength="160"
              defaultValue={project.title}
              required
              error={mutationError?.errors?.title?.[0]}
            />
            <Textarea
              name="description"
              label="Description"
              rows="4"
              maxLength="5000"
              defaultValue={project.description}
              required
              error={mutationError?.errors?.description?.[0]}
            />
          </FormSection>
          <FormSection
            title="Estimate and employee"
            description={isOpen
              ? 'Our team plans the days and confirms the final schedule. A new estimate sends the plan back to us for review.'
              : 'The estimate and employee are locked once a project is completed or cancelled. The status does not change when you edit.'}
          >
            <FieldRow>
              <Input
                name="estimated_hours"
                label="Estimated hours (optional)"
                type="number"
                inputMode="decimal"
                min="0.01"
                step="0.01"
                defaultValue={Number(project.estimated_hours) > 0 ? project.estimated_hours : ''}
                helperText="Our team will confirm the final schedule."
                disabled={!isOpen}
                error={mutationError?.errors?.estimated_hours?.[0]}
              />
              <Select
                name="assignment_id"
                label="Preferred employee"
                defaultValue={String(project.assignment_id)}
                disabled={!isOpen || planned}
                helperText={planned ? 'Our team has planned this project. Ask us if the employee needs to change.' : undefined}
                error={mutationError?.errors?.assignment_id?.[0]}
              >
                {!projectEditor.assignments.some((assignment) => assignment.id === project.assignment_id) && (
                  <option value={project.assignment_id}>{project.employee?.name ?? 'Current employee'}</option>
                )}
                {projectEditor.assignments.map((assignment) => (
                  <option key={assignment.id} value={assignment.id}>{assignment.employee.name}</option>
                ))}
              </Select>
            </FieldRow>
            {canSchedule && (
              <FieldRow>
                <Input
                  name="start_date"
                  label="Start date"
                  type="date"
                  defaultValue={project.start_date}
                  disabled={!isOpen}
                  onChange={guardSunday}
                  error={mutationError?.errors?.start_date?.[0]}
                />
                <Input
                  name="due_date"
                  label="Deadline"
                  type="date"
                  defaultValue={project.due_date}
                  disabled={!isOpen}
                  onChange={guardSunday}
                  error={mutationError?.errors?.due_date?.[0]}
                />
              </FieldRow>
            )}
            <p className="project-edit-status">Status: <ProjectStatusBadge project={project} /> — unchanged by editing.</p>
          </FormSection>
          <FormSection title="Brief" description="Optional details, including the project priority.">
            <ProjectBriefFields key={project.id} errors={mutationError?.errors} defaults={project.brief} />
          </FormSection>
          {mutationError && !mutationError.errors?.title && Object.keys(mutationError.errors ?? {}).length === 0 && (
            <Alert variant="error">{mutationError.message}</Alert>
          )}
          {mutationError?.errors?.status && <Alert variant="error">{mutationError.errors.status[0]}</Alert>}
          <FormActions submitLabel="Save changes" loadingLabel="Saving…" loading={isSaving} onCancel={onClose} />
        </form>
      )}
    </Modal>
  )
}
