/**
 * Clases compartidas para controles de formulario (altura de 36px, foco azul).
 */
const FIELD_SHELL =
  'w-full min-h-9 rounded-md border border-ui-border dark:border-ui-dark-border bg-ui-card dark:bg-ui-dark-card text-text-primary dark:text-text-dark-primary placeholder:text-text-muted dark:placeholder:text-text-dark-muted transition-colors focus:outline-none focus:border-odoo-purple focus:ring-2 focus:ring-odoo-purple/20 disabled:opacity-50 disabled:cursor-not-allowed';

/** Padding y tipografía por contexto. */
export const FIELD_SIZE_CLASS = {
  /** Formularios en paneles (alta, filtros amplios). */
  comfortable: 'px-3 py-2 text-sm',
  /** Campos en tarjetas (nombre, descripción). */
  md: 'px-3 py-1.5 text-sm',
  /** Selects y campos en rejilla compacta dentro de tarjeta. */
  sm: 'px-2 py-1.5 text-sm',
  /** UUID / jerarquía. */
  mono: 'px-2 py-1.5 text-xs font-mono',
} as const

export type FieldSize = keyof typeof FIELD_SIZE_CLASS

export function fieldControlClass(size: FieldSize, extraClassName?: string): string {
  const extra = extraClassName?.trim()
  return extra ? `${FIELD_SHELL} ${FIELD_SIZE_CLASS[size]} ${extra}` : `${FIELD_SHELL} ${FIELD_SIZE_CLASS[size]}`
}
