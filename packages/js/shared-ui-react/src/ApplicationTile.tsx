import { Link } from 'react-router-dom';
import { IconPill } from './IconPill';

type ApplicationTileProps = {
  href: string;
  name: string;
  total: number;
  totalLabel: string;
  ariaLabel: string;
};

export function ApplicationTile({
  href,
  name,
  total,
  totalLabel,
  ariaLabel,
}: ApplicationTileProps) {
  const initial = (name?.charAt(0) ?? '').toUpperCase();

  return (
    <Link
      to={href}
      aria-label={ariaLabel}
      className={[
        'group flex min-h-16 items-center gap-3 rounded-xl border border-ui-border bg-ui-card px-3.5 py-3 shadow-card',
        'transition-all duration-150 motion-safe:hover:-translate-y-px hover:border-odoo-purple/30 hover:shadow-card-md',
        'focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-odoo-purple',
        'dark:border-ui-dark-border dark:bg-ui-dark-card',
      ].join(' ')}
    >
      <IconPill>{initial}</IconPill>

      <span className="flex min-w-0 flex-1 flex-col">
        <span className="truncate text-sm font-semibold text-text-primary group-hover:text-odoo-purple dark:text-text-dark-primary dark:group-hover:text-odoo-dark-purple">
          {name}
        </span>
        <span className="text-xs text-text-muted dark:text-text-dark-muted">{totalLabel}</span>
      </span>

      <span className="shrink-0 text-xl font-bold tabular-nums tracking-tight text-text-primary dark:text-text-dark-primary">
        {total}
      </span>
    </Link>
  );
}
