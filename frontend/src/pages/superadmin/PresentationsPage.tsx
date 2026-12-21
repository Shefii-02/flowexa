// Superadmin: Teamzo presentation decks (pricing + team training).
// The files live in frontend/public/presentations/<slug>/ : slide-01.jpg … and the .pptx,
// listed in public/presentations/manifest.json. Click a deck to view, present full screen or download.
import { useCallback, useEffect, useRef, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { cn } from '@/utils'

interface Deck { slug: string; name: string; description: string; title: string; slides: number; pptx: string }

const BASE = `${import.meta.env.BASE_URL}presentations`
const slideUrl = (d: Deck, i: number) => `${BASE}/${d.slug}/slide-${String(i + 1).padStart(2, '0')}.jpg`
const pptxUrl = (d: Deck) => `${BASE}/${d.slug}/${encodeURIComponent(d.pptx)}`

export default function PresentationsPage() {
  const [decks, setDecks] = useState<Deck[] | null>(null)
  const [params, setParams] = useSearchParams()
  const slug = params.get('deck')
  const deck = decks?.find(d => d.slug === slug) ?? null

  useEffect(() => {
    fetch(`${BASE}/manifest.json`, { cache: 'no-cache' })
      .then(r => (r.ok ? r.json() : []))
      .then(setDecks)
      .catch(() => setDecks([]))
  }, [])

  if (!decks) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  if (deck) return <DeckViewer deck={deck} onBack={() => setParams({})} />

  return (
    <div className="space-y-5">
      <div>
        <h1 className="page-title">Presentations</h1>
        <p className="page-sub">Pricing and team training decks. Click one to view or present it, or download the PowerPoint.</p>
      </div>
      {decks.length === 0 ? (
        <EmptyState icon="🖥️" title="No presentations found" desc="Add decks to public/presentations and list them in manifest.json." />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {decks.map(d => (
            <div key={d.slug} className="card overflow-hidden">
              <button className="block w-full text-left" onClick={() => setParams({ deck: d.slug })}>
                <img src={slideUrl(d, 0)} alt={`${d.title} – cover`} className="aspect-video w-full bg-gray-100 object-cover" loading="lazy" />
                <div className="p-4">
                  <p className="font-semibold text-gray-900">{d.name}</p>
                  <p className="text-sm text-gray-500">{d.description}</p>
                  <p className="mt-1 text-xs text-gray-400">{d.slides} slides</p>
                </div>
              </button>
              <div className="flex gap-2 border-t border-gray-100 px-4 py-3">
                <Button size="sm" onClick={() => setParams({ deck: d.slug })}>View</Button>
                <a href={pptxUrl(d)} download={d.pptx}><Button size="sm" variant="secondary">⬇ PowerPoint</Button></a>
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}

function DeckViewer({ deck, onBack }: { deck: Deck; onBack: () => void }) {
  const [i, setI] = useState(0)
  const [presenting, setPresenting] = useState(false)
  const presentRef = useRef<HTMLDivElement>(null)
  const thumbs = useRef<(HTMLButtonElement | null)[]>([])
  const n = deck.slides
  const go = useCallback((d: number) => setI(v => Math.min(n - 1, Math.max(0, v + d))), [n])

  const present = async () => {
    setPresenting(true)
    try { await presentRef.current?.requestFullscreen() } catch { /* fullscreen blocked: overlay still shows */ }
  }
  const stop = useCallback(() => {
    setPresenting(false)
    if (document.fullscreenElement) document.exitFullscreen().catch(() => {})
  }, [])

  useEffect(() => { thumbs.current[i]?.scrollIntoView({ block: 'nearest' }) }, [i])

  // Preload the next slide so moving on is instant.
  useEffect(() => { if (i + 1 < n) { const img = new Image(); img.src = slideUrl(deck, i + 1) } }, [i, n, deck])

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => {
      const tag = (e.target as HTMLElement)?.tagName
      if (tag === 'INPUT' || tag === 'TEXTAREA') return
      if (['ArrowRight', 'ArrowDown', 'PageDown', ' '].includes(e.key)) { e.preventDefault(); go(1) }
      else if (['ArrowLeft', 'ArrowUp', 'PageUp'].includes(e.key)) { e.preventDefault(); go(-1) }
      else if (e.key === 'Home') setI(0)
      else if (e.key === 'End') setI(n - 1)
      else if (e.key === 'Escape' && presenting) stop()
    }
    const onFs = () => { if (!document.fullscreenElement) setPresenting(false) }
    window.addEventListener('keydown', onKey)
    document.addEventListener('fullscreenchange', onFs)
    return () => { window.removeEventListener('keydown', onKey); document.removeEventListener('fullscreenchange', onFs) }
  }, [go, n, presenting, stop])

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <Button variant="secondary" size="sm" onClick={onBack}>← All decks</Button>
          <div><h1 className="page-title">{deck.name}</h1><p className="page-sub">{deck.description}</p></div>
        </div>
        <div className="flex gap-2">
          <a href={pptxUrl(deck)} download={deck.pptx}><Button variant="secondary">⬇ PowerPoint</Button></a>
          <Button onClick={present}>▶ Present</Button>
        </div>
      </div>

      <div className="grid gap-4 lg:grid-cols-[200px_1fr]">
        <div className="card max-h-[72vh] space-y-2 overflow-y-auto p-2">
          {Array.from({ length: n }, (_, k) => (
            <button key={k} ref={el => { thumbs.current[k] = el }} onClick={() => setI(k)}
              className={cn('block w-full rounded-lg border-2 p-1', k === i ? 'border-brand-500' : 'border-transparent hover:border-gray-200')}>
              <img src={slideUrl(deck, k)} alt={`Slide ${k + 1}`} loading="lazy" className="aspect-video w-full rounded bg-gray-100 object-cover" />
              <p className="mt-0.5 text-xs text-gray-500">{k + 1}</p>
            </button>
          ))}
        </div>
        <div>
          <img src={slideUrl(deck, i)} alt={`${deck.title} – slide ${i + 1}`}
            className="aspect-video w-full rounded-xl border border-gray-200 bg-gray-100 object-contain shadow-sm" />
          <div className="mt-3 flex items-center justify-between text-sm text-gray-500">
            <Button variant="secondary" size="sm" onClick={() => go(-1)} disabled={i === 0}>← Previous</Button>
            <span>Slide {i + 1} of {n} · use ← → keys</span>
            <Button variant="secondary" size="sm" onClick={() => go(1)} disabled={i === n - 1}>Next →</Button>
          </div>
        </div>
      </div>

      {/* Full-screen presenter: click right to go on, left to go back */}
      <div ref={presentRef} className={cn('fixed inset-0 z-[100] items-center justify-center bg-black', presenting ? 'flex' : 'hidden')}
        onClick={e => go(e.clientX < window.innerWidth * 0.3 ? -1 : 1)}>
        {presenting && <img src={slideUrl(deck, i)} alt={`Slide ${i + 1}`} className="max-h-full max-w-full object-contain" />}
        {presenting && (
          <div className="absolute bottom-4 right-4 flex items-center gap-3 rounded-full bg-black/60 px-4 py-2 text-sm text-white" onClick={e => e.stopPropagation()}>
            <button onClick={() => go(-1)} aria-label="Previous slide">←</button>
            <span>{i + 1} / {n}</span>
            <button onClick={() => go(1)} aria-label="Next slide">→</button>
            <button onClick={stop} className="ml-2 opacity-80 hover:opacity-100">Exit (Esc)</button>
          </div>
        )}
      </div>
    </div>
  )
}
