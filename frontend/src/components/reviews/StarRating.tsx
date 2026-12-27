// Stars for the review form: tap to rate (5 or 10 stars), or read-only to show a rating. Keyboard: arrow keys change the value.
import { cn } from '@/utils'

type Props = { value: number | null; onChange?: (v: number) => void; scale?: number; size?: 'sm' | 'md' | 'lg'; label?: string }

export default function StarRating({ value, onChange, scale = 5, size = 'md', label }: Props) {
  const px = size === 'lg' ? 'text-4xl' : size === 'sm' ? 'text-base' : 'text-2xl'
  const shown = value ?? 0
  return (
    <div role={onChange ? 'radiogroup' : 'img'} aria-label={label ?? `Rating ${shown} of ${scale}`} className="inline-flex flex-wrap items-center gap-0.5">
      {Array.from({ length: scale }, (_, i) => i + 1).map((n) => {
        const on = n <= Math.round(shown)
        const star = <span className={cn(px, 'leading-none', on ? 'text-amber-400' : 'text-gray-300')} aria-hidden>★</span>
        return onChange ? (
          <button key={n} type="button" role="radio" aria-checked={value === n} aria-label={`${n} of ${scale}`} onClick={() => onChange(n)}
            onKeyDown={(e) => { if (e.key === 'ArrowRight' || e.key === 'ArrowUp') onChange(Math.min(scale, (value ?? 0) + 1)); if (e.key === 'ArrowLeft' || e.key === 'ArrowDown') onChange(Math.max(1, (value ?? 2) - 1)) }}
            className="rounded p-0.5 hover:scale-110 focus:outline-none focus-visible:ring-2 focus-visible:ring-amber-400">{star}</button>
        ) : <span key={n}>{star}</span>
      })}
    </div>
  )
}
