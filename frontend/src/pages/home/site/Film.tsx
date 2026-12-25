// A 28 second animated film made of page elements, so it stays sharp at any size and needs no video file.
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { Pause, Play } from 'lucide-react'
import type { Team } from './content'
import Zo, { Logo } from './Zo'

const SCENE_MS = 4000
const ALL: Team[] = ['sales', 'marketing', 'hr', 'accounts', 'admin']
const Crowd = () => <div className="tz-f-crowd">{ALL.map((t) => <Zo key={t} team={t} />)}</div>

const SCENES: { name: string; bg: string; view: ReactNode }[] = [
  { name: 'Meet Teamzo', bg: '#0e6b56', view: <><Logo light className="tz-f-logo" /><p className="tz-f-mid">Meet Teamzo</p><Crowd /></> },
  { name: 'A comment comes in', bg: '#9ccbff', view: <><p className="tz-f-cap">It starts with one comment.</p><div className="tz-f-b tz-f-comment"><small>riya_designs on Instagram</small>price pls</div><Zo team="marketing" className="tz-f-big" /></> },
  { name: 'Auto DM replies', bg: '#06281f', view: <><p className="tz-f-cap tz-f-light tz-f-slim">Teamzo replies in the chat.</p><div className="tz-f-chat">
    <span className="tz-f-b tz-f-me">Hey! Tap below and I’ll send it over</span><span className="tz-f-b">Send me the link</span><span className="tz-f-b tz-f-me">Where should we email the details?</span><span className="tz-f-b tz-f-me">Here is your link</span></div></> },
  { name: 'The lead finds Anu', bg: '#ffe08a', view: <><p className="tz-f-cap">Anu gets the lead.</p><div className="tz-f-card tz-f-lead"><b>riya_designs</b><span>Source<b>Instagram</b></span><span>Stage<b>New</b></span><span>Staff<b>Anu</b></span></div><Zo team="sales" className="tz-f-big" /></> },
  { name: 'The payment lands', bg: '#ffb27a', view: <><p className="tz-f-cap">The first instalment is paid.</p><div className="tz-f-pay"><b>₹4,000</b><div><i /><i /><i /></div>1 of 3 paid. The next reminder is set.</div><Zo team="accounts" className="tz-f-big" /></> },
  { name: 'Payday', bg: '#bdebdd', view: <><p className="tz-f-cap">Then comes payday.</p><div className="tz-f-card tz-f-slip"><b>Payslip, December</b><span>Base<b>₹22,000</b></span><span>Incentive<b>₹3,500</b></span><span>Deductions<b>₹1,200</b></span><span className="tz-f-net">Net pay<b>₹24,300</b></span></div><Zo team="hr" className="tz-f-left" /></> },
  { name: 'One team, one app', bg: '#0e6b56', view: <><p className="tz-f-end">One team.<br />One app.</p><Crowd /></> },
]

export default function Film() {
  const stage = useRef<HTMLDivElement>(null)
  const stopped = useRef(false) // paused by the visitor, so scrolling back does not restart it
  const [i, setI] = useState(0)
  const [playing, setPlaying] = useState(false)

  useEffect(() => {
    if (!playing) return
    const t = window.setTimeout(() => setI((k) => (k + 1) % SCENES.length), SCENE_MS)
    return () => window.clearTimeout(t)
  }, [playing, i])

  useEffect(() => {
    const still = window.matchMedia('(prefers-reduced-motion: reduce)')
    const io = new IntersectionObserver(([e]) => setPlaying(e.isIntersecting && !stopped.current && !still.matches), { threshold: 0.35 })
    if (stage.current) io.observe(stage.current)
    return () => io.disconnect()
  }, [])

  const toggle = useCallback(() => setPlaying((p) => { stopped.current = p; return !p }), [])

  return (
    <section className="tz-film" aria-labelledby="tz-film-h">
      <h2 id="tz-film-h">One comment, five teams, 28 seconds.</h2>
      <div className="tz-stage" ref={stage}><div key={i} style={{ background: SCENES[i].bg }}>{SCENES[i].view}</div></div>
      <div className="tz-controls">
        <button type="button" className="tz-play" onClick={toggle} aria-label={playing ? 'Pause film' : 'Play film'}>{playing ? <Pause size={22} fill="currentColor" /> : <Play size={22} fill="currentColor" />}</button>
        <div role="group" aria-label="Film chapters">
          {SCENES.map((s, k) => <button key={s.name} type="button" aria-label={s.name} aria-current={k === i} className={k < i ? 'tz-past' : k === i ? 'tz-on' : ''} onClick={() => setI(k)}><i>{k === i && <b key={i} style={{ animationPlayState: playing ? 'running' : 'paused', animationDuration: `${SCENE_MS}ms` }} />}</i><span>{s.name}</span></button>)}
        </div>
      </div>
    </section>)
}
