import { Link } from 'react-router-dom'
import digikonLogo from '../../../assets/digikon-logo.png'
import { portalPath } from '../../../auth/portal'
import { usePortal } from '../PortalContext'

const YEAR = new Date().getFullYear()

const LOCK_ICON = (
  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2" /><path d="M7 11V7a5 5 0 0 1 10 0v4" /></svg>
)

const CHECK_ICON = (
  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5" /></svg>
)

// An agency's own sign-in page: its name or logo, a headline from its tagline, its colour and a help line. No platform
// name and no product preview.
function AgencyAuthLayout({ portal, eyebrow, title, description, children, footer }) {
  const { brand, slug } = portal
  const mark = brand.logo_url
    ? <img className="portal-logo" src={brand.logo_url} alt={brand.display_name} />
    : <><span className="brand-mark" aria-hidden="true">{brand.display_name.charAt(0).toUpperCase()}</span><span className="brand-name">{brand.display_name}</span></>
  const headline = brand.tagline || `Welcome to ${brand.display_name}`
  const help = brand.support_email && <p className="portal-help">Need help? <a href={`mailto:${brand.support_email}`}>{brand.support_email}</a></p>
  return (
    <main className="auth-page is-agency">
      <div className="auth-shell" aria-label={`${brand.display_name} account access`}>
        <aside className="auth-showcase is-agency">
          <Link className={`brand${brand.logo_url ? ' has-logo' : ''}`} to={portalPath(slug)}>{mark}</Link>
          <div className="showcase-content">
            <h2 className="showcase-title">{headline}</h2>
            <p className="showcase-subtitle">Sign in to see your projects, tickets and team.</p>
          </div>
          <p className="portal-secure">
            {LOCK_ICON}
            Your workspace is private and protected
          </p>
        </aside>
        <div className="auth-main">
          <section className="auth-card">
            <Link className="brand brand-mobile" to={portalPath(slug)}>{mark}</Link>
            <div className="auth-heading">
              {eyebrow && <span className="auth-eyebrow"><span className="auth-status-dot" aria-hidden="true" />{eyebrow}</span>}
              <h1>{title}</h1>
              {description && <p>{description}</p>}
              {brand.tagline && <p className="portal-tagline">{brand.tagline}</p>}
            </div>
            {children}
            {footer && <p className="auth-footer">{footer}</p>}
            <div className="auth-form-footer">
              {help}
              <p className="auth-copyright">&copy; {YEAR} {brand.display_name}</p>
            </div>
          </section>
        </div>
      </div>
    </main>
  )
}

// The default (no agency) sign-in: Digikon Solutions.
export function AuthLayout({ eyebrow, title, description, children, footer }) {
  const portal = usePortal()
  if (portal) return <AgencyAuthLayout portal={portal} eyebrow={eyebrow} title={title} description={description} footer={footer}>{children}</AgencyAuthLayout>

  return (
    <main className="auth-page is-digikon">
      <div className="auth-shell" aria-label="Digikon Solutions account access">
        <aside className="auth-showcase is-digikon">
          <Link className="brand dk-logo-chip" to="/login" aria-label="Digikon Solutions, sign in">
            <img src={digikonLogo} alt="Digikon Solutions" width="346" height="96" />
          </Link>

          <div className="showcase-content">
            <h2 className="showcase-title">Intelligent systems. <span>Real revenue.</span></h2>
            <p className="showcase-subtitle">
              Your projects, requests and team in one calm workspace, so work keeps moving.
            </p>
            <ul className="dk-points">
              <li>{CHECK_ICON}Every request tracked from brief to delivery</li>
              <li>{CHECK_ICON}Clear hours and capacity at a glance</li>
              <li>{CHECK_ICON}One secure place for your whole team</li>
            </ul>
          </div>

          <p className="showcase-caption">Digikon Solutions</p>
        </aside>

        <div className="auth-main">
          <section className="auth-card">
            <Link className="brand brand-mobile dk-logo-mobile" to="/login" aria-label="Digikon Solutions, sign in">
              <img src={digikonLogo} alt="Digikon Solutions" width="346" height="96" />
            </Link>

            <div className="auth-heading">
              {eyebrow && (
                <span className="auth-eyebrow">
                  <span className="auth-status-dot" aria-hidden="true" />
                  {eyebrow}
                </span>
              )}
              <h1>{title}</h1>
              {description && <p>{description}</p>}
            </div>

            {children}

            {footer && <p className="auth-footer">{footer}</p>}

            <div className="auth-form-footer">
              <p className="auth-privacy">
                {LOCK_ICON}
                Your workspace is private and protected
              </p>
              <p className="auth-copyright">&copy; {YEAR} Digikon Solutions</p>
            </div>
          </section>
        </div>
      </div>
    </main>
  )
}
