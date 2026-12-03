import { useEffect, useState } from 'react'
import { Link, useLocation, useNavigate } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { postLoginPath } from '../../../auth/roles'
import { AuthLayout } from '../components/AuthLayout'
import { portalPath } from '../../../auth/portal'
import { usePortal } from '../PortalContext'
import { Alert, Button, Input } from '../../../components/ui'

export function LoginPage() {
  const { signIn } = useAuth()
  const navigate = useNavigate()
  const location = useLocation()
  const [error, setError] = useState(null)
  const [isSubmitting, setIsSubmitting] = useState(false)
  // Asked for only when the server says the account has a second step.
  const [needsCode, setNeedsCode] = useState(false)
  const notice = location.state?.message
  const portal = usePortal()

  useEffect(() => {
    if (typeof window !== 'undefined' && window.matchMedia('(min-width: 900px)').matches) {
      document.getElementById('email')?.focus()
    }
  }, [])

  async function submit(event) {
    event.preventDefault()
    setError(null)
    setIsSubmitting(true)
    const data = new FormData(event.currentTarget)

    try {
      const user = await signIn({
        email: String(data.get('email')).trim(),
        password: data.get('password'),
        agencySlug: portal?.slug,
        ...(needsCode ? { code: String(data.get('code') ?? '').trim() } : {}),
      })
      navigate(postLoginPath(user, location.state?.from), { replace: true })
    } catch (reason) {
      if (reason.payload?.two_factor_required) setNeedsCode(true)
      setError(reason)
    } finally {
      setIsSubmitting(false)
    }
  }

  return (
    <AuthLayout
      title={portal ? `Sign in to ${portal.brand.display_name}` : 'Sign in to your workspace'}
      description={portal ? 'Use the email and password for your account.' : 'Use your Digikon Solutions account to continue.'}
    >
      <form onSubmit={submit}>
        <Input
          id="email"
          label="Work email"
          name="email"
          type="email"
          placeholder="you@company.com"
          autoComplete="email"
          maxLength="254"
          required
          disabled={isSubmitting}
        />
        <Input
          id="password"
          label="Password"
          name="password"
          type="password"
          placeholder="Enter your password"
          autoComplete="current-password"
          maxLength="128"
          required
          disabled={isSubmitting}
        />
        {needsCode && (
          <Input id="code" label="Code from your authenticator app" name="code" autoComplete="one-time-code" inputMode="text" maxLength="20" required autoFocus disabled={isSubmitting} helperText="A recovery code works too." />
        )}
        <div className="auth-form-meta">
          <Link className="inline-link" to={portalPath(portal?.slug, '/forgot-password')}>Forgot password?</Link>
        </div>
        <div className="auth-alert-area" aria-live="polite">
          {notice && <Alert variant="success">{notice}</Alert>}
          {error && <Alert variant="error">{error.message || 'The provided credentials are incorrect.'}</Alert>}
        </div>
        <Button type="submit" size="lg" loading={isSubmitting} loadingText="Signing in…">
          Sign in
        </Button>
      </form>
    </AuthLayout>
  )
}
