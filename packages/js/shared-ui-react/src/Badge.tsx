import type { ReactNode } from 'react'

export type BadgeVariant = 'default' | 'success' | 'danger' | 'warning' | 'info' | 'neutral'
export type BadgeSize = 'sm' | 'md'

type Props = {
  /** Texto del badge. Cuando se necesita marcado custom, usar `children`. */
  label?: ReactNode
  children?: ReactNode
  variant?: BadgeVariant
  size?: BadgeSize
  className?: string
}

const variantClass: Record<BadgeVariant, string> = {
  default: 'maya-pill--primary',
  success: 'maya-pill--success',
  danger: 'maya-pill--danger',
  warning: 'maya-pill--warning',
  info: 'maya-pill--info',
  neutral: 'maya-pill--neutral',
}

const sizeClass: Record<BadgeSize, string> = {
  sm: 'px-2 py-0.5 text-xs',
  md: 'px-2.5 py-0.5 text-xs',
}

export function Badge({
  label,
  children,
  variant = 'default',
  size = 'md',
  className = '',
}: Props) {
  return (
    <span
      className={`maya-pill ${sizeClass[size]} ${variantClass[variant]} ${className}`}
    >
      {label ?? children}
    </span>
  )
}
