import React from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { Loader2 } from 'lucide-react';
import { AppShell } from './components/AppShell';
import { AuthProvider, useAuth } from './context/AuthContext';
import { ToastProvider } from './context/ToastContext';
import { LoginPage } from './pages/LoginPage';
import { ReportsHistoryPage } from './pages/ReportsHistoryPage';
import { TeamLeaderDashboard } from './pages/TeamLeaderDashboard';
import { AdminDashboardPage } from './pages/admin/AdminDashboardPage';
import { AdminProductionPage } from './pages/admin/AdminProductionPage';
import { AdminReportsPage } from './pages/admin/AdminReportsPage';
import { AdminShiftsTasksPage } from './pages/admin/AdminShiftsTasksPage';
import { AdminUsersPage } from './pages/admin/AdminUsersPage';

function FullPageLoader() {
  return (
    <div className="flex min-h-screen items-center justify-center bg-[#f4f6f9]">
      <div className="flex items-center gap-2.5 text-sm font-bold text-navy-900">
        <Loader2 className="h-5 w-5 animate-spin" />
        <span>جاري تحميل النظام...</span>
      </div>
    </div>
  );
}

function RequireAuth({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return <FullPageLoader />;
  if (!user) return <Navigate to="/login" replace />;
  return <AppShell>{children}</AppShell>;
}

function RequireAdmin({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return <FullPageLoader />;
  if (!user) return <Navigate to="/login" replace />;
  if (user.role !== 'admin') return <Navigate to="/dashboard" replace />;
  return <AppShell>{children}</AppShell>;
}

function PublicOnly({ children }: { children: React.ReactNode }) {
  const { user, loading } = useAuth();
  if (loading) return <FullPageLoader />;
  if (user) {
    return <Navigate to={user.role === 'admin' ? '/admin' : '/dashboard'} replace />;
  }
  return <>{children}</>;
}

function HomeRedirect() {
  const { user, loading } = useAuth();
  if (loading) return <FullPageLoader />;
  if (!user) return <Navigate to="/login" replace />;
  return <Navigate to={user.role === 'admin' ? '/admin' : '/dashboard'} replace />;
}

export default function App() {
  return (
    <BrowserRouter>
      <ToastProvider>
        <AuthProvider>
          <Routes>
            <Route path="/" element={<HomeRedirect />} />
            <Route
              path="/login"
              element={
                <PublicOnly>
                  <LoginPage />
                </PublicOnly>
              }
            />

            {/* Team Leader (and Admin preview) Routes */}
            <Route
              path="/dashboard"
              element={
                <RequireAuth>
                  <TeamLeaderDashboard />
                </RequireAuth>
              }
            />
            <Route
              path="/reports"
              element={
                <RequireAuth>
                  <ReportsHistoryPage />
                </RequireAuth>
              }
            />

            {/* Protected Admin-Only Routes */}
            <Route
              path="/admin"
              element={
                <RequireAdmin>
                  <AdminDashboardPage />
                </RequireAdmin>
              }
            />
            <Route
              path="/admin/users"
              element={
                <RequireAdmin>
                  <AdminUsersPage />
                </RequireAdmin>
              }
            />
            <Route
              path="/admin/shifts"
              element={
                <RequireAdmin>
                  <AdminShiftsTasksPage />
                </RequireAdmin>
              }
            />
            <Route
              path="/admin/reports"
              element={
                <RequireAdmin>
                  <AdminReportsPage />
                </RequireAdmin>
              }
            />
            <Route
              path="/admin/production"
              element={
                <RequireAdmin>
                  <AdminProductionPage />
                </RequireAdmin>
              }
            />

            <Route path="*" element={<HomeRedirect />} />
          </Routes>
        </AuthProvider>
      </ToastProvider>
    </BrowserRouter>
  );
}
