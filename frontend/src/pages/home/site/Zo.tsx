import type { Team } from './content'

const COLORS: Record<Team, [string, string]> = {
  sales: ['#ffb27a', '#f2965a'], marketing: ['#ffa9c0', '#f288a5'], hr: ['#ffe08a', '#efc75f'],
  accounts: ['#9ccbff', '#76b0ef'], admin: ['#bdebdd', '#94d4c1'],
}
const INK = '#06281f'

/** The five Teamzo team characters. `face` crops to a round head. Decorative, so hidden from screen readers. */
export default function Zo({ team, face = false, className = '' }: { team: Team; face?: boolean; className?: string }) {
  const [color, shade] = COLORS[team]
  return (
    <svg viewBox={face ? '8 10 104 104' : '0 0 120 130'} preserveAspectRatio="xMidYMax meet" className={`tz-zo ${className}`} aria-hidden="true">
      <path d="M10 140V62a50 50 0 0 1 100 0V140Z" fill={color} />
      <path d="M78 15a50 50 0 0 1 32 47V140H88V62c0-20-2-34-10-47Z" fill={shade} />
      <path d="M24 50c3-13 12-22 23-26" fill="none" stroke="#fff" strokeOpacity=".65" strokeWidth="5" strokeLinecap="round" />
      <g className="tz-eyes">
        <ellipse cx="44" cy="62" rx="5.5" ry="7.5" fill={INK} /><ellipse cx="74" cy="62" rx="5.5" ry="7.5" fill={INK} />
        <circle cx="46" cy="59" r="2" fill="#fff" /><circle cx="76" cy="59" r="2" fill="#fff" />
      </g>
      <path d="M51 77q8 8 16 0" fill="none" stroke={INK} strokeWidth="4" strokeLinecap="round" />
      {team === 'sales' && <g>
        <path d="M13 60a47 47 0 0 1 94 0" fill="none" stroke={INK} strokeWidth="7" />
        <rect x="4" y="50" width="16" height="28" rx="8" fill={INK} /><rect x="100" y="50" width="16" height="28" rx="8" fill={INK} />
        <path d="M12 76c0 16 12 20 26 20" fill="none" stroke={INK} strokeWidth="4" /><rect x="34" y="91" width="15" height="10" rx="5" fill={INK} />
      </g>}
      {team === 'marketing' && <g>
        <path d="M12 48a50 50 0 0 1 96 0" fill="none" stroke={INK} strokeWidth="8" />
        <path d="M88 12l5 10 11 1.5-8 7.5 2 11-10-5-10 5 2-11-8-7.5 11-1.5Z" fill="#fff" stroke={INK} strokeWidth="3" strokeLinejoin="round" />
        <path d="M54 98l40-17v42l-40-13Z" fill="#fff" /><path d="M94 81v42" stroke={INK} strokeWidth="6" strokeLinecap="round" />
        <rect x="42" y="97" width="16" height="15" rx="5" fill={INK} />
      </g>}
      {team === 'hr' && <g>
        <circle cx="60" cy="13" r="13" fill={INK} /><path d="M11 54a50 50 0 0 1 98 0C92 50 78 42 70 30 58 44 34 52 11 54Z" fill={INK} />
        <path d="M32 92l28 17 28-17" fill="none" stroke={INK} strokeWidth="5" strokeLinejoin="round" />
        <rect x="45" y="106" width="30" height="34" rx="5" fill="#fff" /><circle cx="60" cy="118" r="5" fill={INK} /><path d="M51 132a9 7 0 0 1 18 0Z" fill={INK} />
      </g>}
      {team === 'accounts' && <g fill="none" stroke={INK} strokeWidth="4.5">
        <circle cx="44" cy="62" r="14" /><circle cx="74" cy="62" r="14" /><path d="M58 60h2M30 59l-16-4M88 59l16-4" />
      </g>}
      {team === 'admin' && <g>
        <path d="M18 36a45 45 0 0 1 84 0Z" fill={INK} /><path d="M14 36h70q24 0 32 10H18Z" fill={INK} /><circle cx="60" cy="24" r="6" fill="#fff" />
      </g>}
    </svg>
  )
}

export function Logo({ light = false, className = '' }: { light?: boolean; className?: string }) {
  const [tile, mark] = light ? ['#fff', '#127c64'] : ['#127c64', '#fff']
  return (
    <svg viewBox="0 0 512 512" className={className} aria-hidden="true">
      <rect width="512" height="512" rx="128" fill={tile} /><circle cx="199" cy="105" r="28" fill={mark} fillOpacity=".6" />
      <path fill={mark} fillRule="evenodd" d="M182 142H212V179H379V221L304 298H379V339H247C190 352 162 326 162 285V218H144V186C168 183 180 172 182 142ZM212 219V278C212 300 234 304 248 292L320 219Z" />
    </svg>
  )
}
