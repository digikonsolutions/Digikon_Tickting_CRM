// The browser side of phone confirmation (passkeys). The server sends text where the browser wants bytes, and the
// other way round. The fingerprint, face or PIN stays on the phone: only a public key or a signature comes back.
import { authService } from '../../auth/authService'

const toBytes = (text) => {
  const base64 = text.replace(/-/g, '+').replace(/_/g, '/')
  return Uint8Array.from(atob(base64 + '='.repeat((4 - (base64.length % 4)) % 4)), (c) => c.charCodeAt(0))
}
const toText = (buffer) => btoa(String.fromCharCode(...new Uint8Array(buffer))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
const descriptors = (list) => (list ?? []).map((item) => ({ ...item, id: toBytes(item.id) }))

export const phoneCheckSupported = () => typeof window !== 'undefined' && Boolean(window.PublicKeyCredential && navigator.credentials)

const answer = (credential, response) => ({
  id: credential.id,
  rawId: toText(credential.rawId),
  type: credential.type,
  authenticatorAttachment: credential.authenticatorAttachment ?? undefined,
  clientExtensionResults: credential.getClientExtensionResults?.() ?? {},
  response,
})

/** Creates this phone's key for the account (the phone asks for its unlock). */
export async function createPhoneKey(options) {
  const credential = await navigator.credentials.create({
    publicKey: { ...options, challenge: toBytes(options.challenge), user: { ...options.user, id: toBytes(options.user.id) }, excludeCredentials: descriptors(options.excludeCredentials) },
  })
  return answer(credential, {
    clientDataJSON: toText(credential.response.clientDataJSON),
    attestationObject: toText(credential.response.attestationObject),
    transports: credential.response.getTransports?.() ?? [],
  })
}

/** Signs the server's one-time challenge with the phone's key (the phone asks for its unlock). */
export async function signWithPhone(options) {
  const credential = await navigator.credentials.get({
    publicKey: { ...options, challenge: toBytes(options.challenge), allowCredentials: descriptors(options.allowCredentials) },
  })
  const { response } = credential
  return answer(credential, {
    clientDataJSON: toText(response.clientDataJSON),
    authenticatorData: toText(response.authenticatorData),
    signature: toText(response.signature),
    userHandle: response.userHandle ? toText(response.userHandle) : null,
  })
}

/**
 * The work-computer step before a punch or a work session: `{ proof }`, `{}` when not needed, or `{ failed, mode }`.
 * The computer's own unlock (Windows Hello, Touch ID or its PIN) confirms it.
 */
export async function confirmWithComputer(action) {
  let step
  try {
    step = await authService.getComputerChallenge(ACTION[action] ?? action)
  } catch {
    return {}
  }
  if (!step?.needed) return {}
  if (!phoneCheckSupported()) return { failed: 'This browser cannot check your work computer.', mode: step.mode }
  try {
    return { proof: { challenge_id: step.challenge_id, credential: await signWithPhone(step.options) } }
  } catch {
    return { failed: 'The work computer check was not completed. Use the unlock of your registered computer.', mode: step.mode }
  }
}

const ACTION = { 'check-in': 'check_in', 'check-out': 'check_out', 'break/start': 'break_start', 'break/end': 'break_end' }

/**
 * The phone step before a punch. Returns `{ proof }` to send with it, `{}` when none is needed, or `{ failed, mode }`
 * when it was needed and did not happen.
 */
export async function confirmWithPhone(action) {
  let step
  try {
    step = await authService.getPunchChallenge(ACTION[action])
  } catch {
    return {} // the punch itself will report what is wrong (no connection, signed out)
  }
  if (!step?.needed) return {}
  if (!phoneCheckSupported()) return { failed: 'This browser cannot check your phone.', mode: step.mode }
  try {
    return { proof: { challenge_id: step.challenge_id, credential: await signWithPhone(step.options) } }
  } catch {
    return { failed: 'The phone check was not completed.', mode: step.mode }
  }
}
