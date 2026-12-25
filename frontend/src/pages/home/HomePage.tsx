// src/pages/home/HomePage.tsx — public home page served at "/" (signed-in users go straight to their dashboard).
// The words are in site/content.ts, the look is in home.css, the app screens are in site/screens.tsx.
// The previous home page is kept in backup/ (HomePageClassic.tsx + home-classic.css): import it in App.tsx to bring it back.
import { useEffect, useState } from 'react'
import { Link, Navigate } from 'react-router-dom'
import { useAppSelector } from '@/store'
import { FAQS, type Team } from './site/content'
import Film from './site/Film'
import Hero from './site/Hero'
import PinnedStory from './site/PinnedStory'
import Zo, { Logo } from './site/Zo'
import './home.css'

const LINKS: [string, string][] = [['app', 'The app'], ['workflows', 'Workflows'], ['integrations', 'Integrations'], ['faq', 'FAQ']]
const TEAMS: Team[] = ['sales', 'marketing', 'hr', 'accounts', 'admin']

function Header() {
  const [solid, setSolid] = useState(false)
  const [active, setActive] = useState('')
  const [open, setOpen] = useState(false)
  useEffect(() => {
    let raf = 0
    const read = () => {
      raf = 0
      setSolid(window.scrollY > 24)
      let now = ''
      LINKS.forEach(([id]) => { const el = document.getElementById(id); if (el && el.getBoundingClientRect().top < window.innerHeight * 0.4) now = id })
      setActive(now)
    }
    const on = () => { if (!raf) raf = requestAnimationFrame(read) }
    read()
    window.addEventListener('scroll', on, { passive: true })
    return () => { cancelAnimationFrame(raf); window.removeEventListener('scroll', on) }
  }, [])
  const links = LINKS.map(([id, name]) => <a key={id} href={`#${id}`} aria-current={active === id ? 'true' : undefined} onClick={() => setOpen(false)}>{name}</a>)
  return (
    <header className={`tz-head${solid || open ? ' tz-solid' : ''}`}>
      <div>
        <a href="#top" className="tz-brand" aria-label="Teamzo home"><Logo light={!solid && !open} />Teamzo</a>
        <nav aria-label="Main" className="tz-wide">{links}</nav>
        <div className="tz-wide tz-head-cta"><Link to="/login">Log in</Link><Link to="/register" className="tz-btn">Book a demo</Link></div>
        <button type="button" className="tz-menu" aria-expanded={open} onClick={() => setOpen(!open)}>{open ? 'Close' : 'Menu'}</button>
      </div>
      {open && <nav aria-label="Menu" className="tz-drop">{links}<Link to="/login">Log in</Link><Link to="/register">Book a demo</Link></nav>}
    </header>)
}

export default function HomePage() {
  const token = useAppSelector((s) => s.auth.token)
  if (token) return <Navigate to="/dashboard" replace />
  return (
    <div className="tz-site">
      <Header />
      <main>
        <Hero />
        <Film />
        <PinnedStory />
        <section id="faq" className="tz-faq"><div>
          <h2>Questions people ask first.</h2>
          <div>{FAQS.map(([q, a]) => <details key={q}><summary>{q}</summary><p>{a}</p></details>)}</div>
        </div></section>
        <section className="tz-final">
          <h2>Bring your whole team.</h2><p>See Teamzo on your own use case in 30 minutes.</p>
          <Link to="/register" className="tz-btn">Book a demo</Link>
          <div className="tz-crowd">{TEAMS.map((t) => <Zo key={t} team={t} />)}</div>
        </section>
      </main>
      <footer className="tz-foot"><div>
        <p>© {new Date().getFullYear()} Teamzo. WhatsApp, Instagram, Facebook, Messenger and Meta are trademarks of Meta Platforms, Inc. Teamzo is an independent product and is not endorsed by or affiliated with Meta except as described by its partner status.</p>
        <nav aria-label="Footer"><Link to="/privacy-policy">Privacy policy</Link><Link to="/login">Log in</Link><Link to="/register">Book a demo</Link></nav>
      </div></footer>
    </div>)
}
