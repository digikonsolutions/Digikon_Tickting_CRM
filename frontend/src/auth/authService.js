import { ROLES, isKnownRole } from './roles'
import { DEFAULT_CAPACITY } from '../lib/constants'
import { isStrongPassword, normalizeName, PASSWORD_HINT } from '../lib/password'

const API_URL = (import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api').replace(/\/$/, '')
const AUTH_MODE = import.meta.env.VITE_AUTH_MODE ?? 'api'
const SAFE_ERROR_MESSAGE = 'Something went wrong. Please try again.'

export class ApiError extends Error {
  constructor(message, { status = 0, errors = {}, retryAfter = null, payload = null } = {}) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.errors = errors
    this.retryAfter = retryAfter
    // The whole error body, for endpoints that explain more than a message (queue conflicts, rush impact).
    this.payload = payload
  }
}

export function getErrorMessage(error) {
  return error instanceof Error ? error.message : SAFE_ERROR_MESSAGE
}

// Query string for the admin ticket directory, its summary and its report (all share the same filters).
function insightQuery(params) {
  const keep = ['from', 'to', 'employee_id', 'client_id']
  const query = new URLSearchParams(Object.entries(params).filter(([key, value]) => keep.includes(key) && value !== undefined && value !== null && value !== '')).toString()
  return query ? `?${query}` : ''
}

function adminTicketQuery({ status, priority, agencyId, employeeId, managerId, waitingOn, search, overdue, dueSoon, period, createdFrom, createdTo, sort } = {}) {
  const query = new URLSearchParams()
  if (status) query.set('status', status)
  if (priority) query.set('priority', priority)
  if (agencyId) query.set('agency_id', String(agencyId))
  if (employeeId) query.set('employee_id', String(employeeId))
  if (waitingOn) query.set('waiting_on', waitingOn)
  if (search) query.set('search', search)
  if (overdue) query.set('overdue', '1')
  if (dueSoon) query.set('due_soon', '1')
  if (managerId) query.set('manager_id', String(managerId))
  if (period) query.set('period', period)
  if (createdFrom) query.set('created_from', createdFrom)
  if (createdTo) query.set('created_to', createdTo)
  if (sort) query.set('sort', sort)
  return query
}

function xsrfToken() {
  const cookie = document.cookie.split('; ').find((value) => value.startsWith('XSRF-TOKEN='))
  return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : null
}

async function establishCsrfCookie() {
  const response = await fetch(`${API_URL}/auth/csrf-cookie`, {
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok || !xsrfToken()) {
    throw new Error('Unable to establish a secure session. Please try again.')
  }
}

function notifyUnauthorized(path) {
  if (path !== '/auth/me' && path !== '/auth/login') {
    window.dispatchEvent(new Event('session:expired'))
  }
}

function requestHeaders(options, isStateChanging) {
  const csrf = xsrfToken()
  // FormData bodies must not set a content type: the browser adds the multipart boundary itself.
  const isForm = typeof FormData !== 'undefined' && options.body instanceof FormData
  return {
    Accept: 'application/json',
    ...(isForm ? {} : { 'Content-Type': 'application/json' }),
    ...(csrf && isStateChanging ? { 'X-XSRF-TOKEN': csrf } : {}),
    ...options.headers,
  }
}

async function send(path, options, isStateChanging) {
  return fetch(`${API_URL}${path}`, {
    ...options,
    credentials: 'include',
    headers: requestHeaders(options, isStateChanging),
  })
}

// Text fields and files in one multipart body.
function formWith(fields, files) {
  const form = new FormData()
  Object.entries(fields).filter(([, value]) => value !== '' && value !== undefined && value !== null).forEach(([key, value]) => form.append(key, String(value)))
  files.forEach((file) => form.append('files[]', file, file.name))
  return form
}

async function request(path, options = {}) {
  const method = options.method ?? 'GET'
  const isStateChanging = !['GET', 'HEAD', 'OPTIONS'].includes(method.toUpperCase())

  try {
    // The cookie only needs fetching when it is missing; an expired one still triggers the 419 retry below.
    if (isStateChanging && !xsrfToken()) await establishCsrfCookie()

    let response = await send(path, options, isStateChanging)

    if (response.status === 419 && isStateChanging) {
      await establishCsrfCookie()
      response = await send(path, options, isStateChanging)
    }

    const isJson = response.headers.get('content-type')?.includes('application/json')
    const payload = isJson ? await response.json().catch(() => null) : null

    if (!response.ok) {
      const status = response.status
      if (status === 401) notifyUnauthorized(path)
      const message = status === 401
        ? 'Your session has expired. Please sign in again.'
        : status === 403
          ? "You don't have access"
          : status === 419
            ? 'Your session expired. Refresh the page and try again.'
            : status === 429
              ? 'Too many attempts. Please wait a moment and try again.'
              : status >= 500
                ? 'The server is temporarily unavailable. Please try again later.'
                // A refusal because of attendance says why, wherever it happens.
                : payload?.errors?.attendance?.[0] ?? payload?.message ?? SAFE_ERROR_MESSAGE

      throw new ApiError(message, {
        status,
        errors: payload?.errors ?? {},
        retryAfter: response.headers.get('retry-after'),
        payload,
      })
    }

    if (!isJson || payload === null) {
      throw new ApiError('The server returned an invalid response. Please try again.')
    }

    return payload
  } catch (error) {
    if (error instanceof ApiError) throw error
    if (error instanceof TypeError) {
      throw new ApiError('Cannot connect to the server. Check your connection and try again.')
    }
    throw new ApiError(SAFE_ERROR_MESSAGE)
  }
}

// Multipart upload with progress (fetch cannot report upload progress). Mirrors request(): CSRF cookie,
// credentials, and ApiError for failures. `onProgress` receives a 0 to 100 percentage.
async function uploadForm(path, formData, { onProgress, signal } = {}) {
  if (!xsrfToken()) await establishCsrfCookie()
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest()
    xhr.open('POST', `${API_URL}${path}`)
    xhr.withCredentials = true
    xhr.setRequestHeader('Accept', 'application/json')
    const csrf = xsrfToken()
    if (csrf) xhr.setRequestHeader('X-XSRF-TOKEN', csrf)
    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable) onProgress?.(Math.round((event.loaded / event.total) * 100))
    }
    xhr.onerror = () => reject(new ApiError('Cannot connect to the server. Check your connection and try again.'))
    xhr.onabort = () => reject(new ApiError('The upload was cancelled.'))
    xhr.onload = () => {
      let payload = null
      try { payload = JSON.parse(xhr.responseText) } catch { payload = null }
      if (xhr.status >= 200 && xhr.status < 300 && payload) {
        resolve(payload)
        return
      }
      if (xhr.status === 401) notifyUnauthorized(path)
      const message = xhr.status === 403 ? "You don't have access"
        : xhr.status === 413 ? 'That file is too large for the server.'
          : xhr.status === 429 ? 'Too many uploads. Please wait a moment and try again.'
            : xhr.status >= 500 ? 'The server is temporarily unavailable. Please try again later.'
              : payload?.message ?? SAFE_ERROR_MESSAGE
      reject(new ApiError(message, { status: xhr.status, errors: payload?.errors ?? {} }))
    }
    signal?.addEventListener('abort', () => xhr.abort())
    xhr.send(formData)
  })
}

function historyQuery(filters) {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(filters)) {
    if (value !== undefined && value !== null && value !== '') query.set(key, String(value))
  }
  return query.toString()
}

function mockUser(email) {
  const localPart = email.split('@')[0].toLowerCase()
  const role = Object.values(ROLES).find((candidate) => localPart.startsWith(candidate.replaceAll('_', '.'))) ?? ROLES.EMPLOYEE
  return { id: 'demo-user', name: localPart || 'Demo user', email, role, agency_id: null, agency_name: null }
}

