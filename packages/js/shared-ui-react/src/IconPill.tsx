import type { ReactNode } from 'react'

export type IconPillTone = 'primary' | 'success' | 'warning' | 'danger' | 'info' | 'neutral'

type Props = {
  children: ReactNode
  tone?: IconPillTone
  className?: string
}

const toneClass: Record<IconPillTone, string> = {
  primary: 'bg-odoo-purple/8 border-odoo-purple/15 text-odoo-purple',
  success: 'bg-success/8 border-success/20 text-success',
  warning: 'bg-warning/12 border-warning/30 text-warning-dark dark:text-warning',
  danger: 'bg-danger/8 border-danger/20 text-danger',
  info: 'bg-info/8 border-info/20 text-info',
  neutral:
    'bg-ui-thead dark:bg-ui-dark-thead border-ui-border dark:border-ui-dark-border text-text-secondary dark:text-text-dark-secondary',
}

/** Recuadro de 30px con fondo suave para el icono de una tarjeta o indicador. */
export function IconPill({ children, tone = 'primary', className = '' }: Props) {
  return (
    <span
      aria-hidden
      className={`inline-flex size-[30px] shrink-0 items-center justify-center rounded-md border text-sm font-bold [&>svg]:size-4 ${toneClass[tone]} ${className}`.trim()}
    >
      {children}
    </span>
  )
}
