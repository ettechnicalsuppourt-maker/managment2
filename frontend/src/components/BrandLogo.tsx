import { cn } from '../lib/utils';

interface BrandLogoProps {
  variant?: 'light' | 'dark';
  compact?: boolean;
  className?: string;
}

export function BrandLogo({ variant = 'dark', compact = false, className }: BrandLogoProps) {
  const isLight = variant === 'light';

  return (
    <div className={cn('flex items-center gap-3 select-none', className)}>
      <div
        className={cn(
          'flex h-10 w-10 shrink-0 items-center justify-center rounded-xl shadow-sm',
          isLight
            ? 'bg-white/15 ring-1 ring-white/25'
            : 'bg-navy-900 ring-1 ring-navy-800/40'
        )}
      >
        <svg
          viewBox="0 0 36 36"
          fill="none"
          xmlns="http://www.w3.org/2000/svg"
          className="h-6 w-6"
          aria-hidden="true"
        >
          <rect
            x="4"
            y="6"
            width="28"
            height="4.5"
            rx="2.25"
            fill={isLight ? '#FFFFFF' : '#FFFFFF'}
          />
          <rect
            x="4"
            y="15.75"
            width="20"
            height="4.5"
            rx="2.25"
            fill="#60A5FA"
          />
          <rect
            x="4"
            y="25.5"
            width="28"
            height="4.5"
            rx="2.25"
            fill={isLight ? '#FFFFFF' : '#FFFFFF'}
          />
          <circle cx="29.5" cy="18" r="2.75" fill="#38BDF8" />
        </svg>
      </div>
      {!compact && (
        <div className="flex flex-col leading-tight">
          <span
            className={cn(
              'text-base font-extrabold tracking-tight',
              isLight ? 'text-white' : 'text-navy-900'
            )}
            dir="ltr"
          >
            Engineering Tracks
          </span>
          <span
            className={cn(
              'text-[11px] font-medium',
              isLight ? 'text-blue-200' : 'text-slate-500'
            )}
          >
            إدارة الشيفتات والمهام اليومية
          </span>
        </div>
      )}
    </div>
  );
}
