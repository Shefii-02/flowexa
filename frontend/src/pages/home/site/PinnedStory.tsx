// One device stays pinned while the app tour, the workflow and the integrations scroll past it.
import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { APPS, FLOW, STEPS, type Team } from './content'
import { APP_ICONS, Desktop, Phone, type Scene, type View } from './screens'
import Zo, { Logo } from './Zo'

const SIZE = { mobile: { w: 332, h: 682 }, desktop: { w: 900, h: 470 } }
const HEADER = 64

const bubbleFor = ({ part, i }: Scene): [Team, string] =>
  part === 'tour' ? [STEPS[i].team, STEPS[i].bubble] : part === 'flow' ? [FLOW[i].team, FLOW[i].bubble] : ['admin', `${APPS[i].name} connected`]

/** Empty markers spread down a tall section: passing one moves the scene on. */
const Marks = ({ part, n, step }: { part: Scene['part']; n: number; step: number }) => (
  <>{Array.from({ length: n }, (_, i) => <span key={i} className="tz-mark" data-scene={part} data-i={i} style={{ top: i ? `calc(${i * step}vh + 50vh)` : 0 }} />)}</>)

export default function PinnedStory() {
  const root = useRef<HTMLDivElement>(null)
  const slot = useRef<HTMLDivElement>(null)
  const [scene, setScene] = useState<Scene>({ part: 'tour', i: 0 })
  const [view, setView] = useState<View>('mobile')
  const [inside, setInside] = useState(false)
  const [scale, setScale] = useState(1)
  const [narrow, setNarrow] = useState(() => window.matchMedia('(max-width: 940px)').matches)

  useEffect(() => {
    let raf = 0
    const read = () => {
      raf = 0
      const el = root.current
      if (!el) return
      const vh = window.innerHeight, small = window.matchMedia('(max-width: 940px)').matches
      const r = el.getBoundingClientRect()
      setInside(r.top < vh * 0.5 && r.bottom > vh * 0.7)
      let last: HTMLElement | null = null
      const line = vh * (small ? 0.8 : 0.55)
      el.querySelectorAll<HTMLElement>('[data-scene]').forEach((m) => { if (m.offsetParent !== null && m.getBoundingClientRect().top < line) last = m })
      const m = last as HTMLElement | null
      const next: Scene = m ? { part: m.dataset.scene as Scene['part'], i: Number(m.dataset.i) } : { part: 'tour', i: 0 }
      setScene((s) => (s.part === next.part && s.i === next.i ? s : next))
    }
    const on = () => { if (!raf) raf = requestAnimationFrame(read) }
    read()
    window.addEventListener('scroll', on, { passive: true })
    window.addEventListener('resize', on)
    return () => { cancelAnimationFrame(raf); window.removeEventListener('scroll', on); window.removeEventListener('resize', on) }
  }, [])

  const { w, h } = SIZE[view]
  useLayoutEffect(() => {
    const fit = () => {
      const small = window.matchMedia('(max-width: 940px)').matches
      const room = slot.current?.clientWidth ?? w
      setNarrow(small)
      setScale(Math.min(1, room / w, small ? (view === 'mobile' ? 0.86 : 1) : Math.max(0.6, (window.innerHeight - HEADER - 112) / h)))
    }
    fit()
    const ro = new ResizeObserver(fit)
    if (slot.current) ro.observe(slot.current)
    window.addEventListener('resize', fit)
    return () => { ro.disconnect(); window.removeEventListener('resize', fit) }
  }, [w, h, view])

  const title = scene.part === 'tour' ? STEPS[scene.i].title : scene.part === 'flow' ? FLOW[scene.i].name : `${APPS[scene.i].name} connected`
  const [team, bubble] = bubbleFor(scene)
  const flowI = scene.part === 'flow' ? scene.i : scene.part === 'apps' ? FLOW.length - 1 : -1
  const appI = scene.part === 'apps' ? scene.i : -1

  return (
    <div className={`tz-story tz-view-${view}`} ref={root}>
      <div className="tz-pin">
        <div className="tz-switcher">
          <div role="group" aria-label="Show screens as">
            {(['mobile', 'desktop'] as View[]).map((v) => <button key={v} type="button" aria-pressed={view === v} onClick={() => setView(v)}>{v === 'mobile' ? 'Mobile app' : 'Desktop'}</button>)}
          </div>
          {/* <small>Sample data</small> */}
        </div>
        <div className="tz-slot" ref={slot} role="img" aria-label={`${view === 'mobile' ? 'Mobile app' : 'Desktop'}: ${title}`}>
          <div aria-hidden="true" className="tz-device" style={{ width: w * scale, height: h * scale }}>
            <div style={{ width: w, transform: `scale(${scale})` }}>{view === 'mobile' ? <Phone scene={scene} /> : <Desktop scene={scene} />}</div>
          </div>
        </div>
      </div>

      <div className="tz-tell">
        <section id="app" aria-labelledby="tz-app-h">
          <h2 id="tz-app-h">A working day in Teamzo, screen by screen.</h2>
          <ol className="tz-steps">
            {STEPS.map((s, i) => (
              <li key={s.title} data-scene="tour" data-i={i} className={scene.part === 'tour' && scene.i === i ? 'tz-on' : ''}>
                <h3><Zo team={s.team} />{s.title}</h3><p>{s.text}</p>
                <ul>{s.points.map((p) => <li key={p}>{p}</li>)}</ul>
              </li>))}
          </ol>
        </section>

        <section id="workflows" className="tz-tall tz-flow" aria-labelledby="tz-flow-h">
          {!narrow && <Marks part="flow" n={FLOW.length} step={42} />}
          <div className="tz-scene">
            <h2 id="tz-flow-h">Powerful workflows</h2>
            <p className="tz-sub">A comment or message goes in. A qualified lead, with the right follow-up, comes out.</p>
            <ol className="tz-rail" style={{ ['--at' as string]: Math.max(0, flowI), ['--n' as string]: FLOW.length }}>
              <li className="tz-rider" aria-hidden="true"><Zo team={flowI >= 5 ? 'sales' : 'marketing'} /></li>
              {FLOW.map((f, i) => (
                <li key={f.name} {...(narrow ? { 'data-scene': 'flow', 'data-i': i } : {})} className={i === flowI ? 'tz-on' : i < flowI ? 'tz-done' : ''}>
                  <b>{f.name}</b><span>{f.does}</span>
                </li>))}
            </ol>
          </div>
        </section>

        <section id="integrations" className="tz-tall tz-connect" aria-labelledby="tz-con-h">
          {!narrow && <Marks part="apps" n={APPS.length} step={28} />}
          <div className="tz-scene">
            <h2 id="tz-con-h">Effortlessly connect the apps you already use</h2>
            <p className="tz-sub">Send leads to your sheets, book on your calendar and email from your own address.</p>
            {narrow
              ? <ul className="tz-applist">{APPS.map((a, i) => <li key={a.name} data-scene="apps" data-i={i} className={i <= appI ? 'tz-on' : ''}><b>{a.name}</b>{a.does}</li>)}</ul>
              : <Hub on={appI} />}
          </div>
        </section>
      </div>

      <div className={`tz-buddy${inside ? ' tz-in' : ''}`} aria-hidden="true"><span key={bubble}>{bubble}</span><Zo team={team} /></div>
    </div>)
}

/** Eight apps around the Teamzo tile. Each line draws itself when its turn comes. */
function Hub({ on }: { on: number }) {
  return (
    <div className="tz-hub">
      <svg viewBox="0 0 142 100" aria-hidden="true">
        {APPS.map((a, i) => { const [x, y] = spot(i); return <line key={a.name} x1={x * 1.42} y1={y} x2="71" y2="50" pathLength={1} className={i <= on ? 'tz-on' : ''} /> })}
      </svg>
      <ul>{APPS.map((a, i) => {
        const [x, y] = spot(i), Icon = APP_ICONS[i]
        return <li key={a.name} className={i <= on ? 'tz-on' : ''} style={{ left: `${x}%`, top: `${y}%` }}><span style={{ background: a.color }}><Icon size={30} strokeWidth={2} /></span><em>{a.name}</em></li>
      })}</ul>
      <Logo className="tz-hub-logo" />
    </div>)
}
const SPOTS: [number, number][] = [[14, 14], [38, 9], [62, 9], [86, 14], [86, 72], [62, 80], [38, 80], [14, 72]]
const spot = (i: number) => SPOTS[i]
