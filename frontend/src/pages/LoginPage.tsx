import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import {
  AlertCircle,
  CheckCircle2,
  Eye,
  EyeOff,
  KeyRound,
  Lock,
  ShieldCheck,
  User as UserIcon,
  X,
} from 'lucide-react';
import { api, ApiError } from '../api/client';
import { BrandLogo } from '../components/BrandLogo';
import { useAuth } from '../context/AuthContext';
import { useToast } from '../context/ToastContext';

export function LoginPage() {
  const { login } = useAuth();
  const { toast } = useToast();
  const navigate = useNavigate();

  const [identifier, setIdentifier] = useState('');
  const [password, setPassword] = useState('');
  const [remember, setRemember] = useState(true);
  const [showPassword, setShowPassword] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  // Forgot Password modal state
  const [forgotOpen, setForgotOpen] = useState(false);
  const [forgotIdentifier, setForgotIdentifier] = useState('');
  const [forgotSubmitting, setForgotSubmitting] = useState(false);
  const [forgotResponse, setForgotResponse] = useState<string | null>(null);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setErrorMessage(null);

    if (!identifier.trim() || !password) {
      setErrorMessage('يرجى إدخال اسم المستخدم أو البريد الإلكتروني وكلمة المرور.');
      return;
    }

    setSubmitting(true);
    try {
      const user = await login(identifier.trim(), password, remember);
      toast(`مرحباً بك، ${user.name}`, 'success');
      navigate(user.role === 'admin' ? '/admin' : '/dashboard', { replace: true });
    } catch (err) {
      if (err instanceof ApiError) {
        setErrorMessage(err.message);
      } else {
        setErrorMessage('تعذر الاتصال بالخادم. يرجى المحاولة مرة أخرى.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  const handleForgotSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!forgotIdentifier.trim()) return;

    setForgotSubmitting(true);
    setForgotResponse(null);
    try {
      const res = await api.forgotPassword(forgotIdentifier.trim());
      setForgotResponse(res.message);
    } catch (err) {
      setForgotResponse(
        err instanceof ApiError
          ? err.message
          : 'حدث خطأ أثناء إرسال الطلب. يرجى التواصل مباشرة مع مدير النظام.'
      );
    } finally {
      setForgotSubmitting(false);
    }
  };

  return (
    <div className="grid min-h-screen bg-[#f4f6f9] lg:grid-cols-12">
      {/* Right Branded Corporate Panel (RTL start side) */}
      <div className="relative hidden flex-col justify-between overflow-hidden bg-navy-900 p-10 text-white lg:col-span-5 lg:flex xl:p-14">
        <div className="pointer-events-none absolute -left-24 -top-24 h-80 w-80 rounded-full bg-blue-500/15 blur-3xl" />
        <div className="pointer-events-none absolute -bottom-24 -right-24 h-80 w-80 rounded-full bg-sky-400/10 blur-3xl" />

        <div className="relative z-10">
          <BrandLogo variant="light" />
        </div>

        <div className="relative z-10 space-y-6">
          <div className="inline-flex items-center gap-2 rounded-full bg-white/10 px-3.5 py-1.5 text-xs font-semibold text-blue-200 ring-1 ring-white/15">
            <ShieldCheck className="h-4 w-4 text-sky-300" />
            <span>بوابة التشغيل الداخلية – للمسؤولين المصرح لهم فقط</span>
          </div>

          <h1 className="text-3xl font-extrabold leading-snug text-white">
            نظام إدارة الشيفتات
            <br />
            <span className="text-sky-300">والمهام اليومية</span>
          </h1>

          <p className="max-w-md text-sm leading-7 text-blue-100/90">
            منصة رقمية متكاملة لاستبدال قوائم المتابعة الورقية بمتابعة فورية لمهام الشيفت
            الصباحي والمسائي والليلي، مع إنشاء تلقائي لتقرير العمل اليومي ومشاركته مباشرة عبر
            WhatsApp.
          </p>

          <div className="grid grid-cols-3 gap-3 pt-2">
            <div className="rounded-xl border border-white/10 bg-white/5 p-3">
              <p className="text-xs text-blue-200">الشيفت الصباحي</p>
              <p className="mt-1 text-xs font-bold text-white">08:00 ص – 04:00 م</p>
            </div>
            <div className="rounded-xl border border-white/10 bg-white/5 p-3">
              <p className="text-xs text-blue-200">الشيفت المسائي</p>
              <p className="mt-1 text-xs font-bold text-white">04:00 م – 10:00 م</p>
            </div>
            <div className="rounded-xl border border-white/10 bg-white/5 p-3">
              <p className="text-xs text-blue-200">الشيفت الليلي</p>
              <p className="mt-1 text-xs font-bold text-white">12:00 ص – 08:00 ص</p>
            </div>
          </div>
        </div>

        <div className="relative z-10 border-t border-white/10 pt-5 text-xs text-blue-200/80">
          © {new Date().getFullYear()} Engineering Tracks • جميع الحقوق محفوظة
        </div>
      </div>

      {/* Left Login Form Area */}
      <div className="flex flex-col items-center justify-center p-6 sm:p-10 lg:col-span-7">
        <div className="w-full max-w-md">
          <div className="mb-8 flex justify-center lg:hidden">
            <BrandLogo variant="dark" />
          </div>

          <div className="rounded-2xl border border-slate-200/90 bg-white p-7 shadow-sm sm:p-9">
            <div className="mb-7">
              <h2 className="text-2xl font-extrabold text-navy-900">تسجيل الدخول</h2>
              <p className="mt-1.5 text-sm text-slate-500">
                أدخل بيانات الحساب الصادرة من مدير النظام للوصول إلى لوحة الشيفت الخاصة بك.
              </p>
            </div>

            {errorMessage && (
              <div className="mb-5 flex items-start gap-2.5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-red-600" />
                <span>{errorMessage}</span>
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-5">
              <div>
                <label
                  htmlFor="login-identifier"
                  className="mb-1.5 block text-sm font-semibold text-slate-700"
                >
                  اسم المستخدم أو البريد الإلكتروني
                </label>
                <div className="relative">
                  <UserIcon className="pointer-events-none absolute right-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                  <input
                    id="login-identifier"
                    type="text"
                    autoComplete="username"
                    value={identifier}
                    onChange={(e) => setIdentifier(e.target.value)}
                    placeholder="مثال: morning_lead أو name@engineeringtracks.com"
                    className="w-full rounded-xl border border-slate-300 bg-white py-2.5 pl-4 pr-10 text-sm text-slate-900 outline-none transition focus:border-navy-700 focus:ring-2 focus:ring-navy-700/15"
                    required
                  />
                </div>
              </div>

              <div>
                <label
                  htmlFor="login-password"
                  className="mb-1.5 block text-sm font-semibold text-slate-700"
                >
                  كلمة المرور
                </label>
                <div className="relative">
                  <Lock className="pointer-events-none absolute right-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                  <input
                    id="login-password"
                    type={showPassword ? 'text' : 'password'}
                    autoComplete="current-password"
                    value={password}
                    onChange={(e) => setPassword(e.target.value)}
                    placeholder="أدخل كلمة المرور"
                    className="w-full rounded-xl border border-slate-300 bg-white py-2.5 pl-11 pr-10 text-sm text-slate-900 outline-none transition focus:border-navy-700 focus:ring-2 focus:ring-navy-700/15"
                    required
                  />
                  <button
                    type="button"
                    onClick={() => setShowPassword((v) => !v)}
                    className="absolute left-3 top-1/2 -translate-y-1/2 rounded p-1 text-slate-400 hover:text-slate-600"
                    aria-label={showPassword ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور'}
                  >
                    {showPassword ? (
                      <EyeOff className="h-4 w-4" />
                    ) : (
                      <Eye className="h-4 w-4" />
                    )}
                  </button>
                </div>
              </div>

              <div className="flex items-center justify-between text-sm">
                <label className="flex cursor-pointer items-center gap-2 text-slate-600 select-none">
                  <input
                    type="checkbox"
                    checked={remember}
                    onChange={(e) => setRemember(e.target.checked)}
                    className="h-4 w-4 rounded border-slate-300 text-navy-900 focus:ring-navy-700"
                  />
                  <span>تذكرني</span>
                </label>

                <button
                  type="button"
                  onClick={() => {
                    setForgotIdentifier(identifier);
                    setForgotResponse(null);
                    setForgotOpen(true);
                  }}
                  className="font-semibold text-navy-700 hover:text-navy-900 hover:underline"
                >
                  نسيت كلمة المرور؟
                </button>
              </div>

              <button
                type="submit"
                disabled={submitting}
                className="flex w-full items-center justify-center gap-2 rounded-xl bg-navy-900 px-4 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-navy-800 disabled:cursor-not-allowed disabled:opacity-60"
              >
                {submitting ? 'جاري التحقق من البيانات...' : 'دخول إلى لوحة التحكم'}
              </button>
            </form>

            <div className="mt-6 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs leading-6 text-slate-600">
              <strong className="font-bold text-navy-900">ملاحظة أمنية:</strong> إنشاء الحسابات
              وتعديل صلاحيات الشيفتات يتم حصرياً عبر مدير النظام ولا يتوفر تسجيل عام.
            </div>
          </div>
        </div>
      </div>

      {/* Forgot Password Modal */}
      {forgotOpen && (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-[2px]"
          onClick={() => setForgotOpen(false)}
        >
          <div
            className="w-full max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="mb-4 flex items-center justify-between">
              <div className="flex items-center gap-2">
                <div className="flex h-9 w-9 items-center justify-center rounded-xl bg-navy-100 text-navy-900">
                  <KeyRound className="h-5 w-5" />
                </div>
                <h3 className="text-base font-bold text-navy-900">استعادة كلمة المرور</h3>
              </div>
              <button
                type="button"
                onClick={() => setForgotOpen(false)}
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            {forgotResponse ? (
              <div className="space-y-4">
                <div className="flex items-start gap-2.5 rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm leading-6 text-emerald-900">
                  <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" />
                  <span>{forgotResponse}</span>
                </div>
                <button
                  type="button"
                  onClick={() => setForgotOpen(false)}
                  className="w-full rounded-xl bg-navy-900 py-2.5 text-sm font-bold text-white hover:bg-navy-800"
                >
                  العودة لتسجيل الدخول
                </button>
              </div>
            ) : (
              <form onSubmit={handleForgotSubmit} className="space-y-4">
                <p className="text-sm leading-6 text-slate-600">
                  أدخل اسم المستخدم أو البريد الإلكتروني لتسجيل طلب إعادة تعيين كلمة المرور لدى
                  مدير النظام.
                </p>
                <input
                  type="text"
                  value={forgotIdentifier}
                  onChange={(e) => setForgotIdentifier(e.target.value)}
                  placeholder="اسم المستخدم أو البريد الإلكتروني"
                  className="w-full rounded-xl border border-slate-300 px-3.5 py-2.5 text-sm outline-none focus:border-navy-700 focus:ring-2 focus:ring-navy-700/15"
                  required
                />
                <div className="flex items-center justify-end gap-2">
                  <button
                    type="button"
                    onClick={() => setForgotOpen(false)}
                    className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
                  >
                    إلغاء
                  </button>
                  <button
                    type="submit"
                    disabled={forgotSubmitting}
                    className="rounded-xl bg-navy-900 px-4 py-2 text-sm font-bold text-white hover:bg-navy-800 disabled:opacity-60"
                  >
                    {forgotSubmitting ? 'جاري الإرسال...' : 'إرسال الطلب'}
                  </button>
                </div>
              </form>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
