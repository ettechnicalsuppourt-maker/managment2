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
          'flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded-xl shadow-sm',
          isLight
            ? 'bg-navy-950 ring-1 ring-white/25'
            : 'bg-navy-950 ring-1 ring-navy-800/40'
        )}
      >
        <img
          src="/logo.jpg"
          alt="Tech Support Management – Engineering Tracks"
          className="h-full w-full object-cover"
        />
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
            Tech Support Management
          </span>
          <span
            className={cn(
              'text-[11px] font-medium',
              isLight ? 'text-blue-200' : 'text-slate-500'
            )}
          >
            Engineering Tracks • إدارة الشيفتات والمهام اليومية
          </span>
        </div>
      )}
    </div>
  );
}
