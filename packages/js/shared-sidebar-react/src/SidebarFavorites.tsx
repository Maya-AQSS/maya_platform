import { useTranslation } from 'react-i18next'
import { useSidebarCollapsed } from '@ceedcv-maya/shared-layout-react'
import { useSharedFavorites, type UseSharedFavoritesOptions } from './useSharedFavorites'
import { getAppIcon } from './appIcons'

export interface SidebarFavoritesProps extends UseSharedFavoritesOptions {
  /** Section title shown above the list. Already-translated string. */
  label?: string
}

/**
 * Sidebar widget that renders the user's favorite applications across all
 * Maya apps. Links open each app at its traefik_url. No link decoration is
 * forced — the consumer layout drives the visual styling.
 *
 * Cada favorito se pinta con su icono único (`icon`) dentro de un círculo
 * tintado por su color de marca (`color`). Si la app no tiene icon/color
 * en el catálogo, se cae a star + warning tint.
 *
 * En modo sidebar colapsado: muestra solo el avatar circular, sin texto.
 */
export function SidebarFavorites({ label, ...authOptions }: SidebarFavoritesProps) {
  const { t } = useTranslation('common')
  const { favorites } = useSharedFavorites(authOptions)
  const collapsed = useSidebarCollapsed()
  const sectionLabel = label ?? t('nav.favorites', { defaultValue: 'Favorites' })

  if (!favorites.length) return null

  return (
    <div
      className={[
        'mt-4 pt-3 border-t border-ui-border dark:border-ui-dark-border',
        collapsed ? 'px-0' : 'px-1',
      ].join(' ')}
    >
      {!collapsed && (
        <p className="m-0 text-2xs font-bold text-text-secondary dark:text-text-dark-secondary uppercase tracking-[0.06em] px-3 mb-1.5">
          {sectionLabel}
        </p>
      )}
      {favorites.map((fav) => (
        // Icono sin color: hereda el del enlace. El dibujo de cada app ya las distingue.
        <a
          key={fav.id}
          href={fav.traefik_url || '#'}
          target="_blank"
          rel="noopener noreferrer"
          title={fav.name}
          className={[
            'flex items-center rounded-[7px] text-sm font-medium text-text-primary dark:text-text-dark-primary hover:text-odoo-purple hover:bg-ui-sidebar-hover dark:hover:bg-white/8 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-odoo-purple/40 whitespace-nowrap overflow-hidden',
            collapsed ? 'justify-center px-0 py-1.5' : 'gap-2.5 px-3 py-1.5',
          ].join(' ')}
        >
          <span
            className="shrink-0 w-5 h-5 flex items-center justify-center [&>svg]:w-[18px] [&>svg]:h-[18px]"
            aria-hidden="true"
          >
            {getAppIcon(fav.icon)}
          </span>
          {!collapsed && <span className="truncate">{fav.name}</span>}
        </a>
      ))}
    </div>
  )
}
