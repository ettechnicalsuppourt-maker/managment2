import React, { useState } from 'react';
import { NavLink, useNavigate } from 'react-router-dom';
import {
  BarChart3,
  CalendarDays,
  CheckSquare,
  Clock,
  FileText,
  Film,
  Layers,
  LogOut,
  Menu,
  ShieldCheck,
  Users,
  X,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';
import { BrandLogo } from './BrandLogo';
import { cn, formatArabicWeekdayDate } from '../lib/utils';

interface AppShellProps {
  children: React.ReactNode;
}

export function AppShell({ children }: AppShellProps) {
  const { user, logout } = useAuth();
  const { toast } = useToast();
  const navigate = useNavigate();
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  if (!user) return null;

  const isAdmin = user.role === 'admin';
  const todayIso = new Date().toISOString().slice(0, 10);

  const navItems = isAdmin
    ? [
        { to: '/admin', label: 'التحليلات العامة', icon: BarChart3, end: true },
        { to: '/admin/users', label: 'المستخدمون', icon: Users, end: false },
        { to: '/admin/shifts', label: 'الشيفتات والمهام', icon: Layers, end: false },
        { to: '/admin/production', label: 'إنتاج المحاضرات', icon: Film, end: false },
        { to: '/admin/reports', label: 'جميع التقارير', icon: FileText, end: false },
        { to: '/dashboard', label: 'معاينة قائمة المهام', icon: CheckSquare, end: false },
      ]
    : [
        { to: '/dashboard', label: 'لوحة الشيفت والمهام', icon: CheckSquare, end: true },
        { to: '/reports', label: 'سجل تقاريري', icon: FileText, end: true },
      ];

  const handleLogout = async () => {
    await logout();
    toast('تم تسجيل الخروج بنجاح.', 'info');
    navigate('/login', { replace: true });
  };

  return (
    <div className="min-h-screen bg-[#f4f6f9] text-slate-900">
      {/* Corporate Navy Top Header */}
      <header className="sticky top-0 z-30 border-b border-navy-800/80 bg-navy-900 text-white shadow-sm">
        <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
          <div className="flex h-16 items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              <button
                type="button"
                onClick={() => setMobileMenuOpen((v) => !v)}
                className="inline-flex items-center justify-center rounded-lg p-2 text-blue-100 hover:bg-white/10 lg:hidden"
                aria-label="القائمة"
              >
                {mobileMenuOpen ? <X className="h-5 w-5" /> : <Menu className="h-5 w-5" />}
              </button>
              <BrandLogo variant="light" />
            </div>

            {/* Center metadata pills on desktop */}
            <div className="hidden items-center gap-3 md:flex">
              <div className="flex items-center gap-1.5 rounded-lg bg-white/10 px-3 py-1.5 text-xs font-medium text-blue-100">
                <CalendarDays className="h-3.5 w-3.5 text-blue-300" />
                <span>{formatArabicWeekdayDate(todayIso)}</span>
              </div>
              {user.assigned_shift ? (
                <div className="flex items-center gap-1.5 rounded-lg bg-blue-500/20 px-3 py-1.5 text-xs font-semibold text-blue-100 ring-1 ring-blue-300/30">
                  <Clock className="h-3.5 w-3.5 text-blue-300" />
                  <span>{user.assigned_shift.name}</span>
                  <span className="text-blue-200/80">• {user.assigned_shift.display_hours}</span>
                </div>
              ) : isAdmin ? (
                <div className="flex items-center gap-1.5 rounded-lg bg-amber-400/15 px-3 py-1.5 text-xs font-semibold text-amber-200 ring-1 ring-amber-300/30">
                  <ShieldCheck className="h-3.5 w-3.5" />
                  <span>مدير النظام (System Admin)</span>
                </div>
              ) : null}
            </div>

            {/* User Greeting + Logout */}
            <div className="flex items-center gap-3">
              <div className="hidden text-left sm:block">
                <p className="text-xs text-blue-200">مرحباً،</p>
                <p className="text-sm font-bold leading-tight text-white">{user.name}</p>
              </div>
              <button
                type="button"
                onClick={handleLogout}
                className="inline-flex items-center gap-1.5 rounded-lg bg-white/10 px-3 py-2 text-xs font-semibold text-white transition hover:bg-red-500/85"
                title="تسجيل الخروج"
              >
                <LogOut className="h-4 w-4" />
                <span className="hidden sm:inline">تسجيل الخروج</span>
              </button>
            </div>
          </div>
        </div>

        {/* Secondary Navigation Bar (Desktop) */}
        <div className="hidden border-t border-white/10 bg-navy-950/50 lg:block">
          <div className="mx-auto flex max-w-7xl items-center gap-1 px-4 sm:px-6 lg:px-8">
            {navItems.map((item) => {
              const Icon = item.icon;
              return (
                <NavLink
                  key={item.to}
                  to={item.to}
                  end={item.end}
                  className={({ isActive }) =>
                    cn(
                      'flex items-center gap-2 border-b-2 px-4 py-3 text-sm font-semibold transition',
                      isActive
                        ? 'border-blue-400 bg-white/10 text-white'
                        : 'border-transparent text-blue-200 hover:bg-white/5 hover:text-white'
                    )
                  }
                >
                  <Icon className="h-4 w-4" />
                  <span>{item.label}</span>
                </NavLink>
              );
            })}
          </div>
        </div>

        {/* Mobile Drawer Navigation */}
        {mobileMenuOpen && (
          <div className="border-t border-white/10 bg-navy-950 px-4 py-3 lg:hidden">
            <div className="mb-3 rounded-lg bg-white/5 p-3 text-xs text-blue-100">
              <p className="font-bold text-white">مرحباً، {user.name}</p>
              <p className="mt-1 text-blue-200">{formatArabicWeekdayDate(todayIso)}</p>
              {user.assigned_shift && (
                <p className="mt-1 font-semibold text-blue-300">
                  {user.assigned_shift.name} ({user.assigned_shift.display_hours})
                </p>
              )}
            </div>
            <nav className="flex flex-col gap-1">
              {navItems.map((item) => {
                const Icon = item.icon;
                return (
                  <NavLink
                    key={item.to}
                    to={item.to}
                    end={item.end}
                    onClick={() => setMobileMenuOpen(false)}
                    className={({ isActive }) =>
                      cn(
                        'flex items-center gap-2.5 rounded-lg px-3 py-2.5 text-sm font-semibold',
                        isActive
                          ? 'bg-blue-600/30 text-white'
                          : 'text-blue-200 hover:bg-white/5 hover:text-white'
                      )
                    }
                  >
                    <Icon className="h-4 w-4" />
                    <span>{item.label}</span>
                  </NavLink>
                );
              })}
            </nav>
          </div>
        )}
      </header>

      {/* Main Content Container */}
      <main className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">{children}</main>
    </div>
  );
}