export const authService = {
  isMockMode: AUTH_MODE === 'mock',
  async getCurrentUser() {
    if (AUTH_MODE === 'mock') return null
    return request('/auth/me')
  },
  // The single self-service profile endpoint (every role). current is only used in mock mode, to return
  // the same shape the API does: the full user payload with the new name.
  async updateProfile(data, current = {}) {
    if (AUTH_MODE === 'mock') {
      const name = normalizeName(data.name)
      if (!name || name.length > 120) {
        throw new ApiError('The given data was invalid.', { status: 422, errors: { name: [name ? 'Your name may not be longer than 120 characters.' : 'Enter your name.'] } })
      }
      return { user: { id: current.id ?? 1, name, email: current.email ?? 'mock@example.com', role: current.role ?? 'employee', agency_id: current.agency_id ?? null, agency_name: current.agency_name ?? null } }
    }
    return request('/auth/profile', {
      method: 'PATCH',
      body: JSON.stringify(data),
    })
  },
  // Profile photo (jpg, png, webp). Only the photo changes; the name and other fields are untouched.
  async uploadProfilePhoto(file, current = {}) {
    if (AUTH_MODE === 'mock') return { user: { ...current, photo_url: URL.createObjectURL(file) } }
    const form = new FormData()
    form.append('photo', file, file.name)
    return uploadForm('/auth/profile/photo', form)
  },
  async deleteProfilePhoto(current = {}) {
    if (AUTH_MODE === 'mock') return { user: { ...current, photo_url: null } }
    return request('/auth/profile/photo', { method: 'DELETE' })
  },
  // Signed-in password change. The server ends every other session and keeps this one.
  async changePassword({ currentPassword, password, passwordConfirmation }) {
    if (AUTH_MODE === 'mock') {
      if (!isStrongPassword(password)) throw new ApiError('The given data was invalid.', { status: 422, errors: { password: [PASSWORD_HINT] } })
      if (password !== passwordConfirmation) throw new ApiError('The given data was invalid.', { status: 422, errors: { password: ['The new password and its confirmation do not match.'] } })
      return { message: 'Your password has been changed. Your other devices were signed out.' }
    }
    return request('/auth/password', {
      method: 'PUT',
      body: JSON.stringify({ current_password: currentPassword, password, password_confirmation: passwordConfirmation }),
    })
  },
  async getPublicBranding(slug) {
    if (AUTH_MODE === 'mock') return { branding: { slug, display_name: 'Portal', tagline: null, logo_url: null, favicon_url: null, primary_color: null, support_email: null } }
    return request(`/public/agencies/${encodeURIComponent(slug)}/branding`)
  },
  async signIn({ email, password, agencySlug, code }) {
    if (AUTH_MODE === 'mock') {
      if (!password) throw new Error('Enter your password to continue.')
      return { user: mockUser(email) }
    }
    return request('/auth/login', { method: 'POST', body: JSON.stringify({ email, password, ...(agencySlug ? { agency_slug: agencySlug } : {}), ...(code ? { code } : {}) }) })
  },
  async requestPasswordReset(email) {
    if (AUTH_MODE === 'mock') return { message: 'If an account exists, we sent password reset instructions.' }
    return request('/auth/forgot-password', { method: 'POST', body: JSON.stringify({ email }) })
  },
  async resetPassword({ token, email, password, passwordConfirmation }) {
    if (AUTH_MODE === 'mock') return { message: 'Your password has been reset.' }
    return request('/auth/reset-password', { method: 'POST', body: JSON.stringify({ token, email, password, password_confirmation: passwordConfirmation }) })
  },
  async signOut() {
    if (AUTH_MODE !== 'mock') await request('/auth/logout', { method: 'POST' })
  },
  async createUser({ name, email, role, agency_id, agency_name }) {
    if (AUTH_MODE === 'mock') return { user: { name, email, role, agency_id: agency_id ?? null, agency_name } }
    return request('/auth/users', {
      method: 'POST',
      body: JSON.stringify({
        name,
        email,
        role,
        ...(agency_id ? { agency_id: Number(agency_id) } : {}),
        ...(agency_name ? { agency_name } : {}),
      }),
    })
  },
  // Employee profiles. Admin only, except getEmployeePublicProfile (agency owners and clients), which returns
  // a limited profile without contact details, CNIC, finance or documents.
  // "Describe the new employee": whether it is offered, and values for the form from one description. Creates nobody.
  async getEmployeeAssistantStatus() {
    if (AUTH_MODE === 'mock') return { available: false }
    return request('/admin/employee-assistant')
  },
  async askEmployeeAssistant(prompt) {
    return request('/admin/employee-assistant', { method: 'POST', body: JSON.stringify({ prompt }) })
  },
  async createEmployee(data) {
    if (AUTH_MODE === 'mock') return { employee: { id: 'demo-employee', name: data.name, email: data.email } }
    return request('/admin/employees', { method: 'POST', body: JSON.stringify(data) })
  },
  async getAdminEmployee(id) {
    if (AUTH_MODE === 'mock') return { employee: null }
    return request(`/admin/employees/${encodeURIComponent(id)}`)
  },
  async updateAdminEmployee(id, data) {
    if (AUTH_MODE === 'mock') return { employee: null }
    return request(`/admin/employees/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // The full CNIC. Each call is audited on the server.
  async revealEmployeeCnic(id) {
    if (AUTH_MODE === 'mock') return { cnic: null }
    return request(`/admin/employees/${encodeURIComponent(id)}/reveal-cnic`, { method: 'POST' })
  },
  async uploadEmployeePhoto(id, file) {
    if (AUTH_MODE === 'mock') return { employee: null }
    const form = new FormData()
    form.append('photo', file, file.name)
    return uploadForm(`/admin/employees/${encodeURIComponent(id)}/photo`, form)
  },
  async deleteEmployeePhoto(id) {
    if (AUTH_MODE === 'mock') return { employee: null }
    return request(`/admin/employees/${encodeURIComponent(id)}/photo`, { method: 'DELETE' })
  },
  // One document per request so each file shows its own progress and error.
  async uploadEmployeeDocument(id, { file, type, expiresAt, period, onProgress, signal }) {
    if (AUTH_MODE === 'mock') return { document: null, completeness: null }
    const form = new FormData()
    form.append('file', file, file.name)
    form.append('type', type)
    if (expiresAt) form.append('expires_at', expiresAt)
    if (period) form.append('period', period)
    return uploadForm(`/admin/employees/${encodeURIComponent(id)}/documents`, form, { onProgress, signal })
  },
  async verifyEmployeeDocument(id, documentId, verified) {
    if (AUTH_MODE === 'mock') return { document: null }
    return request(`/admin/employees/${encodeURIComponent(id)}/documents/${encodeURIComponent(documentId)}/verify`, { method: 'PATCH', body: JSON.stringify({ verified }) })
  },
  async deleteEmployeeDocument(id, documentId) {
    if (AUTH_MODE === 'mock') return { message: 'The document was removed.', completeness: null }
    return request(`/admin/employees/${encodeURIComponent(id)}/documents/${encodeURIComponent(documentId)}`, { method: 'DELETE' })
  },
  employeeDocumentUrl(id, documentId, { inline = false } = {}) {
    return `${API_URL}/admin/employees/${encodeURIComponent(id)}/documents/${encodeURIComponent(documentId)}${inline ? '?inline=1' : ''}`
  },
  async getEmployeeLetters(id) {
    if (AUTH_MODE === 'mock') throw new ApiError('Letters need the real server.')
    return request(`/admin/employees/${encodeURIComponent(id)}/letters`)
  },
  async saveEmployeeLetterDetails(id, details) {
    if (AUTH_MODE === 'mock') throw new ApiError('Letters need the real server.')
    return request(`/admin/employees/${encodeURIComponent(id)}/letters`, { method: 'PATCH', body: JSON.stringify(details) })
  },
  // The document comes back as a file, not JSON; a refusal (missing details, rate limit) is JSON.
  async fetchEmployeeLetter(id, type, format, { inline = false } = {}) {
    if (AUTH_MODE === 'mock') throw new ApiError('Letters need the real server.')
    const path = `/admin/employees/${encodeURIComponent(id)}/letters/${type}/${format}${inline ? '?inline=1' : ''}`
    let response
    try {
      response = await fetch(`${API_URL}${path}`, { credentials: 'include', headers: { Accept: 'application/json' } })
    } catch {
      throw new ApiError('Cannot connect to the server. Check your connection and try again.')
    }
    if (!response.ok) {
      if (response.status === 401) notifyUnauthorized(path)
      const body = await response.json().catch(() => null)
      const message = response.status === 429
        ? 'Too many documents in a short time. Please wait a minute and try again.'
        : response.status >= 500 ? 'The document could not be made. Please try again later.' : body?.message ?? SAFE_ERROR_MESSAGE
      throw new ApiError(message, { status: response.status })
    }
    return response.blob()
  },
  async getEmployeePublicProfile(id) {
    if (AUTH_MODE === 'mock') return { employee: null }
    return request(`/agency/employees/${encodeURIComponent(id)}/profile`)
  },
  // Agency branding. Reading is open to the whole agency; everything else is owner-only (the server enforces it).
  // Every call resolves to { branding }. `kind` is 'logo', 'logo-collapsed' or 'favicon'.
  async getAgencyBranding() {
    if (AUTH_MODE === 'mock') return { branding: null }
    return request('/agency/branding')
  },
  async updateAgencyBranding(data) {
    if (AUTH_MODE === 'mock') return { branding: data }
    return request('/agency/branding', { method: 'PUT', body: JSON.stringify(data) })
  },
  // Multipart: the browser sets the Content-Type boundary itself.
  async uploadBrandingAsset(kind, file, { onProgress, signal } = {}) {
    if (AUTH_MODE === 'mock') return { branding: null }
    const form = new FormData()
    form.append('file', file, file.name)
    return uploadForm(`/agency/branding/${encodeURIComponent(kind)}`, form, { onProgress, signal })
  },
  async deleteBrandingAsset(kind) {
    if (AUTH_MODE === 'mock') return { branding: null }
    return request(`/agency/branding/${encodeURIComponent(kind)}`, { method: 'DELETE' })
  },
  async resetAgencyBranding() {
    if (AUTH_MODE === 'mock') return { branding: null }
    return request('/agency/branding', { method: 'DELETE' })
  },
  async listAgencyUsers() {
    if (AUTH_MODE === 'mock') return { users: [] }
    return request('/agency/users')
  },
  async listAgencyDirectory() {
    if (AUTH_MODE === 'mock') return { users: [] }
    return request('/agency/directory')
  },
  async listAgencyTeam() {
    if (AUTH_MODE === 'mock') return { employees: [] }
    return request('/agency/team')
  },
  async listAdminUsers({ page = 1, search = '', role, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { users: [], pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    if (role) query.set('role', role)
    if (search) query.set('search', search)
    return request(`/admin/users?${query.toString()}`)
  },
  async updateAdminUser(id, data) {
    if (AUTH_MODE === 'mock') return { user: { id, ...data } }
    return request(`/admin/users/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    })
  },
  async deleteAdminUser(id) {
    if (AUTH_MODE === 'mock') return { message: 'The account was permanently deleted.' }
    return request(`/admin/users/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async createAgencyUser({ name, email, role }) {
    if (AUTH_MODE === 'mock') return { user: { id: `${Date.now()}`, name, email, role, is_active: true } }
    return request('/agency/users', {
      method: 'POST',
      body: JSON.stringify({ name, email, role }),
    })
  },
  async updateAgencyUser(id, data) {
    if (AUTH_MODE === 'mock') return { user: { id, ...data } }
    return request(`/agency/users/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    })
  },
  async deleteAgencyUser(id) {
    if (AUTH_MODE === 'mock') return { message: 'The account was permanently deleted.' }
    return request(`/agency/users/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  // The owner's Clients tab. Filters: search, status (active|inactive), page, perPage.
  async listAgencyClients({ search = '', status = '', hasProjects = '', invited = '', page = 1, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { clients: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 }, limit: { used: 0, allowed: null, reached: false } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    if (search) query.set('search', search)
    if (status) query.set('status', status)
    if (hasProjects) query.set('has_projects', hasProjects)
    if (invited) query.set('invited', invited)
    return request(`/agency/clients?${query.toString()}`)
  },
  async getAgencyClient(id) {
    if (AUTH_MODE === 'mock') return { client: { id } }
    return request(`/agency/clients/${encodeURIComponent(id)}`)
  },
  async createAgencyClient(data) {
    if (AUTH_MODE === 'mock') return { client: { id: `${Date.now()}`, ...data } }
    return request('/agency/clients', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateAgencyClient(id, data) {
    if (AUTH_MODE === 'mock') return { client: { id, ...data } }
    return request(`/agency/clients/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async inviteAgencyClient(id) {
    if (AUTH_MODE === 'mock') return { message: 'Invitation sent.' }
    return request(`/agency/clients/${encodeURIComponent(id)}/invite`, { method: 'POST' })
  },
  async deleteAgencyClient(id) {
    if (AUTH_MODE === 'mock') return { message: 'The client was permanently deleted.' }
    return request(`/agency/clients/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async listAvailableEmployees() {
    if (AUTH_MODE === 'mock') return { employees: [] }
    return request('/agency/employees/available')
  },
  async createEmployeeAssignment(employeeId) {
    if (AUTH_MODE === 'mock') return { assignment: { id: Date.now(), employee: { id: employeeId }, status: 'active' } }
    return request('/agency/assignments', {
      method: 'POST',
      body: JSON.stringify({ employee_id: Number(employeeId) }),
    })
  },
  async listMyAssignments({ week } = {}) {
    if (AUTH_MODE === 'mock') return { assignments: [] }
    const query = week ? `?week=${encodeURIComponent(week)}` : ''
    return request(`/agency/assignments${query}`)
  },
  // Team queue: an employee's open projects in order, with what is happening now and the capacity left.
  // More hours on a ticket: the employee asks, the owner or a client answers.
  async requestMoreHours(ticketId, { hours, reason }) {
    if (AUTH_MODE === 'mock') return { hours_request: { id: Date.now(), status: 'pending', hours, reason } }
    return request(`/tickets/${encodeURIComponent(ticketId)}/hours-requests`, { method: 'POST', body: JSON.stringify({ hours, reason }) })
  },
  async cancelHoursRequest(id) {
    if (AUTH_MODE === 'mock') return { hours_request: { id, status: 'cancelled' } }
    return request(`/hours-requests/${encodeURIComponent(id)}/cancel`, { method: 'PATCH' })
  },
  async approveHoursRequest(id) {
    if (AUTH_MODE === 'mock') return { hours_request: { id, status: 'approved' } }
    return request(`/agency/hours-requests/${encodeURIComponent(id)}/approve`, { method: 'POST' })
  },
  async declineHoursRequest(id, note) {
    if (AUTH_MODE === 'mock') return { hours_request: { id, status: 'declined' } }
    return request(`/agency/hours-requests/${encodeURIComponent(id)}/decline`, { method: 'POST', body: JSON.stringify({ note: note || null }) })
  },
  async getAssignmentQueue(assignmentId) {
    if (AUTH_MODE === 'mock') return { now: null, up_next: [], pinned_work_item_ids: [], capacity: {} }
    return request(`/agency/assignments/${encodeURIComponent(assignmentId)}/queue`)
  },
  async previewQueueOrder(assignmentId, orderedWorkItemIds) {
    if (AUTH_MODE === 'mock') return { items: [], conflicts: [], fits: true }
    return request(`/agency/assignments/${encodeURIComponent(assignmentId)}/queue/preview`, { method: 'POST', body: JSON.stringify({ ordered_work_item_ids: orderedWorkItemIds }) })
  },
  async reorderQueue(assignmentId, orderedWorkItemIds) {
    if (AUTH_MODE === 'mock') return { now: null, up_next: [], pinned_work_item_ids: [], capacity: {} }
    return request(`/agency/assignments/${encodeURIComponent(assignmentId)}/queue/reorder`, { method: 'PATCH', body: JSON.stringify({ ordered_work_item_ids: orderedWorkItemIds }) })
  },
  async getMyQueue() {
    if (AUTH_MODE === 'mock') return { now: null, up_next: [], pinned_work_item_ids: [], capacity: {} }
    return request('/work-items/mine/queue')
  },
  async getEmployeeQueueAsAdmin(employeeId) {
    if (AUTH_MODE === 'mock') return { now: null, up_next: [], pinned_work_item_ids: [], capacity: {} }
    return request(`/admin/employees/${encodeURIComponent(employeeId)}/queue`)
  },
  // Urgent (rush) requests. Prices are quoted first; the owner alone accepts.
  async listRushRequests() {
    if (AUTH_MODE === 'mock') return { rush_requests: [] }
    return request('/agency/rush-requests')
  },
  async getRushRequest(id) {
    if (AUTH_MODE === 'mock') return { rush_request: null }
    return request(`/agency/rush-requests/${encodeURIComponent(id)}`)
  },
  async createRushRequest(data) {
    if (AUTH_MODE === 'mock') return { rush_request: { id: Date.now(), status: 'pending', ...data } }
    return request('/agency/rush-requests', { method: 'POST', body: JSON.stringify(data) })
  },
  async cancelRushRequest(id) {
    if (AUTH_MODE === 'mock') return { rush_request: { id, status: 'cancelled' } }
    return request(`/agency/rush-requests/${encodeURIComponent(id)}/cancel`, { method: 'PATCH' })
  },
  async acceptRushRequest(id, { confirmImpact = false } = {}) {
    if (AUTH_MODE === 'mock') return { rush_request: { id, status: 'fulfilled' } }
    return request(`/agency/rush-requests/${encodeURIComponent(id)}/accept`, { method: 'POST', body: JSON.stringify({ confirm_impact: confirmImpact }) })
  },
  async declineRushRequest(id) {
    if (AUTH_MODE === 'mock') return { rush_request: { id, status: 'cancelled' } }
    return request(`/agency/rush-requests/${encodeURIComponent(id)}/decline`, { method: 'POST' })
  },
  async listAdminRushRequests({ status, type, agencyId, page = 1, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { rush_requests: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 }, counts: { pending: 0, quoted: 0 } }
    return request(`/admin/rush-requests?${historyQuery({ status, type, agency_id: agencyId, page, per_page: perPage })}`)
  },
  async quoteRushRequest(id, data) {
    if (AUTH_MODE === 'mock') return { rush_request: { id, status: 'quoted' } }
    return request(`/admin/rush-requests/${encodeURIComponent(id)}/quote`, { method: 'POST', body: JSON.stringify(data) })
  },
  async rejectRushRequest(id, reason) {
    if (AUTH_MODE === 'mock') return { rush_request: { id, status: 'rejected' } }
    return request(`/admin/rush-requests/${encodeURIComponent(id)}/reject`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async listAdminCharges({ status, agencyId, from, to, page = 1, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { charges: [], totals: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 } }
    return request(`/admin/charges?${historyQuery({ status, agency_id: agencyId, from, to, page, per_page: perPage })}`)
  },
  async listAvailableEmployeesAsAdmin() {
    if (AUTH_MODE === 'mock') return { employees: [] }
    return request('/admin/employees/available')
  },  async getAssignmentUsage(id, week) {
    if (AUTH_MODE === 'mock') return { assignment_id: id, used: '0.00', remaining: DEFAULT_CAPACITY.weekly_hours.toFixed(2), days: [] }
    const query = week ? `?week=${encodeURIComponent(week)}` : ''
    return request(`/agency/assignments/${encodeURIComponent(id)}/usage${query}`)
  },
  async endEmployeeAssignment(id) {
    if (AUTH_MODE === 'mock') return { message: 'The employee assignment has ended.' }
    return request(`/agency/assignments/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async endAdminAssignment(id) {
    if (AUTH_MODE === 'mock') return { message: 'The employee assignment has ended.' }
    return request(`/admin/assignments/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  // Paginated; resolves to { projects, pagination, summary } where summary counts the whole agency.
  async listAgencyProjects({ page = 1, perPage = 25, ...filters } = {}) {
    if (AUTH_MODE === 'mock') {
      return {
        projects: [],
        pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 },
        summary: { total: 0, scheduled: 0, in_progress: 0, completed: 0, cancelled: 0 },
      }
    }
    const query = agencyProjectQuery(filters)
    query.set('page', String(page))
    query.set('per_page', String(perPage))
    return request(`/agency/projects?${query.toString()}`)
  },
  async getCapacity({ assignmentId, from, to }) {
    if (AUTH_MODE === 'mock') return { assignment_id: assignmentId, from, to, total_available_hours: '0.00', days: [] }
    const query = new URLSearchParams({ assignment_id: String(assignmentId), from, to })
    return request(`/agency/capacity?${query.toString()}`)
  },
  // One-call admin dashboard summary: { today, projects (counts), tickets, scheduled_hours, recent_projects }.
  // Agency onboarding wizard (admin). The contract document and logo upload after the agency exists, one request each.
  async createAgencyOwner(payload) {
    if (AUTH_MODE === 'mock') return { agency: { id: 'demo-agency', name: payload.agency?.name, status: 'active' }, owner: payload.owner, contract: null, warnings: [] }
    return request('/admin/agency-owners', { method: 'POST', body: JSON.stringify(payload) })
  },
  async activateAgency(id) {
    if (AUTH_MODE === 'mock') return { agency: { id, status: 'active' }, owner: null }
    return request(`/admin/agencies/${encodeURIComponent(id)}/activate`, { method: 'POST' })
  },
  async uploadContractDocument(agencyId, { file, onProgress, signal }) {
    if (AUTH_MODE === 'mock') return { document: null }
    const form = new FormData()
    form.append('file', file, file.name)
    return uploadForm(`/admin/agencies/${encodeURIComponent(agencyId)}/contract-documents`, form, { onProgress, signal })
  },
  contractDocumentUrl(agencyId, documentId) {
    return `${API_URL}/admin/agencies/${encodeURIComponent(agencyId)}/contract-documents/${encodeURIComponent(documentId)}`
  },
  agencyContractDocumentUrl() {
    return `${API_URL}/agency/contract/document`
  },

  // ---- Employee dashboard: requests, announcements, documents, team, own data, presence and notices. ----
  // `scope` is 'employee' (my own) or 'admin' (everyone's).
  async getMyHome() {
    if (AUTH_MODE === 'mock') return { to_answer: { notices: 0, questions: 0, requests: 0, policies: 0 }, open_requests: [], announcements: [] }
    return request('/my/home')
  },
  requestPath(scope, id) {
    const base = scope === 'admin' ? '/admin/employee-requests' : '/my/requests'
    return id ? `${base}/${encodeURIComponent(id)}` : base
  },
  async listEmployeeRequests(scope, filters = {}) {
    const query = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '' && value !== undefined)).toString()
    return request(`${this.requestPath(scope)}${query ? `?${query}` : ''}`)
  },
  async getRequestOptions() {
    return request('/my/requests/options')
  },
  async sendEmployeeRequest(data, files = []) {
    return request('/my/requests', { method: 'POST', body: formWith(data, files) })
  },
  async getEmployeeRequest(scope, id) {
    return request(this.requestPath(scope, id))
  },
  async replyEmployeeRequest(scope, id, body, files = []) {
    return request(`${this.requestPath(scope, id)}/messages`, { method: 'POST', body: formWith({ body }, files) })
  },
  async cancelEmployeeRequest(id) {
    return request(`${this.requestPath('employee', id)}/cancel`, { method: 'POST' })
  },
  async decideEmployeeRequest(id, status, note) {
    return request(`${this.requestPath('admin', id)}/decision`, { method: 'POST', body: JSON.stringify({ status, note: note || null }) })
  },
  async assignEmployeeRequest(id, assigneeId) {
    return request(`${this.requestPath('admin', id)}/assignee`, { method: 'PATCH', body: JSON.stringify({ assignee_id: assigneeId }) })
  },
  requestFileUrl(scope, id, fileId) {
    return `${API_URL}${this.requestPath(scope, id)}/files/${encodeURIComponent(fileId)}`
  },
  async listAnnouncements(scope) {
    return request(scope === 'admin' ? '/admin/announcements' : '/my/announcements')
  },
  async getAnnouncement(id) {
    return request(`/admin/announcements/${encodeURIComponent(id)}`)
  },
  async publishAnnouncement(data) {
    return request('/admin/announcements', { method: 'POST', body: JSON.stringify(data) })
  },
  async archiveAnnouncement(id) {
    return request(`/admin/announcements/${encodeURIComponent(id)}/archive`, { method: 'POST' })
  },
  async acknowledgeAnnouncement(id) {
    return request(`/my/announcements/${encodeURIComponent(id)}/acknowledge`, { method: 'POST' })
  },
  async listMyDocuments() {
    return request('/my/documents')
  },
  myDocumentUrl(documentId) {
    return `${API_URL}/my/documents/${encodeURIComponent(documentId)}/download`
  },
  async shareEmployeeDocument(id, documentId, shared) {
    return request(`/admin/employees/${encodeURIComponent(id)}/documents/${encodeURIComponent(documentId)}/share`, { method: 'PATCH', body: JSON.stringify({ shared }) })
  },
  async getWorkStatus() {
    return request('/my/status')
  },
  async setWorkStatus(data) {
    return request('/my/status', { method: 'POST', body: JSON.stringify(data) })
  },
  async clearWorkStatus() {
    return request('/my/status', { method: 'DELETE' })
  },
  async getMyTeam() {
    return request('/my/team')
  },
  async getMyData() {
    return request('/my/data')
  },
  async getMyNotices() {
    return request('/my/notices')
  },
  async explainPresence(id, explanation) {
    return request(`/my/presence/${encodeURIComponent(id)}/explain`, { method: 'POST', body: JSON.stringify({ explanation }) })
  },
  async acknowledgeNotice(id) {
    return request(`/my/notices/${encodeURIComponent(id)}/acknowledge`, { method: 'POST' })
  },
  async replyNotice(scope, id, body) {
    return request(`/${scope === 'admin' ? 'admin' : 'my'}/notices/${encodeURIComponent(id)}/replies`, { method: 'POST', body: JSON.stringify({ body }) })
  },
  // Without a status the server picks what matters in the current mode and says which it picked.
  async listPresenceCases(status) {
    return request(`/admin/presence/cases${status ? `?status=${encodeURIComponent(status)}` : ''}`)
  },
  async decidePresenceCase(id, data) {
    return request(`/admin/presence/cases/${encodeURIComponent(id)}/decision`, { method: 'POST', body: JSON.stringify(data) })
  },
  async listNotices() {
    return request('/admin/notices')
  },
  async issueNotice(data) {
    return request('/admin/notices', { method: 'POST', body: JSON.stringify(data) })
  },

  // ---- Attendance (employee self-service). The server clock is the only source of a punch time. ----
  // Private reports. `scope` is 'employee' (reports I wrote) or 'admin' (reports sent to me).
  privateReportPath(scope, id) {
    const base = scope === 'admin' ? '/admin/private-reports' : '/my/private-reports'
    return id ? `${base}/${encodeURIComponent(id)}` : base
  },
  async listPrivateReports(scope) {
    return request(this.privateReportPath(scope))
  },
  async getPrivateReportOptions() {
    return request('/my/private-reports/options')
  },
  async sendPrivateReport(data, files = []) {
    const body = files.length ? formWith({ ...data, hide_name: data.hide_name ? 1 : 0 }, files) : JSON.stringify(data)
    return request('/my/private-reports', { method: 'POST', body })
  },
  privateReportFileUrl(scope, id, fileId) {
    return `${API_URL}${this.privateReportPath(scope, id)}/files/${encodeURIComponent(fileId)}`
  },
  async getPrivateReport(scope, id) {
    return request(this.privateReportPath(scope, id))
  },
  async replyPrivateReport(scope, id, body, files = []) {
    return request(`${this.privateReportPath(scope, id)}/messages`, { method: 'POST', body: files.length ? formWith({ body }, files) : JSON.stringify({ body }) })
  },
  async setPrivateReportStatus(id, status) {
    return request(this.privateReportPath('admin', id), { method: 'PATCH', body: JSON.stringify({ status }) })
  },
  async getAttendanceToday() {
    return request('/attendance/today')
  },
  // action: 'check-in' | 'check-out' | 'break/start' | 'break/end'. Repeating one is safe: the server answers with the current state.
  // `extra` carries what the access rules asked for: { reason } outside the network, { day_note } at check-out.
  async attendanceAction(action, extra = {}) {
    return request(`/attendance/${action}`, { method: 'POST', body: JSON.stringify(extra) })
  },
  async getPunchChallenge(action) {
    return request('/attendance/phone-challenge', { method: 'POST', body: JSON.stringify({ action }) })
  },
  async getMyPhones() {
    return request('/attendance/phones')
  },
  async getPhoneSetupOptions(password) {
    return request('/attendance/phones/options', { method: 'POST', body: JSON.stringify({ password }) })
  },
  async savePhone(data) {
    return request('/attendance/phones', { method: 'POST', body: JSON.stringify(data) })
  },
  async reportPhoneLost(id) {
    return request(`/attendance/phones/${encodeURIComponent(id)}/lost`, { method: 'POST' })
  },
  async getComputerChallenge(action) {
    return request('/attendance/computer-challenge', { method: 'POST', body: JSON.stringify({ action }) })
  },
  async getMyComputers() {
    return request('/attendance/computers')
  },
  async getComputerSetupOptions(password) {
    return request('/attendance/computers/options', { method: 'POST', body: JSON.stringify({ password }) })
  },
  async saveComputer(data) {
    return request('/attendance/computers', { method: 'POST', body: JSON.stringify(data) })
  },
  async removeComputer(id) {
    return request(`/attendance/computers/${encodeURIComponent(id)}/lost`, { method: 'POST' })
  },
  async verifyComputer(data) {
    return request('/attendance/computer/verify', { method: 'POST', body: JSON.stringify(data) })
  },
  async listAccessPhones() {
    return request('/admin/attendance/access/phones')
  },
  async approvePhone(id) {
    return request(`/admin/attendance/access/phones/${encodeURIComponent(id)}/approve`, { method: 'POST' })
  },
  async revokePhone(id, reason) {
    return request(`/admin/attendance/access/phones/${encodeURIComponent(id)}/revoke`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async grantPhoneExemption(data) {
    return request('/admin/attendance/access/exemptions', { method: 'POST', body: JSON.stringify(data) })
  },
  async endPhoneExemption(id) {
    return request(`/admin/attendance/access/exemptions/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async listAttendanceDevices() {
    return request('/attendance/devices')
  },
  async removeAttendanceDevice(id) {
    return request(`/attendance/devices/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async getAttendanceDays({ from, to } = {}) {
    const query = new URLSearchParams()
    if (from) query.set('from', from)
    if (to) query.set('to', to)
    return request(`/attendance/days${query.size ? `?${query}` : ''}`)
  },
  async listAttendanceCorrections() {
    return request('/attendance/corrections')
  },
  async requestAttendanceCorrection(data) {
    return request('/attendance/corrections', { method: 'POST', body: JSON.stringify(data) })
  },
  async cancelAttendanceCorrection(id) {
    return request(`/attendance/corrections/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async getLeave(year) {
    return request(`/attendance/leave${year ? `?year=${encodeURIComponent(year)}` : ''}`)
  },
  async requestLeave(data) {
    return request('/attendance/leave', { method: 'POST', body: JSON.stringify(data) })
  },
  async cancelLeave(id) {
    return request(`/attendance/leave/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },

  // ---- Attendance (administrators) ----
  async getAdminAttendanceOverview(date) {
    return request(`/admin/attendance/overview${date ? `?date=${encodeURIComponent(date)}` : ''}`)
  },
  async listAdminAttendanceEmployees() {
    return request('/admin/attendance/employees')
  },
  async getAdminAttendanceMonth(employeeId, month) {
    return request(`/admin/attendance/employees/${encodeURIComponent(employeeId)}${month ? `?month=${encodeURIComponent(month)}` : ''}`)
  },
  async listAdminAttendanceRecords(params = {}) {
    const query = new URLSearchParams()
    Object.entries(params).forEach(([key, value]) => { if (value !== undefined && value !== null && value !== '') query.set(key, String(value)) })
    return request(`/admin/attendance/records${query.size ? `?${query}` : ''}`)
  },
  async saveAdminAttendanceRecord(data) {
    return request('/admin/attendance/records', { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteAdminAttendanceRecord(data) {
    return request('/admin/attendance/records', { method: 'DELETE', body: JSON.stringify(data) })
  },
  // Overtime and day-off work waiting for a decision.
  async listAdminExtraHours(status) {
    return request(`/admin/attendance/extra${status ? `?status=${encodeURIComponent(status)}` : ''}`)
  },
  async reviewAdminExtraHours(id, decision, note) {
    return request(`/admin/attendance/extra/${encodeURIComponent(id)}/${decision}`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async listAdminAttendanceCorrections(status) {
    return request(`/admin/attendance/corrections${status ? `?status=${encodeURIComponent(status)}` : ''}`)
  },
  async reviewAdminAttendanceCorrection(id, decision, note, overwrite = false) {
    return request(`/admin/attendance/corrections/${encodeURIComponent(id)}/${decision}`, { method: 'POST', body: JSON.stringify(overwrite ? { note, overwrite: true } : { note }) })
  },
  async askToWorkOnLeave(leaveId, note) {
    return request(`/attendance/leave/${encodeURIComponent(leaveId)}/work`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async decideLeaveWork(leaveId, decision, note) {
    return request(`/admin/attendance/leave/${encodeURIComponent(leaveId)}/work/${decision}`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async getMyPay() {
    return request('/my/pay')
  },
  myInvoiceUrl(id) {
    return `${API_URL}/my/pay/${encodeURIComponent(id)}/pdf`
  },
  async getMonthInvoices(month) {
    return request(`/admin/attendance/months/${encodeURIComponent(month)}/invoices`)
  },
  async issueMonthInvoices(month, reviewed = []) {
    return request(`/admin/attendance/months/${encodeURIComponent(month)}/invoices`, { method: 'POST', body: JSON.stringify({ reviewed }) })
  },
  adminInvoiceUrl(id) {
    return `${API_URL}/admin/attendance/invoices/${encodeURIComponent(id)}/pdf`
  },
  async getAttendanceInsights() {
    return request('/admin/attendance/insights')
  },
  async listAttendanceMonths() {
    return request('/admin/attendance/months')
  },
  async closeAttendanceMonth(month) {
    return request(`/admin/attendance/months/${encodeURIComponent(month)}/close`, { method: 'POST' })
  },
  async reopenAttendanceMonth(month, reason) {
    return request(`/admin/attendance/months/${encodeURIComponent(month)}/reopen`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  attendanceMonthExportUrl(month, format) {
    return `${API_URL}/admin/attendance/months/${encodeURIComponent(month)}/export/${format}`
  },
  async listAdminLeave(status) {
    return request(`/admin/attendance/leave${status ? `?status=${encodeURIComponent(status)}` : ''}`)
  },
  async reviewAdminLeave(id, decision, note) {
    return request(`/admin/attendance/leave/${encodeURIComponent(id)}/${decision}`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async cancelAdminLeave(id) {
    return request(`/admin/attendance/leave/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async getAdminAllowances(year) {
    return request(`/admin/attendance/allowances${year ? `?year=${encodeURIComponent(year)}` : ''}`)
  },
  async saveAdminAllowance(data) {
    return request('/admin/attendance/allowances', { method: 'PUT', body: JSON.stringify(data) })
  },
  async getAdminAttendanceSettings() {
    return request('/admin/attendance/settings')
  },
  async saveAdminAttendanceSettings(data) {
    return request('/admin/attendance/settings', { method: 'PUT', body: JSON.stringify(data) })
  },
  async saveAdminHoliday(data) {
    return request('/admin/attendance/holidays', { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteAdminHoliday(id) {
    return request(`/admin/attendance/holidays/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async saveAdminSchedule(employeeId, data) {
    return request(`/admin/attendance/schedules/${encodeURIComponent(employeeId)}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  // ---- Attendance access rules (administrators): policy groups, allowed networks, devices, review queue ----
  async getAdminAccess() {
    return request('/admin/attendance/access')
  },
  async setAdminAccessEnabled(enabled) {
    return request('/admin/attendance/access/enabled', { method: 'PUT', body: JSON.stringify({ enabled }) })
  },
  async createAccessGroup(name) {
    return request('/admin/attendance/access/groups', { method: 'POST', body: JSON.stringify({ name }) })
  },
  async updateAccessGroup(id, data) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(id)}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async deleteAccessGroup(id) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async setAccessMembers(id, userIds) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(id)}/members`, { method: 'PUT', body: JSON.stringify({ user_ids: userIds }) })
  },
  async addAccessNetwork(groupId, data) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(groupId)}/networks`, { method: 'POST', body: JSON.stringify(data) })
  },
  // `confirm` is only for the last network of a group that uses the network rule.
  async deleteAccessNetwork(id, confirm = false) {
    return request(`/admin/attendance/access/networks/${encodeURIComponent(id)}${confirm ? '?confirm=1' : ''}`, { method: 'DELETE' })
  },
  async getAccessPreview(groupId) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(groupId)}/preview`)
  },
  async testAccessIp(groupId, ip) {
    return request(`/admin/attendance/access/groups/${encodeURIComponent(groupId)}/test`, { method: 'POST', body: JSON.stringify({ ip }) })
  },
  async listAccessReview(status = 'pending') {
    return request(`/admin/attendance/access/review?status=${encodeURIComponent(status)}`)
  },
  async decideAccessReview(id, decision, note) {
    return request(`/admin/attendance/access/review/${encodeURIComponent(id)}/${decision}`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async listAccessDevices({ pending } = {}) {
    return request(`/admin/attendance/access/devices${pending ? '?pending=1' : ''}`)
  },
  async approveAccessDevice(id) {
    return request(`/admin/attendance/access/devices/${encodeURIComponent(id)}/approve`, { method: 'POST', body: JSON.stringify({}) })
  },
  async revokeAccessDevice(id) {
    return request(`/admin/attendance/access/devices/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async listAccessAudits() {
    return request('/admin/attendance/access/audits')
  },
  async getAdminAttendanceReport({ from, to, userId } = {}) {
    const query = new URLSearchParams({ from, to })
    if (userId) query.set('user_id', String(userId))
    return request(`/admin/attendance/report?${query}`)
  },
  // A link the browser can download (the session cookie goes with it).
  adminAttendanceReportUrl({ from, to, userId, type = 'summary' }) {
    const query = new URLSearchParams({ from, to, type, format: 'csv' })
    if (userId) query.set('user_id', String(userId))
    return `${API_URL}/admin/attendance/report?${query}`
  },
  async uploadAgencyLogo(agencyId, file, { onProgress, signal } = {}) {
    if (AUTH_MODE === 'mock') return { logo_url: null }
    const form = new FormData()
    form.append('file', file, file.name)
    return uploadForm(`/admin/agencies/${encodeURIComponent(agencyId)}/logo`, form, { onProgress, signal })
  },
  async listPlans({ activeOnly = false } = {}) {
    if (AUTH_MODE === 'mock') return { plans: [] }
    return request(`/admin/plans${activeOnly ? '?active=1' : ''}`)
  },
  async createPlan(data) {
    if (AUTH_MODE === 'mock') return { plan: data }
    return request('/admin/plans', { method: 'POST', body: JSON.stringify(data) })
  },
  async updatePlan(id, data) {
    if (AUTH_MODE === 'mock') return { plan: data }
    return request(`/admin/plans/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // Employees nobody holds, and admins or team leads who can manage an agency.
  async listAssignableEmployees({ search = '' } = {}) {
    if (AUTH_MODE === 'mock') return { employees: [] }
    return request(`/admin/employees/available${search ? `?search=${encodeURIComponent(search)}` : ''}`)
  },
  async listAccountManagers() {
    if (AUTH_MODE === 'mock') return { managers: [] }
    return request('/admin/account-managers')
  },
  // Manager screens: a manager's own team, and the admin's view of every manager.
  async getManagerDay(date) { return request(`/manager/day${date ? `?date=${encodeURIComponent(date)}` : ''}`) },
  async getManagerWeek(date) { return request(`/manager/week${date ? `?date=${encodeURIComponent(date)}` : ''}`) },
  async getManagerSalaries() { return request('/manager/salaries') },
  async getManagerProjects(employeeId, date) { return request(`/manager/projects?employee=${encodeURIComponent(employeeId)}${date ? `&date=${encodeURIComponent(date)}` : ''}`) },
  async addManagerTicket(projectId, ticket) { return request(`/manager/projects/${encodeURIComponent(projectId)}/tickets`, { method: 'POST', body: JSON.stringify(ticket) }) },
  async orderManagerTickets(projectId, ticketIds) { return request(`/manager/projects/${encodeURIComponent(projectId)}/tickets/reorder`, { method: 'PATCH', body: JSON.stringify({ ticket_ids: ticketIds.map(Number) }) }) },
  async getLoanHelpers(ticketId, from) { return request(`/manager/tickets/${encodeURIComponent(ticketId)}/helpers${from ? `?from=${encodeURIComponent(from)}` : ''}`) },
  async lendTicket(ticketId, loan) { return request(`/manager/tickets/${encodeURIComponent(ticketId)}/loan`, { method: 'POST', body: JSON.stringify(loan) }) },
  async approveManagerTicket(ticketId) { return request(`/manager/tickets/${encodeURIComponent(ticketId)}/approve`, { method: 'POST' }) },
  async takeBackLoan(loanId) { return request(`/manager/loans/${encodeURIComponent(loanId)}`, { method: 'DELETE' }) },
  async getAdminManagerFigures(date) { return request(`/admin/managers/week${date ? `?date=${encodeURIComponent(date)}` : ''}`) },
  async getAdminManagers(options = {}) {
    const values = typeof options === 'string' ? { date: options } : options
    const query = new URLSearchParams(Object.entries(values).filter(([, value]) => value !== '' && value !== undefined && value !== false).map(([key, value]) => [key, String(value)])).toString()
    return request(`/admin/managers/day${query ? `?${query}` : ''}`)
  },
  async getAdminManagerDay(id, date) { return request(`/admin/managers/${encodeURIComponent(id)}/day${date ? `?date=${encodeURIComponent(date)}` : ''}`) },
  async getAdminManagerWeek(id, date) { return request(`/admin/managers/${encodeURIComponent(id)}/week${date ? `?date=${encodeURIComponent(date)}` : ''}`) },  // Admin: the Agencies list and one agency's detail (contract fields are null until contracts exist).
  async listAdminAgencies({ page = 1, search = '', perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { agencies: [], pagination: { current_page: 1, last_page: 1, total: 0 } }
    return request(`/admin/agencies?${historyQuery({ page, search, per_page: perPage })}`)
  },
  async getAdminAgency(id) {
    if (AUTH_MODE === 'mock') return { agency: null }
    return request(`/admin/agencies/${encodeURIComponent(id)}`)
  },
  // Agency owner and client dashboard (owners get the full view, clients a reduced one).
  async getAgencyDashboard() {
    if (AUTH_MODE === 'mock') return { dashboard: null }
    return request('/agency/dashboard')
  },
  // Requests to the administrators: type is 'more_hours', 'employee', 'upgrade' or 'renewal'; notes and files are optional.
  // The GHL service types and their fields (one definition on the server, shared by every form).
  async getServiceCatalog() {
    if (AUTH_MODE === 'mock') return { types: [], employee_request: { roles: {}, max_hours_per_week: 36, max_duration_weeks: 52 } }
    return request('/agency/service-catalog')
  },
  async sendAgencyRequest({ type, message, files = [], details = null }) {
    if (AUTH_MODE === 'mock') return { message: 'Your request was sent.', notified: 0 }
    if (files.length > 0) {
      const form = new FormData()
      form.append('type', type)
      if (message) form.append('message', message)
      if (details) Object.entries(details).forEach(([key, value]) => form.append(`details[${key}]`, String(value)))
      files.forEach((file) => form.append('files[]', file, file.name))
      return request('/agency/requests', { method: 'POST', body: form })
    }
    return request('/agency/requests', { method: 'POST', body: JSON.stringify({ type, ...(message ? { message } : {}), ...(details ? { details } : {}) }) })
  },
  async listAgencyRequests({ type } = {}) {
    if (AUTH_MODE === 'mock') return { requests: [] }
    return request(`/agency/requests${type ? `?type=${encodeURIComponent(type)}` : ''}`)
  },
  requestAttachmentUrl(id) {
    return `${API_URL}/agency/request-attachments/${encodeURIComponent(id)}/download`
  },
  // Timeline review. `scope` is 'admin' or 'agency' and picks the audience's own endpoints; only admins schedule.
  async listTimelineReviews({ status, agency, search, page = 1, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { reviews: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 }, summary: { pending: 0, overdue: 0 } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    if (status) query.set('status', status)
    if (agency) query.set('agency', String(agency))
    if (search) query.set('search', search)
    return request(`/admin/timeline-reviews?${query.toString()}`)
  },
  async getTimelineReviewCount() {
    if (AUTH_MODE === 'mock') return { pending: 0, overdue: 0 }
    return request('/admin/timeline-reviews/count')
  },
  timelinePath(scope, id) {
    const base = scope === 'admin' ? '/admin/projects' : '/agency/projects'
    return `${base}/${encodeURIComponent(id)}/timeline`
  },
  async getTimeline(scope, id) {
    if (AUTH_MODE === 'mock') return null
    return request(this.timelinePath(scope, id))
  },
  async startTimelineReview(id) {
    return request(`${this.timelinePath('admin', id)}/start-review`, { method: 'POST' })
  },
  // `days` (the full list) and `tickets` ([{id, hours}], changed ones only) are saved together; either may be left out.
  async saveTimeline(id, { days, dueDate, note, tickets }) {
    return request(this.timelinePath('admin', id), { method: 'PATCH', body: JSON.stringify({ days, tickets, ...(dueDate ? { due_date: dueDate } : {}), ...(note ? { note } : {}) }) })
  },
  async confirmTimeline(id) {
    return request(`${this.timelinePath('admin', id)}/confirm`, { method: 'POST' })
  },
  async requestTimelineChanges(id, message) {
    return request(`${this.timelinePath('admin', id)}/request-changes`, { method: 'POST', body: JSON.stringify({ message }) })
  },
  async respondToTimeline(id, { note, files = [] }) {
    if (files.length > 0) {
      const form = new FormData()
      if (note) form.append('note', note)
      files.forEach((file) => form.append('files[]', file, file.name))
      return request(`${this.timelinePath('agency', id)}/respond`, { method: 'POST', body: form })
    }
    return request(`${this.timelinePath('agency', id)}/respond`, { method: 'POST', body: JSON.stringify({ note }) })
  },
  async listAgencyTickets(query = new URLSearchParams()) {
    if (AUTH_MODE === 'mock') return { tickets: [], pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }
    return request(`/agency/tickets?${query.toString()}`)
  },
  // The filtered ticket list as a download (CSV for Excel), or as JSON for the printable report.
  async downloadAgencyTickets(query = new URLSearchParams()) {
    const next = new URLSearchParams(query)
    next.set('format', 'csv')
    return this.downloadFile(`/agency/tickets/export?${next.toString()}`, 'tickets.csv')
  },
  async getAgencyTicketsReport(query = new URLSearchParams()) {
    if (AUTH_MODE === 'mock') return { agency: { name: 'Agency' }, tickets: [], summary: {}, names: {}, truncated: false, generated_at: new Date().toISOString() }
    const next = new URLSearchParams(query)
    next.set('format', 'json')
    return request(`/agency/tickets/export?${next.toString()}`)
  },
  async getAgencyEmployeesSummary() {
    if (AUTH_MODE === 'mock') return { seats: null, can_add: false, requests: [] }
    return request('/agency/employees/summary')
  },
  // Admin agency status (active or suspended). Suspending ends every session of that agency's users.
  async updateAdminAgency(id, status) {
    if (AUTH_MODE === 'mock') return { agency: { id, status } }
    return request(`/admin/agencies/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify({ status }) })
  },
  // Admin edit of an agency's name and company details. A blank tax number keeps the stored one.
  async updateAdminAgencyDetails(id, data) {
    if (AUTH_MODE === 'mock') return { agency: { id, ...data } }
    return request(`/admin/agencies/${encodeURIComponent(id)}/details`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // Admin edit of an agency's contract (created on first save) and its held employees.
  async updateAdminAgencyContract(id, data) {
    if (AUTH_MODE === 'mock') return { contract: null, contract_form: data }
    return request(`/admin/agencies/${encodeURIComponent(id)}/contract`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async assignAdminAgencyEmployee(id, employeeId) {
    if (AUTH_MODE === 'mock') return { assignment: { id: Date.now(), employee_id: employeeId } }
    return request(`/admin/agencies/${encodeURIComponent(id)}/employees`, { method: 'POST', body: JSON.stringify({ employee_id: employeeId }) })
  },
  async updateAdminAgencyBranding(id, data) {
    if (AUTH_MODE === 'mock') return { branding: data }
    return request(`/admin/agencies/${encodeURIComponent(id)}/branding`, { method: 'PATCH', body: JSON.stringify(data) })
  },  async getAdminDashboard({ status, week, employeeFilter } = {}) {
    if (AUTH_MODE === 'mock') {
      return {
        today: '',
        week_start: '',
        week_end: '',
        generated_at: new Date().toISOString(),
        weekly_budget_hours: 36,
        employees: { total: 0, active: 0, inactive: 0, available: 0, held: 0, overloaded: 0, avg_utilization_percent: 0 },
        agencies: { total: 0, active: 0, suspended: 0 },
        employee_capacity: [],
        agency_rows: [],
        attention: [],
        work_summary: { projects: { total: 0, scheduled: 0, in_progress: 0, completed: 0 }, tickets: { total: 0 } },
        projects: { total: 0, scheduled: 0, in_progress: 0, completed: 0, cancelled: 0 },
        tickets: { total: 0 },
        scheduled_hours: Array.from({ length: 7 }, () => ({ date: '', hours: '0.00' })),
        recent_projects: [],
      }
    }
    // employeeFilter ('available', 'held', 'overloaded') narrows only the employee capacity list.
    const query = historyQuery({ status, week, employee_filter: employeeFilter && employeeFilter !== 'all' ? employeeFilter : undefined })
    return request(`/admin/dashboard${query ? `?${query}` : ''}`)
  },
  // Notifications for the signed-in user. `signal` lets callers abort stale polls.
  async getNotifications({ unread = false, cursor, signal } = {}) {
    if (AUTH_MODE === 'mock') return { notifications: [], next_cursor: null, unread_count: 0 }
    const query = new URLSearchParams()
    if (unread) query.set('unread', '1')
    if (cursor) query.set('cursor', cursor)
    const suffix = query.toString() ? `?${query.toString()}` : ''
    return request(`/notifications${suffix}`, { signal })
  },
  async getNotificationUnreadCount({ signal } = {}) {
    if (AUTH_MODE === 'mock') return { count: 0 }
    return request('/notifications/unread-count', { signal })
  },
  async markNotificationRead(id) {
    if (AUTH_MODE === 'mock') return { notification: { id }, unread_count: 0 }
    return request(`/notifications/${encodeURIComponent(id)}/read`, { method: 'POST' })
  },
  async markAllNotificationsRead() {
    if (AUTH_MODE === 'mock') return { unread_count: 0 }
    return request('/notifications/read-all', { method: 'POST' })
  },
  async getNotificationPreferences() {
    if (AUTH_MODE === 'mock') return { preferences: [] }
    return request('/notifications/preferences')
  },
  // `preferences` is [{type, in_app?, email?}]; locked rows always keep in-app on.
  async updateNotificationPreferences(preferences) {
    if (AUTH_MODE === 'mock') return { preferences }
    return request('/notifications/preferences', { method: 'PUT', body: JSON.stringify({ preferences }) })
  },
  // Attachments: private files on tickets. Downloads go through attachmentUrl() so the browser sends the session cookie.
  async listTicketAttachments(ticketId) {
    if (AUTH_MODE === 'mock') return { attachments: [], limits: null }
    return request(`/tickets/${encodeURIComponent(ticketId)}/attachments`)
  },
  // Sends files (and an optional comment) as multipart. `onProgress(0-100)` reports the upload.
  async uploadTicketAttachments(ticketId, { files, comment, isInternal = false, onProgress, signal } = {}) {
    if (AUTH_MODE === 'mock') return { attachments: [] }
    const form = new FormData()
    files.forEach((file) => form.append('files[]', file, file.name))
    if (comment) form.append('comment', comment)
    if (isInternal) form.append('is_internal', '1')
    return uploadForm(`/tickets/${encodeURIComponent(ticketId)}/attachments`, form, { onProgress, signal })
  },
  async deleteAttachment(id) {
    if (AUTH_MODE === 'mock') return { message: 'The file was removed.' }
    return request(`/attachments/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  attachmentUrl(id, { inline = false } = {}) {
    return `${API_URL}/attachments/${encodeURIComponent(id)}/download${inline ? '?inline=1' : ''}`
  },
  // Work activity. The heartbeat only says whether the tab was idle; the server measures the time.
  async sendHeartbeat({ idle = false, signal } = {}) {
    if (AUTH_MODE === 'mock') return { interval_seconds: 60, idle_after_minutes: 5 }
    return request('/employee/heartbeat', { method: 'POST', body: JSON.stringify({ idle }), signal })
  },
  // Employee consent notice. Returns the notice text only, never any recorded activity.
  async getMonitoringPolicy() {
    if (AUTH_MODE === 'mock') return { policy: { version: '0', title: '', summary: '', categories: [], not_collected: [], viewers: '', retention: '' }, consent: { accepted: true } }
    return request('/employee/monitoring-policy')
  },
  async acceptMonitoringPolicy(policyVersion) {
    if (AUTH_MODE === 'mock') return { consent: { accepted: true } }
    return request('/employee/monitoring-policy/accept', { method: 'POST', body: JSON.stringify({ policy_version: policyVersion }) })
  },
  // Admins and agency owners only. Owners use the /agency route, which is limited to their own agency's employees.
  async getEmployeeActivity(id, { from, to, eventType, page = 1, scope = 'admin' } = {}) {
    if (AUTH_MODE === 'mock') return { employee: { id, name: '' }, events: [], pagination: { current_page: 1, last_page: 1, per_page: 50, total: 0 } }
    const query = new URLSearchParams({ page: String(page) })
    if (from) query.set('from', from)
    if (to) query.set('to', to)
    if (eventType) query.set('event_type', eventType)
    return request(`/${scope}/employees/${encodeURIComponent(id)}/activity?${query}`)
  },
  async getEmployeePerformance(id, { from, to, scope = 'admin' } = {}) {
    if (AUTH_MODE === 'mock') return { employee: { id, name: '' }, days: [], weeks: [], totals: {} }
    const query = new URLSearchParams()
    if (from) query.set('from', from)
    if (to) query.set('to', to)
    return request(`/${scope}/employees/${encodeURIComponent(id)}/performance?${query}`)
  },
  // Browser tab history: administrators only, read-only (there is deliberately no write method here).
  // The employee's own view: is the extension connected, and is browser activity being recorded right now?
  async getBrowserTrackingStatus() {
    if (AUTH_MODE === 'mock') return { consented: false, extension_connected: false, active_work: null, recording: false, retention_days: 365 }
    return request('/browser-history/me')
  },
  async getBrowserHistorySummary(filters = {}) {
    if (AUTH_MODE === 'mock') return { totals: { visits: 0, unique_domains: 0, tabs_opened: 0, seconds: 0 }, top_domains: [], daily: [] }
    return request(`/admin/browser-history/summary?${historyQuery(filters)}`)
  },
  // Work snapshots (administrators, read-only). The picture itself is loaded with the signed-in session, never cached.
  async getWorkSnapshots(filters = {}, { page = 1, perPage = 24 } = {}) {
    if (AUTH_MODE === 'mock') return { snapshots: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    Object.entries(filters).forEach(([key, value]) => { if (value) query.set(key, String(value)) })
    return request(`/admin/browser-history/snapshots?${query.toString()}`)
  },
  workSnapshotUrl(id) {
    // Used directly as an <img> source, so it needs the API address; a bare path would ask the web app for it.
    return `${API_URL}/admin/browser-history/snapshots/${encodeURIComponent(id)}/image`
  },
  async getBrowserHistoryEvents(filters = {}, { page = 1, perPage = 50 } = {}) {
    if (AUTH_MODE === 'mock') return { events: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 } }
    return request(`/admin/browser-history/events?${historyQuery(filters)}&page=${page}&per_page=${perPage}`)
  },
  // Files on a project brief.
  async listProjectAttachments(projectId) {
    if (AUTH_MODE === 'mock') return { attachments: [], limits: null, can_upload: false }
    return request(`/projects/${encodeURIComponent(projectId)}/attachments`)
  },
  async uploadProjectAttachments(projectId, files, { onProgress, signal } = {}) {
    if (AUTH_MODE === 'mock') return { attachments: [] }
    const form = new FormData()
    files.forEach((file) => form.append('files[]', file, file.name))
    return uploadForm(`/projects/${encodeURIComponent(projectId)}/attachments`, form, { onProgress, signal })
  },
  async deleteProjectAttachment(id) {
    if (AUTH_MODE === 'mock') return { message: 'The file was removed.' }
    return request(`/project-attachments/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  projectAttachmentUrl(id, { inline = false } = {}) {
    return `${API_URL}/project-attachments/${encodeURIComponent(id)}/download${inline ? '?inline=1' : ''}`
  },
  // Time tracking. Only the assigned employee logs; admins correct entries with a reason.
  async getActiveTimer({ signal } = {}) {
    if (AUTH_MODE === 'mock') return { entry: null, server_time: new Date().toISOString() }
    return request('/time/active', { signal })
  },
  async startTimer(ticketId) {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), running: true }, stopped: null }
    return request(`/tickets/${encodeURIComponent(ticketId)}/time/start`, { method: 'POST' })
  },
  // Time straight on a project that has no tickets.
  async startProjectTimer(projectId) {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), running: true }, stopped: null }
    return request(`/work-items/${encodeURIComponent(projectId)}/time/start`, { method: 'POST' })
  },
  async logProjectTime(projectId, { entryDate, minutes, note }) {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), minutes, note } }
    return request(`/work-items/${encodeURIComponent(projectId)}/time`, { method: 'POST', body: JSON.stringify({ entry_date: entryDate, minutes, note: note || null }) })
  },
  async stopTimer() {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), running: false } }
    return request('/time/stop', { method: 'POST' })
  },
  async logTime(ticketId, { entryDate, minutes, note }) {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), minutes, note } }
    return request(`/tickets/${encodeURIComponent(ticketId)}/time`, {
      method: 'POST',
      body: JSON.stringify({ entry_date: entryDate, minutes, note: note || null }),
    })
  },
  async updateTimeEntry(id, data) {
    if (AUTH_MODE === 'mock') return { entry: { id, ...data } }
    return request(`/time/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async deleteTimeEntry(id, reason) {
    if (AUTH_MODE === 'mock') return { message: 'The time entry was removed.' }
    return request(`/time/${encodeURIComponent(id)}`, { method: 'DELETE', body: JSON.stringify(reason ? { reason } : {}) })
  },
  async getTicketTime(ticketId) {
    if (AUTH_MODE === 'mock') return { entries: [], entries_visible: true, totals: { logged_hours: 0, estimated_hours: 0, over_estimate: false, percent: null } }
    return request(`/tickets/${encodeURIComponent(ticketId)}/time`)
  },
  async getTimesheetWeek(week) {
    if (AUTH_MODE === 'mock') return { week_start: week, week_end: week, days: [], tickets: [], totals: { logged_hours: 0, scheduled_hours: 0 } }
    return request(`/time/week${week ? `?week=${encodeURIComponent(week)}` : ''}`)
  },
  // Logged vs scheduled vs estimated hours. `scope` is 'admin' or 'agency'.
  async getTimeSummary(scope, { from, to, groupBy }) {
    if (AUTH_MODE === 'mock') return { from, to, group_by: groupBy, rows: [], totals: { logged_hours: 0, scheduled_hours: 0, estimated_hours: 0, utilization: null } }
    return request(`/${scope === 'admin' ? 'admin' : 'agency'}/time-summary?${new URLSearchParams({ from, to, group_by: groupBy })}`)
  },
  timeSummaryCsvUrl(scope, { from, to, groupBy }) {
    return `${API_URL}/${scope === 'admin' ? 'admin' : 'agency'}/time-summary?${new URLSearchParams({ from, to, group_by: groupBy, format: 'csv' })}`
  },
  async getAgencyProject(id) {
    if (AUTH_MODE === 'mock') return { project: null }
    return request(`/agency/projects/${encodeURIComponent(id)}`)
  },
  async createAgencyProject(data) {
    if (AUTH_MODE === 'mock') return { project: { id: Date.now(), ...data, status: 'scheduled', schedule: [] } }
    return request('/agency/projects', { method: 'POST', body: JSON.stringify(data) })
  },
  // Agency owners only. Never sends `status`: it follows ticket completion or the cancel action.
  async updateAgencyProject(id, data) {
    if (AUTH_MODE === 'mock') return { project: { id, ...data } }
    return request(`/agency/projects/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // The project's employee timeline (agency owners, own agency only).
  // The agency owner's work history of their own employees: `section` is overview, browsing, snapshots or activity.
  async getAgencyMonitoring(section, filters = {}) {
    if (AUTH_MODE === 'mock') return { range: filters, snapshots_enabled: false, totals: { employees: 0, sharing: 0, active_seconds: 0, idle_seconds: 0, browsing_seconds: 0, pages: 0, snapshots: 0 }, employees: [], top_sites: [], latest_snapshots: [], visits: [], snapshots: [], events: [], pagination: { current_page: 1, last_page: 1, per_page: 50, total: 0 } }
    const query = new URLSearchParams()
    Object.entries(filters).forEach(([key, value]) => { if (value) query.set(key, String(value)) })
    return request(`/agency/monitoring/${section}?${query}`)
  },
  agencySnapshotUrl(id) {
    // Used directly as an <img> source, so it needs the API address.
    return `${API_URL}/agency/monitoring/snapshots/${encodeURIComponent(id)}/image`
  },
  async getProjectActivity(id, { eventType, page = 1 } = {}) {
    if (AUTH_MODE === 'mock') return { employee: { id: 0, name: '', photo_url: null }, project: { id, title: '' }, events: [], pagination: { current_page: 1, last_page: 1, per_page: 50, total: 0 } }
    const query = new URLSearchParams({ page: String(page) })
    if (eventType) query.set('event_type', eventType)
    return request(`/agency/projects/${encodeURIComponent(id)}/activity?${query}`)
  },
  async cancelAgencyProject(id) {
    if (AUTH_MODE === 'mock') return { project: { id, status: 'cancelled' } }
    return request(`/agency/projects/${encodeURIComponent(id)}/cancel`, { method: 'PATCH' })
  },
  async listProjectTickets(workItemId) {
    if (AUTH_MODE === 'mock') return { tickets: [] }
    return request(`/agency/projects/${encodeURIComponent(workItemId)}/tickets`)
  },
  async createProjectTicket(workItemId, data) {
    if (AUTH_MODE === 'mock') return { ticket: { id: Date.now(), work_item_id: workItemId, ...data, status: 'todo' } }
    return request(`/agency/projects/${encodeURIComponent(workItemId)}/tickets`, {
      method: 'POST',
      body: JSON.stringify(data),
    })
  },
  async updateTicket(id, data) {
    if (AUTH_MODE === 'mock') return { ticket: { id, ...data } }
    return request(`/agency/tickets/${encodeURIComponent(id)}`, {
      method: 'PATCH',
      body: JSON.stringify(data),
    })
  },
  async cancelTicket(id) {
    if (AUTH_MODE === 'mock') return { ticket: { id, status: 'cancelled' } }
    return request(`/agency/tickets/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async reorderProjectTickets(workItemId, ticketIds) {
    if (AUTH_MODE === 'mock') return { tickets: [] }
    return request(`/agency/projects/${encodeURIComponent(workItemId)}/tickets/reorder`, {
      method: 'PATCH',
      body: JSON.stringify({ ticket_ids: ticketIds.map(Number) }),
    })
  },
  async listMyTickets() {
    if (AUTH_MODE === 'mock') return { tickets: [] }
    return request('/work-items/mine/tickets')
  },
  async updateTicketStatus(id, status) {
    if (AUTH_MODE === 'mock') return { ticket: { id, status } }
    return request(`/tickets/${encodeURIComponent(id)}/status`, {
      method: 'PATCH',
      body: JSON.stringify({ status }),
    })
  },
  // Resolves to { comments, total } (the latest 200, oldest first).
  async listTicketComments(id) {
    if (AUTH_MODE === 'mock') return { comments: [], total: 0 }
    return request(`/tickets/${encodeURIComponent(id)}/comments`)
  },
  // `isInternal` posts an internal note (admin and the assigned employee only).
  // Resolves to { comment }, or { held: true, message } when the account manager has to check it first.
  async createTicketComment(id, body, { isInternal = false, topic = '' } = {}) {
    if (AUTH_MODE === 'mock') return { comment: { id: Date.now(), ticket_id: id, body, is_internal: isInternal } }
    return request(`/tickets/${encodeURIComponent(id)}/comments`, {
      method: 'POST',
      body: JSON.stringify({ body, ...(isInternal ? { is_internal: true } : {}), ...(topic ? { topic } : {}) }),
    })
  },
  async listTicketAccess(id) {
    if (AUTH_MODE === 'mock') return { entries: [], can_edit: false }
    return request(`/tickets/${encodeURIComponent(id)}/access`)
  },
  async addTicketAccess(id, data) {
    if (AUTH_MODE === 'mock') return { entry: { id: Date.now(), ...data } }
    return request(`/tickets/${encodeURIComponent(id)}/access`, { method: 'POST', body: JSON.stringify(data) })
  },
  async removeTicketAccess(id, entryId) {
    if (AUTH_MODE === 'mock') return { deleted: true }
    return request(`/tickets/${encodeURIComponent(id)}/access/${encodeURIComponent(entryId)}`, { method: 'DELETE' })
  },
  async getClientConversations() {
    if (AUTH_MODE === 'mock') return { threads: [], held: [], blocked: [] }
    return request('/client-conversations')
  },
  async decideClientMessage(id, approve) {
    if (AUTH_MODE === 'mock') return { status: approve ? 'approved' : 'rejected' }
    return request(`/client-conversations/${encodeURIComponent(id)}/${approve ? 'approve' : 'reject'}`, { method: 'POST' })
  },
  // Resolves to { ticket, project: {id, title, status, agency_name}, timeline: [first page of events] }.
  async getTicketByKey(key) {
    if (AUTH_MODE === 'mock') return { ticket: null, project: null, timeline: [] }
    return request(`/tickets/key/${encodeURIComponent(key)}`)
  },
  // Support module: the agency portal (`/agency/support/*`) and the staff console (`/staff/*`). Tickets are addressed by ref (DG-1048).
  async getSupportForm() {
    if (AUTH_MODE === 'mock') return { types: [], services: [], priorities: [], end_clients: [], projects: [] }
    return request('/agency/support/form')
  },
  async suggestSupportPriority(data) {
    if (AUTH_MODE === 'mock') return { priority: 'normal', label: 'P3 Normal' }
    return request('/agency/support/suggest-priority', { method: 'POST', body: JSON.stringify(data) })
  },
  async scanSupportText(text) {
    if (AUTH_MODE === 'mock') return { found: [] }
    return request('/support/scan-text', { method: 'POST', body: JSON.stringify({ text }) })
  },
  // Open support tickets that may already say the same as the one being written. Creates nothing.
  async findSimilarSupportTickets(body) {
    if (AUTH_MODE === 'mock') return { similar: [] }
    return request('/agency/support/similar', { method: 'POST', body: JSON.stringify(body) })
  },
  async listSupportTickets(params = {}) {
    if (AUTH_MODE === 'mock') return { tickets: [], counts: {}, pagination: { current_page: 1, last_page: 1, total: 0 } }
    return request(`/agency/support/tickets?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== '' && value != null))}`)
  },
  async createSupportTicket(data) {
    if (AUTH_MODE === 'mock') return { ticket: { id: Date.now(), ref: 'DG-0000' } }
    return request('/agency/support/tickets', { method: 'POST', body: JSON.stringify(data) })
  },
  async getSupportTicket(ref) {
    if (AUTH_MODE === 'mock') return { ticket: null }
    return request(`/agency/support/tickets/${encodeURIComponent(ref)}`)
  },
  async reopenSupportTicket(ref, reason) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/agency/support/tickets/${encodeURIComponent(ref)}/reopen`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  async confirmSupportResolution(ref) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/agency/support/tickets/${encodeURIComponent(ref)}/confirm`, { method: 'POST' })
  },
  async addTicketLink(ticketId, { url, title, isInternal = false }) {
    if (AUTH_MODE === 'mock') return { attachment: { id: Date.now(), url, title } }
    return request(`/tickets/${encodeURIComponent(ticketId)}/links`, { method: 'POST', body: JSON.stringify({ url, title: title || undefined, ...(isInternal ? { is_internal: true } : {}) }) })
  },
  async listStaffTickets(params = {}) {
    if (AUTH_MODE === 'mock') return { tickets: [], counts: {}, pagination: { current_page: 1, last_page: 1, total: 0 } }
    return request(`/staff/tickets?${new URLSearchParams(Object.entries(params).filter(([, value]) => value !== '' && value != null))}`)
  },
  async getStaffTicket(ref) {
    if (AUTH_MODE === 'mock') return { ticket: null }
    return request(`/staff/tickets/${encodeURIComponent(ref)}`)
  },
  async transitionStaffTicket(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/transition`, { method: 'POST', body: JSON.stringify(data) })
  },
  async returnStaffTicket(ref, reason) {
    if (AUTH_MODE === 'mock') return { message: '' }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/return`, { method: 'POST', body: JSON.stringify({ reason }) })
  },
  // Who on the staff suits a support ticket, by rules on the server. Assigns nothing.
  async suggestAssignee(ref) {
    if (AUTH_MODE === 'mock') return { suggestions: [], clear: false, message: 'Suggestions need the live server.', reviewer: null, reviewer_message: null, record: { decided: 0, accepted: 0 } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/assignee-suggestion`, { method: 'POST' })
  },
  async assignStaffTicket(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/assign`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateStaffTicket(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  // The support copilot for our own staff: a summary or a draft reply. Sends nothing.
  async askTicketCopilot(ref, mode) {
    return request(`/staff/tickets/${encodeURIComponent(ref)}/copilot`, { method: 'POST', body: JSON.stringify({ mode }) })
  },
  async getStaffTicketTime(ref) {
    if (AUTH_MODE === 'mock') return { time: { entries: [], actual_minutes: 0, billable_minutes: 0, estimate_hours: null } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/time`)
  },
  async logStaffTicketTime(ref, data) {
    if (AUTH_MODE === 'mock') return { time: { entries: [], actual_minutes: 0, billable_minutes: 0, estimate_hours: null } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/time`, { method: 'POST', body: JSON.stringify(data) })
  },
  async classifyStaffTicket(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/scope`, { method: 'POST', body: JSON.stringify(data) })
  },
  async approveStaffTicketScope(ref) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/scope/approve`, { method: 'POST' })
  },
  async listCannedResponses() {
    if (AUTH_MODE === 'mock') return { responses: [] }
    return request('/staff/canned-responses')
  },
  async submitSupportFeedback(ref, data) {
    if (AUTH_MODE === 'mock') return { message: 'ok' }
    return request(`/agency/support/tickets/${encodeURIComponent(ref)}/feedback`, { method: 'POST', body: JSON.stringify(data) })
  },
  async sendTicketQuote(ref, data) {
    if (AUTH_MODE === 'mock') return { quotes: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/quote`, { method: 'POST', body: JSON.stringify(data) })
  },
  async withdrawTicketQuote(ref) {
    if (AUTH_MODE === 'mock') return { quotes: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/quote`, { method: 'DELETE' })
  },
  async answerSupportQuote(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref } }
    return request(`/agency/support/tickets/${encodeURIComponent(ref)}/quote`, { method: 'POST', body: JSON.stringify(data) })
  },
  async bulkStaffTickets(data) {
    if (AUTH_MODE === 'mock') return { results: [], done: 0 }
    return request('/staff/tickets/bulk', { method: 'POST', body: JSON.stringify(data) })
  },
  async listSavedViews() {
    if (AUTH_MODE === 'mock') return { views: [] }
    return request('/staff/saved-views')
  },
  async saveSavedView(data) {
    if (AUTH_MODE === 'mock') return { views: [] }
    return request('/staff/saved-views', { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteSavedView(id) {
    if (AUTH_MODE === 'mock') return { views: [] }
    return request(`/staff/saved-views/${id}`, { method: 'DELETE' })
  },
  async getStaffWorkload() {
    if (AUTH_MODE === 'mock') return { people: [], unassigned: 0 }
    return request('/staff/workload')
  },
  async getAgencyEntitlement(agencyId) {
    if (AUTH_MODE === 'mock') return { entitlement: null }
    return request(`/staff/agencies/${agencyId}/entitlement`)
  },
  async saveAgencyEntitlement(agencyId, data) {
    if (AUTH_MODE === 'mock') return { entitlement: data }
    return request(`/staff/agencies/${agencyId}/entitlement`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async listRecurringTickets() {
    if (AUTH_MODE === 'mock') return { schedules: [] }
    return request('/agency/support/recurring')
  },
  async createRecurringTicket(data) {
    if (AUTH_MODE === 'mock') return { id: 1 }
    return request('/agency/support/recurring', { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteRecurringTicket(id) {
    if (AUTH_MODE === 'mock') return { message: 'ok' }
    return request(`/agency/support/recurring/${id}`, { method: 'DELETE' })
  },
  async getTicketQa(ref) {
    if (AUTH_MODE === 'mock') return { library: {}, runs: [], bug: {} }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/qa`)
  },
  async recordTicketQa(ref, data) {
    if (AUTH_MODE === 'mock') return { status: 'resolved', runs: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/qa`, { method: 'POST', body: JSON.stringify(data) })
  },
  async saveTicketBug(ref, data) {
    if (AUTH_MODE === 'mock') return { bug: data }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/bug`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async listTicketApprovals(ref) {
    if (AUTH_MODE === 'mock') return { approvals: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/approvals`)
  },
  async requestTicketApproval(ref, data) {
    if (AUTH_MODE === 'mock') return { approvals: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/approvals`, { method: 'POST', body: JSON.stringify(data) })
  },
  async decideTicketApproval(ref, id, data) {
    if (AUTH_MODE === 'mock') return { approvals: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/approvals/${id}`, { method: 'POST', body: JSON.stringify(data) })
  },
  async getTicketRelations(ref) {
    if (AUTH_MODE === 'mock') return { relations: [], watching: false, watchers: 0 }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/relations`)
  },
  async addTicketRelation(ref, data) {
    if (AUTH_MODE === 'mock') return { relations: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/relations`, { method: 'POST', body: JSON.stringify(data) })
  },
  async removeTicketRelation(ref, id) {
    if (AUTH_MODE === 'mock') return { relations: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/relations/${id}`, { method: 'DELETE' })
  },
  async watchTicket(ref, on) {
    if (AUTH_MODE === 'mock') return { watching: on }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/watch`, { method: 'POST', body: JSON.stringify({ on }) })
  },
  async getSupportSettings() {
    if (AUTH_MODE === 'mock') return { settings: {} }
    return request('/staff/settings')
  },
  async saveSupportSettings(data) {
    if (AUTH_MODE === 'mock') return { settings: data }
    return request('/staff/settings', { method: 'PUT', body: JSON.stringify(data) })
  },
  async listTicketAssignments(ref) {
    if (AUTH_MODE === 'mock') return { assignments: [] }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/assignments`)
  },
  async convertStaffTicket(ref, data) {
    if (AUTH_MODE === 'mock') return { ticket: { ref }, project: null }
    return request(`/staff/tickets/${encodeURIComponent(ref)}/convert`, { method: 'POST', body: JSON.stringify(data) })
  },
  async getStaffDashboard({ from, to } = {}) {
    if (AUTH_MODE === 'mock') return { kpis: null }
    return request(`/staff/dashboard?${new URLSearchParams(Object.entries({ from, to }).filter(([, value]) => value))}`)
  },
  async setStaffCapabilities(userId, capabilities) {
    if (AUTH_MODE === 'mock') return { person: { id: userId, capabilities } }
    return request(`/staff/people/${encodeURIComponent(userId)}/capabilities`, { method: 'PATCH', body: JSON.stringify({ capabilities }) })
  },
  // Team tasks: the internal team's own spaces, lists and tasks.
  async searchTeam(q) {
    if (AUTH_MODE === 'mock') return { departments: [], people: [], tasks: [] }
    return request(`/team/search?q=${encodeURIComponent(q)}`)
  },

  async getTeamInbox(filter = 'all') {
    if (AUTH_MODE === 'mock') return { items: [], unread: 0 }
    return request(`/team/inbox?filter=${encodeURIComponent(filter)}`)
  },
  async readAllTeamInbox() {
    if (AUTH_MODE === 'mock') return { unread: 0 }
    return request('/team/inbox/read-all', { method: 'POST' })
  },
  async getTeamPlanning(spaceId) {
    if (AUTH_MODE === 'mock') return { sprints: [], goals: [], can_plan: false }
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/planning`)
  },
  async createTeamSprint(spaceId, data) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/sprints`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTeamSprint(id, changes) {
    return request(`/team/sprints/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async startTeamSprint(id) {
    return request(`/team/sprints/${encodeURIComponent(id)}/start`, { method: 'POST' })
  },
  async completeTeamSprint(id, moveTo = null) {
    return request(`/team/sprints/${encodeURIComponent(id)}/complete`, { method: 'POST', body: JSON.stringify({ move_to: moveTo }) })
  },
  async deleteTeamSprint(id) {
    return request(`/team/sprints/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async createTeamGoal(spaceId, data) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/goals`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateTeamGoal(id, changes) {
    return request(`/team/goals/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async deleteTeamGoal(id) {
    return request(`/team/goals/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async setTeamTaskPlanning(taskId, changes) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/planning`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async getTeamSummary(spaceId) {
    if (AUTH_MODE === 'mock') return { week: {}, statuses: [], priorities: [], kinds: [], load: [], activity: [] }
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/summary`)
  },
  async getTeamScorecard(days = 30) {
    if (AUTH_MODE === 'mock') return { departments: [] }
    return request(`/team/scorecard?days=${encodeURIComponent(days)}`)
  },
  async getTeamAnalytics() {
    if (AUTH_MODE === 'mock') return { week: {}, statuses: [], priorities: [], kinds: [], load: [], activity: [], departments: [] }
    return request('/team/analytics')
  },
  async getTeamOrg() {
    if (AUTH_MODE === 'mock') return { administrators: [], departments: [] }
    return request('/team/org')
  },

  async getTeamSidebar() {
    if (AUTH_MODE === 'mock') return { departments: [], can_manage: false }
    return request('/team/sidebar')
  },

  async getTeamEmployees({ q, department, discipline, role, sort, page, perPage } = {}) {
    if (AUTH_MODE === 'mock') return { employees: [], meta: { total: 0, page: 1, per_page: 50, last_page: 1 }, filters: { departments: [], disciplines: [] } }
    const params = new URLSearchParams()
    if (q) params.set('q', q)
    if (department) params.set('department', department)
    if (discipline) params.set('discipline', discipline)
    if (role) params.set('role', role)
    if (sort && sort !== 'name') params.set('sort', sort)
    if (page > 1) params.set('page', page)
    if (perPage) params.set('per_page', perPage)
    return request(`/team/employees?${params.toString()}`)
  },

  async getTeamSpaces() {
    if (AUTH_MODE === 'mock') return { spaces: [], can_manage: false, kinds: [] }
    return request('/team')
  },
  async getTeamPeople({ q, limit } = {}) {
    if (AUTH_MODE === 'mock') return { people: [] }
    const params = new URLSearchParams()
    if (q) params.set('q', q)
    if (limit) params.set('limit', limit)
    const query = params.toString()
    return request(query ? `/team/people?${query}` : '/team/people')
  },
  async createTeamSpace(space) {
    return request('/team/spaces', { method: 'POST', body: JSON.stringify(space) })
  },
  async updateTeamSpace(id, changes) {
    return request(`/team/spaces/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async getTeamGroups(spaceId) {
    if (AUTH_MODE === 'mock') return { can_manage: false, teams: [] }
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/teams`)
  },
  async createTeamGroup(spaceId, team) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/teams`, { method: 'POST', body: JSON.stringify(team) })
  },
  async updateTeamGroup(id, changes) {
    return request(`/team/teams/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async deleteTeamGroup(id) {
    return request(`/team/teams/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async checkTeamAssignment(spaceId, details) {
    if (AUTH_MODE === 'mock') return { people: [] }
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/assignment-check`, { method: 'POST', body: JSON.stringify(details) })
  },
  async getTeamRoster(id) {
    if (AUTH_MODE === 'mock') return { space: { id, name: '' }, people: [], can_see_load: false, can_see_attendance: false }
    return request(`/team/spaces/${encodeURIComponent(id)}/people`)
  },
  // With a limit the tasks come in pages, newest first: pass the `next_cursor` of one page to get the next.
  async getTeamSpace(id, { limit, cursor } = {}) {
    const params = new URLSearchParams()
    if (limit) params.set('limit', limit)
    if (cursor) params.set('cursor', cursor)
    const query = params.toString()
    return request(`/team/spaces/${encodeURIComponent(id)}${query ? `?${query}` : ''}`)
  },
  async getTeamSpaceLists(spaceId) {
    if (AUTH_MODE === 'mock') return { lists: [] }
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/lists`)
  },
  // The department lead's assistant: whether it is offered (and where), and the steps for one instruction. Changes nothing.
  async getTeamAssistantStatus() {
    if (AUTH_MODE === 'mock') return { available: false, spaces: [] }
    return request('/team/assistant')
  },
  async askTeamAssistant(spaceId, prompt) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/assistant`, { method: 'POST', body: JSON.stringify({ prompt }) })
  },
  async createTeamList(spaceId, details) {
    const body = typeof details === 'string' ? { name: details } : details
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/lists`, { method: 'POST', body: JSON.stringify(body) })
  },
  async updateTeamList(id, changes) {
    return request(`/team/lists/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async createTeamTask(listId, task) {
    return request(`/team/lists/${encodeURIComponent(listId)}/tasks`, { method: 'POST', body: JSON.stringify(task) })
  },
  async getTeamTask(id) {
    return request(`/team/tasks/${encodeURIComponent(id)}`)
  },
  async updateTeamTask(id, changes) {
    return request(`/team/tasks/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async getTeamTrash(spaceId) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/trash`)
  },
  async restoreTeamTask(id) {
    return request(`/team/trash/${encodeURIComponent(id)}/restore`, { method: 'POST' })
  },
  async moveTeamTask(id, listId) {
    return request(`/team/tasks/${encodeURIComponent(id)}/move`, { method: 'POST', body: JSON.stringify({ team_list_id: listId }) })
  },
  async deleteTeamTask(id) {
    return request(`/team/tasks/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  // Tasks across departments: view (open, due_today, overdue, in_review, blocked, unassigned, done, all), space, assignee, priority, q, led, page.
  async getTeamTasks(filters = {}) {
    const params = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '' && value !== undefined && value !== null))
    return request(`/team/tasks${params.toString() ? `?${params}` : ''}`)
  },
  /** Hands some of one person's open tasks to another. Returns { moved, skipped, hours }. */
  async shiftTeamWork({ fromUserId, toUserId, taskIds }) {
    return request('/team/shift', { method: 'POST', body: JSON.stringify({ from_user_id: fromUserId, to_user_id: toUserId, task_ids: taskIds }) })
  },
  async getTeamDashboard({ period, date } = {}) {
    if (AUTH_MODE === 'mock') return { me: null, sees_team: false, can_export: false, my_tasks: { overdue: [], today: [], week: [], later: [], none: [] }, quick_lists: [], working_now: [], progress: [], workload: [], hours: { key: 'week', from: '', to: '', total_minutes: 0, people: [], lists: [] } }
    return request(`/team/dashboard?${historyQuery({ period, date })}`)
  },
  async getTeamPerson(id, { period, date } = {}) {
    return request(`/team/people/${encodeURIComponent(id)}?${historyQuery({ period, date })}`)
  },
  teamHoursCsvUrl({ period, date } = {}) {
    return `${API_URL}/team/hours/export?${historyQuery({ period, date })}`
  },
  async startTeamTimer(taskId) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/time/start`, { method: 'POST' })
  },
  async logTeamTime(taskId, { entryDate, minutes, note }) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/time`, { method: 'POST', body: JSON.stringify({ entry_date: entryDate, minutes, note: note || null }) })
  },
  async addTeamChecklistItem(taskId, title) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/checklist`, { method: 'POST', body: JSON.stringify({ title }) })
  },
  async updateTeamChecklistItem(id, changes) {
    return request(`/team/checklist/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(changes) })
  },
  async deleteTeamChecklistItem(id) {
    return request(`/team/checklist/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async addTeamComment(taskId, body) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/comments`, { method: 'POST', body: JSON.stringify({ body }) })
  },
  async deleteTeamComment(id) {
    return request(`/team/comments/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async uploadTeamFiles(taskId, files) {
    const form = new FormData()
    files.forEach((file) => form.append('files[]', file, file.name))
    return uploadForm(`/team/tasks/${encodeURIComponent(taskId)}/files`, form)
  },
  async deleteTeamFile(id) {
    return request(`/team/files/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  teamFileUrl(id) {
    return `${API_URL}/team/files/${encodeURIComponent(id)}`
  },
  teamTasksCsvUrl(spaceId) {
    return `${API_URL}/team/spaces/${encodeURIComponent(spaceId)}/export`
  },
  async addTeamStatus(spaceId, data) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/statuses`, { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteTeamStatus(id) {
    return request(`/team/statuses/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async addTeamField(spaceId, data) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/fields`, { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteTeamField(id) {
    return request(`/team/fields/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async addTeamAutomation(spaceId, data) {
    return request(`/team/spaces/${encodeURIComponent(spaceId)}/automations`, { method: 'POST', body: JSON.stringify(data) })
  },
  async deleteTeamAutomation(id) {
    return request(`/team/automations/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async saveTeamTemplate(taskId, name) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/template`, { method: 'POST', body: JSON.stringify({ name }) })
  },
  async deleteTeamTemplate(id) {
    return request(`/team/templates/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async useTeamTemplate(listId, data) {
    return request(`/team/lists/${encodeURIComponent(listId)}/from-template`, { method: 'POST', body: JSON.stringify(data) })
  },
  async addTeamWait(taskId, otherId) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/waits`, { method: 'POST', body: JSON.stringify({ task_id: otherId }) })
  },
  async removeTeamWait(taskId, otherId) {
    return request(`/team/tasks/${encodeURIComponent(taskId)}/waits/${encodeURIComponent(otherId)}`, { method: 'DELETE' })
  },
  async getAgencyAds() {
    return request('/agency/ads')
  },
  async createAgencyAdAccount(data) {
    return request('/agency/ads/accounts', { method: 'POST', body: JSON.stringify(data) })
  },
  async setAgencyAdAccess(id, status) {
    return request(`/agency/ads/accounts/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify({ access_status: status }) })
  },
  async getStaffAds() {
    return request('/staff/ads')
  },
  async createStaffAdAccount(data) {
    return request('/staff/ads/accounts', { method: 'POST', body: JSON.stringify(data) })
  },
  async updateStaffAdAccount(id, data) {
    return request(`/staff/ads/accounts/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async saveAdReport(accountId, month, data) {
    return request(`/staff/ads/accounts/${encodeURIComponent(accountId)}/reports/${encodeURIComponent(month)}`, { method: 'PUT', body: JSON.stringify(data) })
  },
  async publishAdReport(id) {
    return request(`/staff/ads/reports/${encodeURIComponent(id)}/publish`, { method: 'POST' })
  },
  async makeAdMonthlyTasks(accountId, listId) {
    return request(`/staff/ads/accounts/${encodeURIComponent(accountId)}/monthly-tasks`, { method: 'POST', body: JSON.stringify({ list_id: listId }) })
  },
  async getTwoFactor() {
    return request('/auth/two-factor')
  },
  async startTwoFactor(password) {
    return request('/auth/two-factor', { method: 'POST', body: JSON.stringify({ password }) })
  },
  async confirmTwoFactor(code) {
    return request('/auth/two-factor/confirm', { method: 'POST', body: JSON.stringify({ code }) })
  },
  async stopTwoFactor(password, code) {
    return request('/auth/two-factor', { method: 'DELETE', body: JSON.stringify({ password, code }) })
  },
  async createTeamKind(name) {
    return request('/team/kinds', { method: 'POST', body: JSON.stringify({ name }) })
  },
  async updateTeamKind(id, name) {
    return request(`/team/kinds/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify({ name }) })
  },
  async deleteTeamKind(id) {
    return request(`/team/kinds/${encodeURIComponent(id)}`, { method: 'DELETE' })
  },
  async listStaffPeople() {
    if (AUTH_MODE === 'mock') return { people: [] }
    return request('/staff/people')
  },
  // GoHighLevel brief and ticket work orders. The brief replaces whole sections; the checklist and delivery calls
  // return the refreshed `work_order`.
  async updateProjectBrief(projectId, ghlBrief) {
    if (AUTH_MODE === 'mock') return { ghl_brief: ghlBrief }
    return request(`/agency/projects/${encodeURIComponent(projectId)}/brief`, { method: 'PATCH', body: JSON.stringify({ ghl_brief: ghlBrief }) })
  },
  async getTicketTemplates() {
    if (AUTH_MODE === 'mock') return { templates: [] }
    return request('/agency/ticket-templates')
  },
  // The tickets that need the agency today, by rules on the server (no AI).
  async getDailySummary() {
    if (AUTH_MODE === 'mock') return { total: 0, headline: 'All clear: nothing needs you right now.', sections: [] }
    return request('/agency/daily-summary')
  },
  // "Today's brief" for the owner: the day's facts by rules (free), and the AI's wording, written once a day.
  async getAgencyBrief() {
    if (AUTH_MODE === 'mock') return { brief: { date: '', headline: 'All on track today.', facts: [], ai: { available: false, brief: null, message: null } } }
    return request('/agency/brief')
  },
  async writeAgencyBrief({ refresh = false } = {}) {
    return request('/agency/brief', { method: 'POST', body: JSON.stringify({ refresh }) })
  },
  // "Write the update for my client": whether it is offered, and a draft from a project's real facts. Sends nothing.
  async getProjectUpdateStatus() {
    if (AUTH_MODE === 'mock') return { available: false }
    return request('/agency/project-update')
  },
  async writeProjectUpdate(projectId) {
    return request(`/agency/project-update/${projectId}`, { method: 'POST' })
  },
  // The owner's own switch for the AI helpers, and a plain list of what is sent when they are on.
  async getAiSettings() {
    if (AUTH_MODE === 'mock') return { available: false, enabled: false, sent: [], never: [] }
    return request('/agency/ai-settings')
  },
  async saveAiSettings(enabled) {
    return request('/agency/ai-settings', { method: 'PUT', body: JSON.stringify({ enabled }) })
  },
  // How the ticket helpers have done for the owner's agency (counts only).
  async getHelperReport() {
    if (AUTH_MODE === 'mock') return { days: 30, projects: { decided: 0, accepted: 0, rate: null }, drafts: { used: 0, unchanged: 0, changed: {} }, uses: [], has_data: false }
    return request('/agency/helper-report')
  },
  // Which open project (and so which person) suits a ticket being written. Creates nothing.
  async suggestTicketProject(data) {
    if (AUTH_MODE === 'mock') return { suggestions: [], clear: false, message: 'Suggestions need the live server.', work_type: null, priority: 'normal' }
    return request('/agency/ticket-suggestions', { method: 'POST', body: JSON.stringify(data) })
  },
  // The AI helper that drafts a ticket's text: whether it is offered here, and one draft. Neither creates a ticket.
  async getTicketDraftStatus() {
    if (AUTH_MODE === 'mock') return { available: false, test_mode: false }
    return request('/agency/ticket-draft')
  },
  // "Paste an email, get the work": ticket drafts to look at from a client's email. Creates no ticket.
  async ticketsFromEmail(email) {
    if (AUTH_MODE === 'mock') return { tickets: [], message: 'The helper needs the live server.', reused: false }
    return request('/agency/ticket-draft/email', { method: 'POST', body: JSON.stringify({ email }) })
  },
  async draftTicket(data) {
    if (AUTH_MODE === 'mock') return { draft: null, message: 'The helper needs the live server.', test_mode: false }
    return request('/agency/ticket-draft', { method: 'POST', body: JSON.stringify(data) })
  },
  async duplicateTicket(projectId, ticketId, data = {}) {
    if (AUTH_MODE === 'mock') return { ticket: { id: Date.now() } }
    return request(`/agency/projects/${encodeURIComponent(projectId)}/tickets/${encodeURIComponent(ticketId)}/duplicate`, { method: 'POST', body: JSON.stringify(data) })
  },
  // Give a ticket to another employee: moves it to that employee's project (workItemId).
  async assignTicket(ticketId, workItemId) {
    if (AUTH_MODE === 'mock') return { ticket: { id: ticketId, work_item_id: workItemId } }
    return request(`/agency/tickets/${encodeURIComponent(ticketId)}/assign`, { method: 'POST', body: JSON.stringify({ work_item_id: workItemId }) })
  },
  async updateTicketDelivery(id, data) {
    if (AUTH_MODE === 'mock') return { work_order: { delivery: data } }
    return request(`/tickets/${encodeURIComponent(id)}/delivery`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async updateTicketBlocked(id, data) {
    if (AUTH_MODE === 'mock') return { work_order: { blocked: data } }
    return request(`/tickets/${encodeURIComponent(id)}/blocked`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async toggleChecklistItem(ticketId, itemId, done) {
    if (AUTH_MODE === 'mock') return { work_order: { checklist: [] } }
    return request(`/tickets/${encodeURIComponent(ticketId)}/checklist/${encodeURIComponent(itemId)}`, { method: 'PATCH', body: JSON.stringify({ done }) })
  },
  // Cursor-paginated, newest first: { events, next_cursor }.
  async getTicketTimeline(id, { cursor } = {}) {
    if (AUTH_MODE === 'mock') return { events: [], next_cursor: null }
    const query = cursor ? `?cursor=${encodeURIComponent(cursor)}` : ''
    return request(`/tickets/${encodeURIComponent(id)}/timeline${query}`)
  },
  // Runs a workflow action (see ticket.allowed_actions). `comment` is required by some actions.
  async transitionTicket(id, action, comment) {
    if (AUTH_MODE === 'mock') return { ticket: { id, action } }
    return request(`/tickets/${encodeURIComponent(id)}/transitions`, {
      method: 'POST',
      body: JSON.stringify({ action, ...(comment ? { comment } : {}) }),
    })
  },
  // Review package, the thread of packages and reviews, and a review decision (stage internal = our team, agency = the client).
  async getTicketSubmissions(id) {
    if (AUTH_MODE === 'mock') return { submissions: [] }
    return request(`/tickets/${encodeURIComponent(id)}/submissions`)
  },
  async submitTicketForReview(id, data) {
    if (AUTH_MODE === 'mock') return { submission: { id, version: 1 } }
    return request(`/tickets/${encodeURIComponent(id)}/submissions`, { method: 'POST', body: JSON.stringify(data) })
  },
  async reviewTicket(id, data) {
    if (AUTH_MODE === 'mock') return { review: { id } }
    return request(`/tickets/${encodeURIComponent(id)}/reviews`, { method: 'POST', body: JSON.stringify(data) })
  },
  // Agency: tickets waiting on the client, longest-waiting first ({ tickets, total }).
  async getAgencyAttention() {
    if (AUTH_MODE === 'mock') return { tickets: [], total: 0 }
    return request('/agency/attention')
  },
  // Filters are applied by the server: status, agencyId, employeeId, waitingOn (client|employee|team), search (key or title).
  async listAdminTickets({ page = 1, perPage = 25, ...filters } = {}) {
    if (AUTH_MODE === 'mock') return { tickets: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 } }
    const query = adminTicketQuery(filters)
    query.set('page', String(page))
    query.set('per_page', String(perPage))
    return request(`/admin/tickets?${query.toString()}`)
  },
  // Headline counts, priority mix and per-person load for the admin ticket screen (same filters as the list).
  async getAdminTicketSummary(filters = {}, { signal } = {}) {
    if (AUTH_MODE === 'mock') {
      return { as_of: new Date().toISOString(), totals: { all: 0, open: 0, overdue: 0, due_this_week: 0, blocked: 0, waiting_on_client: 0, in_progress: 0, unassigned: 0, done_this_week: 0 }, by_status: [], by_priority: [], by_assignee: [] }
    }
    return request(`/admin/tickets/summary?${adminTicketQuery(filters).toString()}`, { signal })
  },
  // Everyone with open tickets in view, busiest first, 20 a page, searchable by name (copes with any team size).
  async listAdminTicketAssignees(filters = {}, { name = '', page = 1 } = {}) {
    if (AUTH_MODE === 'mock') return { people: [], pagination: { current_page: 1, last_page: 1, total: 0 } }
    const query = adminTicketQuery(filters)
    if (name) query.set('name', name)
    query.set('people_page', String(page))
    return request(`/admin/tickets/assignees?${query.toString()}`)
  },
  // A CSV of the tickets in view; opened as a normal link so the browser downloads it with the session cookie.
  adminTicketReportUrl(filters = {}) {
    return `${API_URL}/admin/tickets/export?${adminTicketQuery(filters).toString()}`
  },
  async listAdminAssignments({ page = 1, perPage = 25 } = {}) {
    if (AUTH_MODE === 'mock') return { assignments: [], pagination: { current_page: 1, last_page: 1, per_page: perPage, total: 0 } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    return request(`/admin/assignments?${query.toString()}`)
  },
  async listAdminProjects({ page = 1, search = '', perPage = 25, status } = {}) {
    if (AUTH_MODE === 'mock') return { projects: [], pagination: { current_page: 1, last_page: 1, per_page: 25, total: 0 } }
    const query = new URLSearchParams({ page: String(page), per_page: String(perPage) })
    if (search) query.set('search', search)
    if (status) query.set('status', status)
    return request(`/admin/projects?${query.toString()}`)
  },
  // An administrator changes one ticket's hours (with a reason), or moves hours between two tickets of a project.
  async adminSetTicketHours(ticketId, data) {
    if (AUTH_MODE === 'mock') return { changed: true }
    return request(`/admin/tickets/${encodeURIComponent(ticketId)}/hours`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async adminMoveTicketHours(projectId, data) {
    if (AUTH_MODE === 'mock') return { changed: true }
    return request(`/admin/projects/${encodeURIComponent(projectId)}/hours/move`, { method: 'POST', body: JSON.stringify(data) })
  },
  // Employee feedback: the agency owner writes, the employee reads and replies once, admins read and remove.
  async getFeedbackForm() {
    if (AUTH_MODE === 'mock') return { categories: [], would_again: [], highlights: [], concerns: [], edit_days: 7 }
    return request('/agency/feedback/form')
  },
  async getFeedbackSummaries() {
    if (AUTH_MODE === 'mock') return { summaries: {} }
    return request('/agency/feedback/summary')
  },
  async getAdminFeedbackSummaries() {
    if (AUTH_MODE === 'mock') return { summaries: {} }
    return request('/admin/feedback/summary')
  },
  async getEmployeeFeedback(employeeId) {
    if (AUTH_MODE === 'mock') return { summary: { count: 0 }, feedback: [], projects: [], can_write: false }
    return request(`/agency/employees/${encodeURIComponent(employeeId)}/feedback`)
  },
  async createFeedback(employeeId, data) {
    if (AUTH_MODE === 'mock') return { feedback: { id: 0, ...data } }
    return request(`/agency/employees/${encodeURIComponent(employeeId)}/feedback`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateFeedback(id, data) {
    if (AUTH_MODE === 'mock') return { feedback: { id, ...data } }
    return request(`/agency/feedback/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async getMyFeedback() {
    if (AUTH_MODE === 'mock') return { summary: { count: 0 }, feedback: [] }
    return request('/my/feedback')
  },
  async replyToFeedback(id, body) {
    if (AUTH_MODE === 'mock') return { feedback: { id } }
    return request(`/my/feedback/${encodeURIComponent(id)}/reply`, { method: 'POST', body: JSON.stringify({ body }) })
  },
  async getAdminEmployeeFeedback(employeeId) {
    if (AUTH_MODE === 'mock') return { summary: { count: 0 }, per_agency: [], feedback: [] }
    return request(`/admin/employees/${encodeURIComponent(employeeId)}/feedback`)
  },
  async getCompanyFeedbackForm() {
    return request('/admin/company-feedback/form')
  },
  async createCompanyFeedback(employeeId, data) {
    return request(`/admin/employees/${encodeURIComponent(employeeId)}/feedback`, { method: 'POST', body: JSON.stringify(data) })
  },
  async updateCompanyFeedback(id, data) {
    return request(`/admin/company-feedback/${encodeURIComponent(id)}`, { method: 'PATCH', body: JSON.stringify(data) })
  },
  async removeFeedback(id, reason) {
    if (AUTH_MODE === 'mock') return { feedback: { id } }
    return request(`/admin/feedback/${encodeURIComponent(id)}`, { method: 'DELETE', body: JSON.stringify({ reason }) })
  },
  async getAdminProject(id) {
    if (AUTH_MODE === 'mock') return { project: null, tickets: [] }
    return request(`/admin/projects/${encodeURIComponent(id)}`)
  },
  // The assigned employee starts or finishes their own project; tickets are optional.
  async startMyProject(id) {
    if (AUTH_MODE === 'mock') return { project: { id, status: 'in_progress' } }
    return request(`/work-items/${encodeURIComponent(id)}/start`, { method: 'POST' })
  },
  async finishMyProject(id) {
    if (AUTH_MODE === 'mock') return { project: { id, status: 'completed' } }
    return request(`/work-items/${encodeURIComponent(id)}/finish`, { method: 'POST' })
  },
  async listMyWork() {
    if (AUTH_MODE === 'mock') return { projects: [], capacity: DEFAULT_CAPACITY }
    return request('/work-items/mine')
  },
  // In-app assistant: the signed-in role's preset questions ({ categories }) and their answers from live data.
  // The away desk (rules only, no AI): a client's own conversation, or the owner's inbox, settings and replies.
  async getDesk() {
    if (AUTH_MODE === 'mock') return { enabled: false, away: false, team: 'Your agency', retention_days: 90, starters: [], messages: [] }
    return request('/agency/desk')
  },
  async sendDeskMessage(message) {
    return request('/agency/desk/messages', { method: 'POST', body: JSON.stringify({ message }) })
  },
  async getDeskInbox() {
    if (AUTH_MODE === 'mock') return { settings: { enabled: false, away_now: false, email_urgent: false, work_days: [1, 2, 3, 4, 5], work_start: '09:00', work_end: '18:00', timezone: 'UTC', saved: false, away: false }, report: { waiting: 0, urgent: 0, messages_24h: 0, answered_24h: 0 }, threads: [] }
    return request('/agency/desk/inbox')
  },
  async getDeskThread(id) {
    return request(`/agency/desk/threads/${id}`)
  },
  async replyDeskThread(id, message) {
    return request(`/agency/desk/threads/${id}/reply`, { method: 'POST', body: JSON.stringify({ message }) })
  },
  // Employee performance reviews (administrators only; off unless switched on on the server).
  async listPerformance(period) {
    return request(`/admin/performance?period=${encodeURIComponent(period)}`)
  },
  async getPerformance(id, period) {
    return request(`/admin/performance/${id}?period=${encodeURIComponent(period)}`)
  },
  async draftPerformanceReview(id, period) {
    return request(`/admin/performance/${id}/draft?period=${encodeURIComponent(period)}`, { method: 'POST' })
  },
  async savePerformanceReview(id, period, body) {
    return request(`/admin/performance/${id}/review?period=${encodeURIComponent(period)}`, { method: 'PUT', body: JSON.stringify(body) })
  },
  async publishPerformanceReview(id, period, rating) {
    return request(`/admin/performance/${id}/publish?period=${encodeURIComponent(period)}`, { method: 'POST', body: JSON.stringify({ rating }) })
  },
  async decideBonus(id, period, decision, note = null) {
    return request(`/admin/performance/${id}/bonus-decision?period=${encodeURIComponent(period)}`, { method: 'POST', body: JSON.stringify({ decision, note }) })
  },
  // How many AI uses a day an agency's plan includes; null means the general limit (administrators only).
  async setAgencyStaffAlias(agencyId, alias) {
    return request(`/admin/agencies/${agencyId}/staff-alias`, { method: 'PATCH', body: JSON.stringify({ alias }) })
  },

  async setAgencyAiLimit(agencyId, limit) {
    return request(`/admin/agencies/${agencyId}/ai-limit`, { method: 'PATCH', body: JSON.stringify({ limit }) })
  },
  // The assistant's typed messages and their ratings (administrators only).
  async getAssistantTurns(filter = 'all') {
    return request(`/admin/assistant-turns?filter=${encodeURIComponent(filter)}`)
  },
  // Agencies that need a look, with the reasons (administrators only).
  async getAgencyHealth() {
    return request('/admin/agency-health')
  },
  // The on-call rota of our own team (administrators only).
  async getOnCall() {
    return request('/admin/on-call')
  },
  async addOnCallShift(body) {
    return request('/admin/on-call/shifts', { method: 'POST', body: JSON.stringify(body) })
  },
  async removeOnCallShift(id) {
    return request(`/admin/on-call/shifts/${id}`, { method: 'DELETE' })
  },
  // "Ask support about this": what the support form would start with, then the owner's checked version sent as a ticket.
  async getDeskSupportDraft(id) {
    return request(`/agency/desk/threads/${id}/support-draft`)
  },
  async askSupportAboutDeskThread(id, body) {
    return request(`/agency/desk/threads/${id}/ask-support`, { method: 'POST', body: JSON.stringify(body) })
  },
  // A draft reply for the owner to read and change: one AI use per press, and nothing is sent to the client.
  async suggestDeskReply(id) {
    return request(`/agency/desk/threads/${id}/suggest-reply`, { method: 'POST' })
  },
  async finishDeskThread(id) {
    return request(`/agency/desk/threads/${id}/done`, { method: 'POST' })
  },
  async saveDeskSettings(settings) {
    return request('/agency/desk/settings', { method: 'PUT', body: JSON.stringify(settings) })
  },
  async getAssistantQuestions() {
    if (AUTH_MODE === 'mock') return { categories: [] }
    return request('/assistant/questions')
  },
  async askAssistant(questionKey, params = {}) {
    if (AUTH_MODE === 'mock') return { question_key: questionKey, title: '', generated_at: new Date().toISOString(), blocks: [], empty_message: 'The assistant needs the API.' }
    return request('/assistant/ask', { method: 'POST', body: JSON.stringify({ question_key: questionKey, params }) })
  },
  async sendAssistantMessage(message) {
    if (AUTH_MODE === 'mock') return { understood: true, answer: null, reply: 'The assistant needs the API.', suggestions: [] }
    return request('/assistant/chat', { method: 'POST', body: JSON.stringify({ message }) })
  },
  async rateAssistantTurn(turn, rating) {
    if (AUTH_MODE === 'mock') return { rating: rating === 'none' ? null : rating }
    return request(`/assistant/turns/${turn}/feedback`, { method: 'POST', body: JSON.stringify({ rating }) })
  },
  async getAssistantAiStatus() {
    if (AUTH_MODE === 'mock') return { available: false, test_mode: false, usage: null }
    return request('/assistant/chat/ai')
  },
  // The AI conversation, only where the server says it is on: one AI use for a message the rules cannot answer exactly.
  async talkToAssistant(body) {
    if (AUTH_MODE === 'mock') return { understood: true, answer: null, answers: [], reply: 'The assistant needs the API.', suggestions: [], flow: null, notice: null }
    return request('/assistant/talk', { method: 'POST', body: JSON.stringify(body) })
  },
  // One AI use: call it only when the person presses the button.
  async askAssistantAi(message) {
    if (AUTH_MODE === 'mock') return { understood: false, answer: null, reply: 'The assistant needs the API.', suggestions: [] }
    return request('/assistant/chat/ai', { method: 'POST', body: JSON.stringify({ message }) })
  },
  // Reports: computed in SQL, scoped by authenticated user.
  async getReport(scope, type, params = {}) {
    if (AUTH_MODE === 'mock') {
      return {
        type,
        range: { from: params.from ?? '', to: params.to ?? '', days: 30 },
        rows: [],
        pagination: { current_page: 1, last_page: 1, total: 0 },
        summary: {},
        totals: null,
      }
    }
    const cleanParams = Object.fromEntries(
      Object.entries(params).filter(([, v]) => v !== undefined && v !== null && v !== '')
    )
    const query = new URLSearchParams(cleanParams).toString()
    return request(`/${scope}/reports/${encodeURIComponent(type)}${query ? `?${query}` : ''}`)
  },
  // What a report means: numbers against the period before, forecasts and facts (free), plus "Summarize with AI".
  // Only the date range and the person filters matter here, so paging and sorting are left out (same answer, same cache).
  async getReportInsights(type, params = {}) {
    if (AUTH_MODE === 'mock') return { insights: { tab: type, comparison: [], forecasts: { hours: null, projects: [], next_week: { people: [] } }, facts: [], ai: { available: false, summary: null } } }
    return request(`/agency/reports/${encodeURIComponent(type)}/insights${insightQuery(params)}`)
  },
  async summarizeReport(type, params = {}) {
    return request(`/agency/reports/${encodeURIComponent(type)}/insights/summary${insightQuery(params)}`, { method: 'POST' })
  },
  // The monthly client report: the owner for any client (AI summary, share links), a client for themselves.
  async getClientReportOptions() {
    return request('/agency/client-reports')
  },
  async getClientReport(clientId, month) {
    return request(`/agency/client-reports/${Number(clientId)}?month=${encodeURIComponent(month)}`)
  },
  async summarizeClientReport(clientId, month) {
    return request(`/agency/client-reports/${Number(clientId)}/summary?month=${encodeURIComponent(month)}`, { method: 'POST' })
  },
  async shareClientReport(clientId, month) {
    return request(`/agency/client-reports/${Number(clientId)}/shares?month=${encodeURIComponent(month)}`, { method: 'POST' })
  },
  async revokeClientReportShare(shareId) {
    return request(`/agency/client-reports/shares/${Number(shareId)}/revoke`, { method: 'POST' })
  },
  // One project's status report (owner and clients); AI summary and share links are the owner's.
  async getProjectReport(projectId) {
    return request(`/agency/projects/${Number(projectId)}/report`)
  },
  async summarizeProjectReport(projectId) {
    return request(`/agency/projects/${Number(projectId)}/report/summary`, { method: 'POST' })
  },
  async shareProjectReport(projectId) {
    return request(`/agency/projects/${Number(projectId)}/report/shares`, { method: 'POST' })
  },
  // A shared link: no sign-in needed.
  async getSharedClientReport(token) {
    return request(`/public/client-reports/${encodeURIComponent(token)}`)
  },
  async downloadReport(scope, type, params = {}) {
    const cleanParams = Object.fromEntries(
      Object.entries({ ...params, format: 'csv' }).filter(([, v]) => v !== undefined && v !== null && v !== '')
    )
    const query = new URLSearchParams(cleanParams).toString()
    return this.downloadFile(`/${scope}/reports/${encodeURIComponent(type)}${query ? `?${query}` : ''}`, `report-${type}.csv`)
  },
  // The owner's or a client's project list, with the same filters as the screen: a CSV, or the rows for the printable report.
  async downloadAgencyProjects(filters = {}) {
    const query = agencyProjectQuery(filters)
    query.set('format', 'csv')
    return this.downloadFile(`/agency/projects/export?${query.toString()}`, 'projects.csv')
  },
  // One click on a project's "Next action" (owner only); returns { applied, at, to, note, channels }.
  // `note` is what the owner read and approved; it is sent exactly as written.
  async applyProjectAction(projectId, action, note) {
    if (AUTH_MODE === 'mock') return { applied: true, at: new Date().toISOString(), to: 'the employee', note: note ?? '', channels: ['database'] }
    return request(`/agency/projects/${Number(projectId)}/actions`, { method: 'POST', body: JSON.stringify({ action, ...(note ? { note } : {}) }) })
  },
  // The same one click on a ticket's "Next action" (owner only); returns { applied, at, to, note, channels }.
  async applyTicketAction(ticketId, action, note) {
    if (AUTH_MODE === 'mock') return { applied: true, at: new Date().toISOString(), to: 'the employee', note: note ?? '', channels: ['database'] }
    return request(`/agency/tickets/${Number(ticketId)}/actions`, { method: 'POST', body: JSON.stringify({ action, ...(note ? { note } : {}) }) })
  },
  // The note for a ticket, to read and change before sending: AI's if the owner chose AI wording, else the plain one.
  async draftTicketNote(ticketId) {
    if (AUTH_MODE === 'mock') return { note: '', ai: false }
    return request(`/agency/tickets/${Number(ticketId)}/actions/draft`, { method: 'POST' })
  },
  // AI's draft of the note if the owner chose AI wording, else the plain one; nothing is sent.
  async draftProjectNote(projectId) {
    if (AUTH_MODE === 'mock') return { note: '', ai: false }
    return request(`/agency/projects/${Number(projectId)}/actions/draft`, { method: 'POST' })
  },
  // What needs the owner's decision, plus the latest applied actions (owner only).
  // scope is 'projects' (default) or 'tickets': which of the two the decisions list is about. The activity covers both.
  async getProjectActionFeed(scope = 'projects') {
    if (AUTH_MODE === 'mock') return { decisions: [], activity: [] }
    return request(`/agency/projects/actions/feed?scope=${scope}`)
  },
  async getProjectAutomation() {
    if (AUTH_MODE === 'mock') return { ask_update: 'ask', ai_notes: false, ai_available: false, max_per_run: 10 }
    return request('/agency/projects/automation')
  },
  async updateProjectAutomation(changes) {
    if (AUTH_MODE === 'mock') return changes
    return request('/agency/projects/automation', { method: 'PUT', body: JSON.stringify(changes) })
  },
  async undoProjectAction(id) {
    if (AUTH_MODE === 'mock') return { undone: true }
    return request(`/agency/projects/actions/${Number(id)}/undo`, { method: 'POST' })
  },
  async getAgencyProjectsReport(filters = {}) {
    const query = agencyProjectQuery(filters)
    query.set('format', 'json')
    return request(`/agency/projects/export?${query.toString()}`)
  },
  // Fetches a file with the session cookie and saves it under the server's file name.
  async downloadFile(path, fallbackName = 'download.csv') {
    if (AUTH_MODE === 'mock') {
      saveBlob(new Blob(['Metric,Value\nMock,1'], { type: 'text/csv;charset=utf-8;' }), fallbackName)
      return
    }

    const response = await fetch(`${API_URL}${path}`, {
      credentials: 'include',
      headers: {
        Accept: 'text/csv, application/json',
      },
    })

    if (!response.ok) {
      if (response.status === 401) notifyUnauthorized(path)
      let message = 'Failed to download the file.'
      try {
        const json = await response.json()
        if (json?.message) message = json.message
      } catch {
        // non-json error
      }
      throw new ApiError(message, { status: response.status })
    }

    let filename = fallbackName
    const disposition = response.headers.get('content-disposition')
    if (disposition && disposition.includes('filename=')) {
      const match = disposition.match(/filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/)
      if (match?.[1]) {
        filename = match[1].replace(/['"]/g, '').trim()
      }
    }
    saveBlob(await response.blob(), filename)
  },
}

function saveBlob(blob, filename) {
  const url = window.URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.URL.revokeObjectURL(url)
}

// The Projects screen's filters as API parameters (list, download and printable report share them).
function agencyProjectQuery({ status, assignmentId, search, mine, clientId, employeeId, deadline, dueFrom, dueTo, createdFrom, createdTo, health, sort } = {}) {
  const query = new URLSearchParams()
  if (status) query.set('status', status)
  if (assignmentId) query.set('assignment_id', String(assignmentId))
  if (search) query.set('search', search)
  if (mine) query.set('mine', '1')
  if (clientId) query.set('client_id', String(clientId))
  if (employeeId) query.set('employee_id', String(employeeId))
  if (deadline) query.set('deadline', deadline)
  if (dueFrom) query.set('due_from', dueFrom)
  if (dueTo) query.set('due_to', dueTo)
  if (createdFrom) query.set('created_from', createdFrom)
  if (createdTo) query.set('created_to', createdTo)
  if (health) query.set('health', health)
  if (sort && sort !== 'newest') query.set('sort', sort)
  return query
}
export { isKnownRole }

  
