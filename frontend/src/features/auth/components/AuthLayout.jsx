import { Link } from 'react-router-dom'
import digikonLogo from '../../../assets/digikon-logo.png'
import { portalPath } from '../../../auth/portal'
import { usePortal } from '../PortalContext'
import '../auth.css'

const YEAR = new Date().getFullYear()

// One centred card: the brand at the top, then the heading, the form and a small footer. Used by sign-in, forgot and
// reset password. An agency's portal (/a/:slug/...) shows that agency's logo or name and colour; every other page is
// Digikon Solutions. There is no platform name on an agency's page.
export function AuthLayout({ title, description, children, footer }) {
  const portal = usePortal()

  if (portal) {
    const { brand, slug } = portal
    return (
      <main className="auth-page is-agency">
        <section className="auth-card" aria-label={`${brand.display_name} account access`}>
          <Link className="auth-brand" to={portalPath(slug)}>
            {brand.logo_url
              ? <img src={brand.logo_url} alt={brand.display_name} />
              : <><span className="auth-brand-mark" aria-hidden="true">{brand.display_name.charAt(0).toUpperCase()}</span><span>{brand.display_name}</span></>}
          </Link>
          <div className="auth-heading">
            <h1>{title}</h1>
            {description && <p>{description}</p>}
            {brand.tagline && <p className="portal-tagline">{brand.tagline}</p>}
          </div>
          {children}
          {footer && <p className="auth-footer">{footer}</p>}
          <div className="auth-form-footer">
            {brand.support_email && <p className="portal-help">Need help? <a href={`mailto:${brand.support_email}`}>{brand.support_email}</a></p>}
            <p className="auth-copyright">&copy; {YEAR} {brand.display_name}</p>
          </div>
        </section>
      </main>
    )
  }

  return (
    <main className="auth-page is-digikon">
      <section className="auth-card" aria-label="Digikon Solutions account access">
        <Link className="auth-brand" to="/login" aria-label="Digikon Solutions, sign in">
          <img src={digikonLogo} alt="Digikon Solutions" width="346" height="96" />
        </Link>
        <div className="auth-heading">
          <h1>{title}</h1>
          {description && <p>{description}</p>}
        </div>
        {children}
        {footer && <p className="auth-footer">{footer}</p>}
        <div className="auth-form-footer">
          <p className="auth-copyright">&copy; {YEAR} Digikon Solutions</p>
        </div>
      </section>
    </main>
  )
}
