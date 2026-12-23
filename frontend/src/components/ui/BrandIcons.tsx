// The phone-call and WhatsApp pictures (public/call.png, public/whatsapp-icon.png) as inline icons — used wherever a button, menu entry or counter
// means "call" or "WhatsApp" instead of a 📞 / 💬 character. `size` is in px; the picture is a rounded square so it needs no extra styling.
interface BrandIconProps { size?: number; className?: string; title?: string }

const base = (src: string, alt: string) => ({ size = 18, className = '', title }: BrandIconProps) => (
  <img src={src} alt={alt} title={title} width={size} height={size} draggable={false} className={`inline-block shrink-0 align-middle select-none ${className}`} style={{ width: size, height: size }} />
)

export const CallIcon = base('/call.png', 'Call')
export const WhatsAppIcon = base('/whatsapp-icon.png', 'WhatsApp')
