import type { ReactNode } from 'react'
import { NavLink } from 'react-router-dom'
import { SidebarCollapsedProvider } from './SidebarCollapsedContext'
import type { NavItem } from './types'

interface SidebarProps {
  navItems: NavItem[]
  brandVersion?: string
  collapsed: boolean
  mobileOpen: boolean
  onMobileClose: () => void
  /** Favoritos, bajo los enlaces del menú. */
  favoritesSlot?: ReactNode
}

/** Menú lateral, bajo la barra superior. Plegado muestra solo los iconos. */
export function Sidebar({
  navItems,
  brandVersion,
  collapsed,
  mobileOpen,
  onMobileClose,
  favoritesSlot,
}: SidebarProps) {
  const effectiveCollapsed = collapsed && !mobileOpen

  return (
    <>
      {mobileOpen && (
        <div
          className="fixed inset-0 top-[var(--topbar-h,3rem)] bg-black/50 z-[99] md:hidden"
          onClick={onMobileClose}
          aria-hidden="true"
        />
      )}

      <aside
        className={[
          'fixed top-[var(--topbar-h,3rem)] bottom-0 left-0 bg-sidebar-gradient text-text-primary dark:text-text-dark-primary',
          'flex flex-col z-[100] border-r border-ui-border dark:border-ui-dark-border',
          mobileOpen
            ? 'translate-x-0'
            : 'max-md:invisible -translate-x-full md:translate-x-0',
        ].join(' ')}
        style={{
          width: effectiveCollapsed ? '3.75rem' : '15.625rem',
          transition: 'width 200ms var(--ease-out), transform 200ms var(--ease-out)',
        }}
      >
        {/* ── Nav: items + favoritos en línea ── */}
        <nav className="flex-1 py-3 px-2.5 space-y-0.5 overflow-y-auto overflow-x-hidden">
          {navItems.map((item) => (
            <NavLink
              key={item.id}
              to={item.path}
              title={effectiveCollapsed ? item.label : undefined}
              onClick={(event) => {
                item.onClick?.(event)
                if (mobileOpen && !event.defaultPrevented) onMobileClose()
              }}
              className={({ isActive }: { isActive: boolean }) =>
                [
                  'relative w-full flex items-center text-left text-sm',
                  'transition-colors duration-[var(--duration-fast)]',
                  'overflow-hidden whitespace-nowrap py-1.5',
                  'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-odoo-purple/40',
                  effectiveCollapsed ? 'justify-center px-0' : 'gap-2.5 px-3',
                  isActive
                    ? 'rounded-[7px] bg-gradient-primary text-text-inverse font-bold shadow-nav-active'
                    : 'rounded-[7px] font-medium hover:bg-ui-sidebar-hover hover:text-odoo-purple dark:hover:bg-white/8',
                ].join(' ')
              }
            >
              <span className="w-5 h-5 flex items-center justify-center shrink-0 [&>svg]:w-[18px] [&>svg]:h-[18px]">
                <item.icon />
              </span>
              {!effectiveCollapsed && <span className="truncate">{item.label}</span>}
            </NavLink>
          ))}

          {/* Favoritos justo debajo de los enlaces (no pinned al fondo). El
              propio componente devuelve null si no hay favoritos, por lo que
              no se reserva espacio cuando está vacío. En modo colapsado los
              widgets internos (SidebarFavorites, SidebarProcesos) reciben el
              estado vía `useSidebarCollapsed()` para renderizar solo iconos. */}
          <SidebarCollapsedProvider value={effectiveCollapsed}>
            {favoritesSlot}
          </SidebarCollapsedProvider>
        </nav>

        {brandVersion && !effectiveCollapsed ? (
          <p className="m-0 shrink-0 px-4 py-3 text-xs text-text-muted dark:text-text-dark-muted whitespace-nowrap">
            {brandVersion}
          </p>
        ) : null}
      </aside>
    </>
  )
}
