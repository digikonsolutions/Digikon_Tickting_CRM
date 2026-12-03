// Where the API address comes from. A managed install (company policy) sets it for every employee; otherwise the
// production build carries it. Neither can be changed by the person. Only a development copy uses what was typed in
// Settings.
import { BUILT_API_BASE } from './defaults.js'

export function effectiveApiBase(local, managed, built = BUILT_API_BASE) {
  return (managed?.apiBase && String(managed.apiBase).trim()) || built || local?.apiBase || ''
}

export async function readManaged(storage = globalThis.chrome?.storage) {
  try {
    return (await storage?.managed?.get('apiBase')) ?? {}
  } catch {
    return {}
  }
}