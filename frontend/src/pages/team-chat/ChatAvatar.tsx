// One avatar for the team chat: the real photo when there is one (and it loads), otherwise a coloured circle with the first letter — or 👥 for a group.
import { useEffect, useState } from 'react'

export default function ChatAvatar({ name, group, src, size = 44 }: { name?: string | null; group?: boolean; src?: string | null; size?: number }) {
  const [broken, setBroken] = useState(false)
  useEffect(() => { setBroken(false) }, [src])
  if (src && !broken) return <img src={src} alt="" loading="lazy" onError={() => setBroken(true)} style={{ width: size, height: size }} className="flex-shrink-0 rounded-full object-cover" />
  const n = name || '?'
  const hue = [...n].reduce((a, c) => a + c.charCodeAt(0), 0) % 360
  return (
    <div style={{ width: size, height: size, background: group ? undefined : `hsl(${hue} 70% 90%)`, color: group ? undefined : `hsl(${hue} 55% 35%)`, fontSize: Math.round(size * (group ? 0.45 : 0.4)) }}
      className={`flex flex-shrink-0 items-center justify-center rounded-full font-bold ${group ? 'bg-sky-100' : ''}`}>
      {group ? '👥' : (n.trim()[0] ?? '?').toUpperCase()}
    </div>
  )
}
