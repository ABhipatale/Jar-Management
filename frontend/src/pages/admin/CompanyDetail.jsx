import { useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { AlertTriangle, CalendarPlus, Check, Clock, Droplets, ImagePlus, KeyRound, Landmark, LogIn, Mail, Pause, Pencil, Phone, Play, RefreshCw, Trash2, Truck, Users } from 'lucide-react';
import api, { errorMessage } from '../../api/client';
import defaultLogo from '../../assets/logo.png';
import { ErrorBox, Field, Loader, MiniSpin, Modal, PageHeader, Segmented, StatCard, UploadOverlay } from '../../components/ui';
import { useAuth } from '../../context/AuthContext';
import { useUi } from '../../context/UiContext';
import { t } from '../../i18n';
import { fmtDate, today } from '../../lib/format';
import { useApi } from '../../lib/useApi';
import { PlanPill, StatusBadge } from './common';

function addMonths(iso, months) {
  const d = new Date(`${iso}T00:00:00`);
  d.setMonth(d.getMonth() + months);
  return d.toISOString().slice(0, 10);
}

export default function CompanyDetail() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { impersonate } = useAuth();
  const { toast, confirm } = useUi();
  const { data, loading, error, reload, setData } = useApi(`/admin/companies/${id}`);
  const [busy, setBusy] = useState(false);
  const [pwOpen, setPwOpen] = useState(false);
  const [logoBusy, setLogoBusy] = useState(false); // logo upload / remove in progress
  const fileRef = useRef(null);
  const c = data?.data;

  const run = async (fn) => {
    setBusy(true);
    try {
      const { data: res } = await fn();
      if (res?.data) setData({ data: res.data });
      if (res?.message) toast(res.message);
      return res;
    } catch (err) {
      toast(errorMessage(err), 'error');
      return null;
    } finally {
      setBusy(false);
    }
  };

  if (error) return <ErrorBox message={error} onRetry={reload} />;
  if (loading || !c) return <Loader />;

  const name = c.name_mr || c.name;

  const toggle = async () => {
    if (c.status === 'active') {
      const ok = await confirm({ message: t('adm.suspendConfirm', { name }), confirmText: t('adm.suspend'), danger: true });
      if (ok) run(() => api.post(`/admin/companies/${id}/suspend`));
    } else {
      run(() => api.post(`/admin/companies/${id}/activate`));
    }
  };

  // Extends from the current end date (or today if already over / never set).
  const extend = (months) => {
    const from = c.expires_at && c.expires_at > today() ? c.expires_at : today();
    run(() => api.put(`/admin/companies/${id}`, { expires_at: addMonths(from, months) }));
  };

  // Optional features of the business app. Switching one off while bottles / deposit are
  // still out with customers asks first (nothing is deleted, but new entries stop).
  const setFeature = async (key, on) => {
    if (!on) {
      const out = c.outstanding || {};
      const warn =
        key === 'bottles_enabled'
          ? out.bottles > 0 && t('prod.adminOffBottles', { n: out.bottles })
          : out.deposit > 0 && t('prod.adminOffDeposit', { n: out.deposit });
      if (warn && !(await confirm({ message: warn, confirmText: t('prod.adminOffYes'), danger: true }))) return;
    }
    run(() => api.put(`/admin/companies/${id}`, { [key]: on }));
  };

  const uploadLogo = (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('logo', file);
    withLogoBusy(() => api.post(`/admin/companies/${id}/logo`, body));
  };

  const withLogoBusy = async (fn) => {
    setLogoBusy(true);
    try {
      await run(fn);
    } finally {
      setLogoBusy(false);
    }
  };

  const remove = async () => {
    const ok = await confirm({ message: t('adm.deleteConfirm', { name }), confirmText: t('adm.delete'), danger: true });
    if (!ok) return;
    if (await run(() => api.delete(`/admin/companies/${id}`))) navigate('/admin/companies', { replace: true });
  };

  const loginAs = async () => {
    setBusy(true);
    try {
      await impersonate(c.id);
      navigate('/', { replace: true });
    } catch (err) {
      toast(errorMessage(err), 'error');
      setBusy(false);
    }
  };

  return (
    <div className="space-y-4">
      <PageHeader
        title={name}
        subtitle={c.name_mr ? c.name : `/${c.slug}`}
        back="/admin/companies"
        right={
          <Link to={`/admin/companies/${id}/edit`} className="btn-light">
            <Pencil size={16} /> <span className="hidden sm:inline">{t('adm.editCompany')}</span>
          </Link>
        }
      />

      <div className="admin-hero relative overflow-hidden rounded-2xl p-5 text-white shadow-pop">
        <div className="pointer-events-none absolute -right-8 -top-10 h-40 w-40 rounded-full bg-white/10 blur-2xl" aria-hidden="true" />
        <div className="relative flex flex-col gap-4 lg:flex-row lg:items-center">
          <div className="flex min-w-0 flex-1 flex-col gap-4 sm:flex-row sm:items-center">
            <div className="flex min-w-0 items-center gap-3 sm:contents">
              <div className="relative h-14 w-14 shrink-0 overflow-hidden rounded-2xl bg-white shadow-lg ring-4 ring-white/20 sm:h-16 sm:w-16">
                <img src={c.branding?.logo_url || defaultLogo} alt="" className="h-full w-full object-contain p-1" />
                <UploadOverlay busy={logoBusy} compact />
              </div>
              {/* Phone: badges next to the logo; larger screens: above the details. */}
              <div className="flex min-w-0 flex-wrap items-center gap-2 sm:hidden">
                <StatusBadge company={c} />
                <PlanPill company={c} />
              </div>
            </div>
            <div className="min-w-0 flex-1 space-y-2">
              <div className="hidden flex-wrap items-center gap-2 sm:flex">
                <StatusBadge company={c} />
                <PlanPill company={c} />
              </div>
              <dl className="grid grid-cols-3 gap-2 rounded-xl bg-white/10 p-2.5 text-sm ring-1 ring-white/15 sm:max-w-md">
                {[
                  [t('adm.plan'), c.plan || '—'],
                  [t('adm.expires'), c.expires_at ? fmtDate(c.expires_at) : t('adm.noExpiry')],
                  [t('adm.created'), fmtDate(c.created_at)],
                ].map(([label, value]) => (
                  <div key={label} className="min-w-0">
                    <dt className="truncate text-[11px] font-medium text-white/70">{label}</dt>
                    <dd className="truncate font-semibold tabular-nums text-white">{value}</dd>
                  </div>
                ))}
              </dl>
            </div>
          </div>
          <button
            className="btn-on-hero w-full lg:w-auto"
            onClick={loginAs}
            disabled={busy || c.status !== 'active' || c.expired}
          >
            <LogIn size={18} /> {t('adm.loginAs')}
          </button>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <StatCard label={t('adm.customers')} value={c.customers} icon={Users} tone="blue" />
        <StatCard label={t('adm.entries')} value={c.jar_entries} icon={CalendarPlus} tone="green" />
        <StatCard label={t('adm.users')} value={c.users} icon={KeyRound} tone="purple" />
        <StatCard label={t('adm.lastActivity')} value={c.last_activity_at ? fmtDate(c.last_activity_at.slice(0, 10)) : t('adm.never')} icon={CalendarPlus} tone="slate" />
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <section className="card space-y-3">
          <h2 className="font-semibold text-ink">{t('adm.owner')}</h2>
          {c.owner && (
            <div className="space-y-1.5 text-sm">
              <div className="font-medium text-ink">{c.owner.name}</div>
              <a href={`mailto:${c.owner.email}`} className="flex items-center gap-2 text-muted hover:text-ink">
                <Mail size={15} /> {c.owner.email}
              </a>
              {c.owner.mobile && (
                <a href={`tel:${c.owner.mobile}`} className="flex items-center gap-2 text-muted hover:text-ink">
                  <Phone size={15} /> {c.owner.mobile}
                </a>
              )}
            </div>
          )}
          <button className="btn-light" onClick={() => setPwOpen(true)} disabled={busy}>
            <KeyRound size={16} /> {t('adm.resetPassword')}
          </button>
          <p className="text-xs text-muted">{t('adm.loginAsHint')}</p>
        </section>

        <section className="card space-y-3">
          <h2 className="font-semibold text-ink">{t('adm.section.plan')}</h2>
          <div className="grid grid-cols-2 gap-2">
            <button className="btn-light" onClick={() => extend(1)} disabled={busy}>
              <CalendarPlus size={16} /> {t('adm.extendMonth')}
            </button>
            <button className="btn-light" onClick={() => extend(12)} disabled={busy}>
              <CalendarPlus size={16} /> {t('adm.extendYear')}
            </button>
          </div>
          <button className={`w-full ${c.status === 'active' ? 'btn-light text-red-600' : 'btn-primary'}`} onClick={toggle} disabled={busy}>
            {c.status === 'active' ? <Pause size={16} /> : <Play size={16} />}
            {c.status === 'active' ? t('adm.suspend') : t('adm.activate')}
          </button>
        </section>

        <section className="card space-y-3">
          <h2 className="font-semibold text-ink">{t('prod.adminFeatures')}</h2>
          <p className="text-sm text-muted">{t('prod.adminFeaturesHint')}</p>
          {[
            ['bottles_enabled', Droplets, t('prod.adminBottles'), t('prod.adminBottlesHint')],
            ['deposit_enabled', Landmark, t('prod.adminDeposit'), t('prod.adminDepositHint')],
            ['routes_enabled', Truck, t('route.adminFeature'), t('route.adminFeatureHint')],
            ['temporary_enabled', Clock, t('cust.adminTemp'), t('cust.adminTempHint')],
          ].map(([key, Icon, label, hint]) => (
            <label key={key} className="flex cursor-pointer items-start gap-3 rounded-lg bg-surface-2 px-3.5 py-3 ring-1 ring-line">
              <input type="checkbox" className="mt-0.5 h-5 w-5 shrink-0 accent-brand-700" checked={Boolean(c[key])} disabled={busy} onChange={(e) => setFeature(key, e.target.checked)} />
              <Icon size={18} className="mt-0.5 shrink-0 text-muted" aria-hidden="true" />
              <span className="min-w-0 flex-1">
                <span className="flex items-center justify-between gap-2 text-sm font-medium text-ink">
                  {label}
                  <span className={`text-xs font-semibold ${c[key] ? 'text-emerald-700' : 'text-muted'}`}>{c[key] ? t('prod.on') : t('prod.off')}</span>
                </span>
                <span className="block text-xs text-muted">{hint}</span>
              </span>
            </label>
          ))}
          <div className="border-t border-line pt-3">
            <Field group label={t('adm.defaultPay')} hint={t('adm.defaultPayHint')}>
              <Segmented
                size="sm"
                value={c.default_payment === 'udhari' ? 'udhari' : 'cash'}
                onChange={(v) => v !== c.default_payment && !busy && run(() => api.put(`/admin/companies/${id}`, { default_payment: v }))}
                options={[
                  { value: 'cash', label: t('entry.payCash') },
                  { value: 'udhari', label: t('entry.payUdhari'), activeClass: 'bg-amber-500 text-white shadow-soft' },
                ]}
              />
            </Field>
          </div>
        </section>

        <section className="card space-y-3">
          <h2 className="font-semibold text-ink">{t('adm.logo')}</h2>
          <p className="text-sm text-muted">{t('adm.logoHint')}</p>
          <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={uploadLogo} />
          <div className="flex flex-wrap gap-2">
            <button className="btn-light" onClick={() => fileRef.current?.click()} disabled={busy}>
              {logoBusy ? <MiniSpin /> : <ImagePlus size={16} />} {logoBusy ? t('common.uploading') : c.branding?.logo_url ? t('adm.changeLogo') : t('adm.uploadLogo')}
            </button>
            {c.branding?.logo_url && (
              <button className="btn-light text-red-600" onClick={() => withLogoBusy(() => api.delete(`/admin/companies/${id}/logo`))} disabled={busy}>
                <Trash2 size={16} /> {t('adm.removeLogo')}
              </button>
            )}
          </div>
        </section>

        <section className="card space-y-3">
          <h2 className="font-semibold text-red-600">{t('adm.delete')}</h2>
          <p className="text-sm text-muted">{t('adm.deleteConfirm', { name })}</p>
          <button className="btn-light text-red-600" onClick={remove} disabled={busy}>
            <Trash2 size={16} /> {t('adm.delete')}
          </button>
        </section>
      </div>

      {c.payment_reviews?.length > 0 && (
        <section className="card !p-0 ring-amber-200">
          <h2 className="flex items-center gap-2 border-b border-line px-4 py-3 font-semibold text-amber-800">
            <AlertTriangle size={17} /> {t('adm.payReview')}
          </h2>
          <ul className="divide-y divide-line">
            {c.payment_reviews.map((o) => (
              <li key={o.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                <div className="min-w-0 flex-1">
                  <div className="font-medium text-ink">{o.note}</div>
                  <div className="truncate text-xs text-muted">
                    {fmtDate(o.date)} · {o.order_id}
                    {o.payment_id ? ` · ${o.payment_id}` : ''} · {o.status}
                  </div>
                </div>
                <div className="flex items-center gap-3">
                  <span className="font-semibold tabular-nums text-ink">₹{o.amount}</span>
                  <button
                    type="button"
                    className="btn-light !py-1.5 !text-xs"
                    onClick={() => run(() => api.post(`/admin/companies/${id}/billing-orders/${o.id}/resolve`))}
                    disabled={busy}
                  >
                    <Check size={14} /> {t('adm.resolvePay')}
                  </button>
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      <div className="flex justify-end">
        <button className="btn-light" onClick={() => run(() => api.post(`/admin/companies/${id}/billing-check`))} disabled={busy}>
          <RefreshCw size={16} /> {t('adm.checkPay')}
        </button>
      </div>

      {c.payments?.length > 0 && (
        <section className="card !p-0">
          <h2 className="border-b border-line px-4 py-3 font-semibold text-ink">{t('bill.history')}</h2>
          <ul className="divide-y divide-line">
            {c.payments.map((p) => (
              <li key={p.id} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                <div className="min-w-0">
                  <div className="font-medium text-ink">
                    {p.plan}{' '}
                    <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${p.mode === 'offline' ? 'bg-amber-50 text-amber-700' : 'bg-emerald-50 text-emerald-700'}`}>
                      {p.mode === 'offline' ? t('adm.off.badge') : t('adm.on.badge')}
                    </span>
                  </div>
                  <div className="truncate text-xs text-muted">
                    {fmtDate(p.date)} · {t('bill.validTill', { date: fmtDate(p.period_end) })} · {p.mode === 'offline' ? [t(`adm.off.m.${p.method}`), p.note].filter(Boolean).join(' · ') : p.razorpay_payment_id}
                  </div>
                </div>
                <div className="text-right">
                  <div className={`font-semibold tabular-nums ${p.status === 'refunded' ? 'text-muted line-through' : 'text-ink'}`}>₹{p.amount}</div>
                  {p.refunded_amount > 0 && (
                    <div className="text-xs font-semibold text-amber-700">
                      {p.status === 'refunded' ? t('bill.refunded') : t('bill.refundedPart', { amount: `₹${p.refunded_amount}` })}
                    </div>
                  )}
                </div>
              </li>
            ))}
          </ul>
        </section>
      )}

      {pwOpen && <ResetPassword id={id} onClose={() => setPwOpen(false)} />}
    </div>
  );
}

function ResetPassword({ id, onClose }) {
  const { toast } = useUi();
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      const { data } = await api.post(`/admin/companies/${id}/owner-password`, { password });
      toast(data.message);
      onClose();
    } catch (err) {
      setError(errorMessage(err));
      setBusy(false);
    }
  };

  return (
    <Modal title={t('adm.resetPassword')} description={t('adm.resetHint')} onClose={onClose}>
      <form onSubmit={submit} className="space-y-4">
        <Field label={t('adm.newPassword')}>
          <input className="input" type="text" value={password} onChange={(e) => setPassword(e.target.value)} minLength={6} required autoFocus autoComplete="new-password" />
        </Field>
        {error && <ErrorBox message={error} />}
        <button className="btn-primary w-full" disabled={busy}>
          <KeyRound size={16} /> {t('adm.save')}
        </button>
      </form>
    </Modal>
  );
}
