import { useCallback, useEffect, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, FieldRow, FormSection, Input, Modal, Select, Skeleton, Textarea, useToast } from '../../../components/ui'
import { Icon } from '../../../components/ui/Icon'
import { LETTER_TYPES, toForm, toPayload } from './letterForm'
import { appLocale } from '../../../lib/locale'
import { formatMoney } from '../../../lib/format'

const TAB_NAMES = { personal: 'Personal', professional: 'Professional', employment: 'Employment' }
const salaryText = (salary) => (salary ? formatMoney(salary.amount, salary.currency) : 'no salary')

function saveFile(blob, name) {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = name
  document.body.appendChild(link)
  link.click()
  link.remove()
  // Some browsers start the download after the click returns.
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

export function LettersPanel({ employeeId, employeeCode, profileDirty = false, onGoToTab }) {
  const load = useCallback(() => authService.getEmployeeLetters(employeeId), [employeeId])
  const { data, error, isLoading, reload } = useAsync(load)

  if (isLoading && !data) return <Skeleton variant="card" />
  if (error || !data) {
    return (
      <Alert variant="error" title="Letters are not available">
        {error?.message ?? 'Something went wrong.'}
        <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div>
      </Alert>
    )
  }
  return <LettersEditor initial={data} employeeId={employeeId} employeeCode={employeeCode} profileDirty={profileDirty} onGoToTab={onGoToTab} />
}

function LettersEditor({ initial, employeeId, employeeCode, profileDirty, onGoToTab }) {
  const { showToast } = useToast()
  const [view, setView] = useState(initial)
  const [form, setForm] = useState(() => toForm(initial.details))
  const [errors, setErrors] = useState({})
  const [saveError, setSaveError] = useState(null)
  const [saving, setSaving] = useState(false)
  const [busy, setBusy] = useState(null)
  const [documentError, setDocumentError] = useState(null)
  const [preview, setPreview] = useState(null)

  const saved = toForm(view.details)
  const dirty = Object.keys(form).some((key) => form[key] !== saved[key])
  const field = (name) => ({
    id: `letter-${name}`,
    value: form[name] ?? '',
    error: errors[name]?.[0],
    onChange: (event) => setForm((current) => ({ ...current, [name]: event.target.value })),
  })
  const number = (name) => ({ ...field(name), inputMode: 'numeric', autoComplete: 'off' })

  const previewUrl = preview?.url
  useEffect(() => () => { if (previewUrl) URL.revokeObjectURL(previewUrl) }, [previewUrl])

  async function save() {
    if (saving) return false
    setSaving(true)
    setErrors({})
    setSaveError(null)
    try {
      const result = await authService.saveEmployeeLetterDetails(employeeId, toPayload(form, saved))
      setView(result)
      setForm(toForm(result.details))
      showToast('Letter details saved.')
      return true
    } catch (reason) {
      if (reason.status === 422 && Object.keys(reason.errors ?? {}).length) {
        setErrors(reason.errors)
        setSaveError('Check the highlighted fields.')
      } else {
        setSaveError(reason.message)
      }
      return false
    } finally {
      setSaving(false)
    }
  }

  async function goToTab(tab) {
    // Leaving this tab would drop anything typed here, so save it first.
    if (dirty && !(await save())) return
    onGoToTab(tab)
  }

  const fileName = (type, format) => `${type}-${employeeCode ?? employeeId}.${format}`

  async function download(type, format) {
    setBusy(`${type}.${format}`)
    setDocumentError(null)
    try {
      saveFile(await authService.fetchEmployeeLetter(employeeId, type, format), fileName(type, format))
    } catch (reason) {
      setDocumentError(reason.message)
    } finally {
      setBusy(null)
    }
  }

  async function showPreview(type, label) {
    setBusy(`${type}.preview`)
    setDocumentError(null)
    try {
      const blob = await authService.fetchEmployeeLetter(employeeId, type, 'pdf', { inline: true })
      setPreview({ type, label, blob, url: URL.createObjectURL(blob) })
    } catch (reason) {
      setDocumentError(reason.message)
    } finally {
      setBusy(null)
    }
  }

  // Enter in one of these fields must save the letter details, not submit the profile form around this tab.
  function onKeyDown(event) {
    if (event.key !== 'Enter' || !['INPUT', 'SELECT'].includes(event.target.tagName)) return
    event.preventDefault()
    if (dirty) save()
  }

  const blocked = !view.ready ? 'Fill in the missing details first.' : dirty ? 'Save the letter details first.' : null

  return (
    <div className="emp-letters">
      {profileDirty && <Alert variant="info">You have changes on other tabs that are not saved. Documents use saved details only.</Alert>}
      {view.blockers.map((blocker) => <Alert key={blocker} variant="error">{blocker}</Alert>)}

      {view.missing.length > 0 ? (
        <Alert variant="info" title={`${view.missing.length} detail${view.missing.length === 1 ? ' is' : 's are'} still needed`}>
          <ul className="emp-letter-missing" aria-label="Missing details">
            {view.missing.map((item) => (
              <li key={item.field}>
                <span>{item.label}</span>
                {TAB_NAMES[item.tab]
                  ? <Button type="button" variant="secondary" size="sm" aria-label={`Add ${item.label} on the ${TAB_NAMES[item.tab]} tab`} onClick={() => goToTab(item.tab)}>{TAB_NAMES[item.tab]} tab</Button>
                  : <em>below</em>}
              </li>
            ))}
          </ul>
        </Alert>
      ) : view.blockers.length === 0 && <Alert variant="success">Everything needed is filled in.</Alert>}

      {view.warnings.length > 0 && (
        <ul className="emp-letter-notes">{view.warnings.map((warning) => <li key={warning}>{warning}</li>)}</ul>
      )}

      <div onKeyDown={onKeyDown} className="emp-letter-fields">
        <FormSection title="Job and salary" description="Saved for this employee. The salary is stored encrypted.">
          <FieldRow>
            <Input label="Job title" maxLength="100" {...field('designation')} />
            <Select label="Title before the name" {...field('salutation')}>
              <option value="">None</option>
              <option value="Mr.">Mr.</option>
              <option value="Ms.">Ms.</option>
            </Select>
          </FieldRow>
          <FieldRow>
            <Input
              label="Monthly salary"
              helperText={view.pay_rate === null ? 'Whole amount for one month.' : `Whole amount for one month. Pay rate on the Employment tab: ${view.pay_rate.toLocaleString(appLocale())}.`}
              {...number('monthly_salary')}
            />
            <Select label="Currency" {...field('currency')}>
              {view.currencies.map((currency) => <option key={currency} value={currency}>{currency}</option>)}
            </Select>
          </FieldRow>
          <Input
            label="Reports to"
            maxLength="120"
            helperText={view.team_lead_name ? `Leave blank to use the team lead, ${view.team_lead_name}.` : 'Name and job title.'}
            {...field('reports_to')}
          />
          <Input label="Place of work" maxLength="200" {...field('work_location')} />
          <FieldRow>
            <Input label="Working hours" maxLength="120" {...field('working_hours')} />
            <Input label="Hours a week" {...number('weekly_hours')} />
          </FieldRow>
          <Input label="Pay day" maxLength="120" helperText='Completes the sentence "Salary is paid by bank transfer …".' {...field('pay_day')} />
        </FormSection>

        <FormSection title="Roles and responsibilities" description="Added to both documents for this employee.">
          <Textarea
            label="List of responsibilities"
            rows="8"
            maxLength="5000"
            helperText="One per line, up to 30. Leave blank to leave the section out."
            {...field('responsibilities')}
          />
        </FormSection>

        <FormSection title="Terms" description="Company defaults. Change them for this person if needed.">
          <FieldRow columns={3}>
            <Input label="Probation (months)" {...number('probation_months')} />
            <Input label="Notice in probation (days)" {...number('notice_probation_days')} />
            <Input label="Notice after probation (days)" {...number('notice_confirmed_days')} />
          </FieldRow>
          <FieldRow columns={3}>
            <Input label="Annual leave (days)" {...number('annual_leave')} />
            <Input label="Casual leave (days)" {...number('casual_leave')} />
            <Input label="Sick leave (days)" {...number('sick_leave')} />
          </FieldRow>
          <Input label="Non-solicitation (months)" {...number('non_solicit_months')} />
        </FormSection>

        <FormSection title="Dates" description="Blank means issued today, with seven days to accept.">
          <FieldRow>
            <Input label="Issue date" type="date" {...field('issue_date')} />
            <Input label="Accept by" type="date" {...field('accept_by')} />
          </FieldRow>
        </FormSection>

        <FormSection title="Signatory and company" description="Filled in again for the next employee. Optional company details left blank are not printed.">
          <FieldRow>
            <Input label="Signatory name" maxLength="120" {...field('signatory_name')} />
            <Input label="Signatory job title" maxLength="100" {...field('signatory_title')} />
          </FieldRow>
          <FieldRow>
            <Input label="Office phone (optional)" type="tel" maxLength="30" {...field('company_phone')} />
            <Input label="HR email (optional)" type="email" maxLength="254" {...field('company_email')} />
          </FieldRow>
          <FieldRow>
            <Input label="Registered legal name (optional)" maxLength="160" {...field('company_legal_name')} />
            <Input label="Registration number (optional)" maxLength="60" {...field('company_registration_no')} />
          </FieldRow>
        </FormSection>
      </div>

      <div className="emp-letter-save">
        {saveError && <span className="ui-field-error" role="alert">{saveError}</span>}
        <Button type="button" disabled={!dirty} loading={saving} loadingText="Saving…" onClick={save}>Save letter details</Button>
      </div>

      {view.salary_history?.length > 0 && (
        <FormSection title="Salary changes" description="Newest first. Kept encrypted and cannot be edited.">
          <ul className="emp-letter-notes" aria-label="Salary changes">
            {view.salary_history.map((change) => (
              <li key={change.id}>
                {salaryText(change.from)} to {salaryText(change.to)}, by {change.changed_by ?? 'a removed account'} on {new Date(change.changed_at).toLocaleString(appLocale())}
              </li>
            ))}
          </ul>
        </FormSection>
      )}

      <FormSection title="Documents" description="Made from the saved details each time. Every preview and download is recorded.">
        <p className="ui-field-help">Read each document before it is signed; the standard wording has not had a legal review. You can edit the Word file, but those edits are not saved here.</p>
        {blocked && <p className="emp-empty" id="letter-blocked">{blocked}</p>}
        {documentError && <Alert variant="error">{documentError}</Alert>}
        <ul className="emp-doc-list" aria-label="Documents">
          {LETTER_TYPES.map(({ value, label, note, anytime }) => {
            const locked = (Boolean(blocked) && !anytime) || busy !== null
            return (
              <li className="emp-doc" key={value}>
                <span className="emp-thumb emp-thumb-file" aria-hidden="true"><Icon name="file" size={20} /></span>
                <div className="emp-doc-main">
                  <strong>{label}</strong>
                  <span>{note ?? 'PDF or editable Word'}</span>
                </div>
                <div className="emp-doc-actions">
                  <Button type="button" size="sm" disabled={locked} loading={busy === `${value}.preview`} loadingText="Opening…" aria-label={`Preview ${label}`} onClick={() => showPreview(value, label)}>Preview</Button>
                  <Button type="button" variant="secondary" size="sm" disabled={locked} loading={busy === `${value}.pdf`} loadingText="Making…" aria-label={`Download ${label} as PDF`} onClick={() => download(value, 'pdf')}>PDF</Button>
                  <Button type="button" variant="secondary" size="sm" disabled={locked} loading={busy === `${value}.docx`} loadingText="Making…" aria-label={`Download ${label} as Word`} onClick={() => download(value, 'docx')}>Word</Button>
                </div>
              </li>
            )
          })}
        </ul>
      </FormSection>

      <Modal
        open={Boolean(preview)}
        onClose={() => setPreview(null)}
        title={preview?.label ?? 'Preview'}
        className="emp-letter-modal"
        footer={(
          <>
            <Button type="button" variant="secondary" onClick={() => setPreview(null)}>Close</Button>
            <Button type="button" onClick={() => saveFile(preview.blob, fileName(preview.type, 'pdf'))}>Download PDF</Button>
          </>
        )}
      >
        {preview && <iframe className="emp-letter-frame" src={preview.url} title={`${preview.label} preview`} />}
      </Modal>
    </div>
  )
}
