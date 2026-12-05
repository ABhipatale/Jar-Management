import { useState } from 'react';
import { Bike, KeyRound, Pencil, Phone, Plus, UserCheck, UserX } from 'lucide-react';
import api, { errorMessage } from '../api/client';
import { Empty, ErrorBox, Field, Loader, Modal, PageHeader } from '../components/ui';
import { useUi } from '../context/UiContext';
import { t } from '../i18n';
import { money } from '../lib/format';
import { useApi } from '../lib/useApi';

/**
 * The owner's "Delivery boys" screen: add a delivery boy (his mobile number + a password is his login),
 * switch him on / off, change his details or password, and see his work today.
 * Which customers he serves is set in each customer's details.
 */
export default function Staff() {
  const { toast, confirm } = useUi();
  const { data, loading, error, reload } = useApi('/staff');
  const [form, setForm] = useState(null); // null | { id?, name, mobile, password }
  const boys = data?.data || [];

  const setActive = async (b, on) => {
    if (!on && !(await confirm({ message: t('dlv.staff.switchOffConfirm', { name: b.name }), confirmText: t('dlv.staff.switchOffYes'), danger: true }))) return;
    try {
      await api.put(`/staff/${b.id}`, { is_active: on });
      reload();
    } catch (err) {
      toast(errorMessage(err), 'error');
    }
  };

  return (
    <div className="space-y-4">
      <PageHeader
        title={t('dlv.staff.title')}
        subtitle={t('dlv.staff.sub')}
        right={<button className="btn-primary btn-sm" onClick={() => setForm({ name: '', mobile: '', password: '' })}><Plus size={16} /> {t('dlv.staff.add')}</button>}
      />

      <section className="card flex items-start gap-3 !bg-brand-50/60 !p-3.5">
        <Bike size={20} className="mt-0.5 shrink-0 text-brand-700" aria-hidden="true" />
        <div className="min-w-0 text-sm">
          <div className="font-semibold text-ink">{t('dlv.staff.limits')}</div>
          <div className="text-muted">{t('dlv.staff.limitsList')}</div>
        </div>
      </section>

      {error && <ErrorBox message={error} onRetry={reload} />}
      {loading && !data && <Loader rows={3} />}
      {data && boys.length === 0 && (
        <Empty icon={Bike} title={t('dlv.staff.none')}>
          {t('dlv.staff.noneHint')}
        </Empty>
      )}

      <div className="grid grid-cols-1 gap-3">
        {boys.map((b) => (
          <div key={b.id} className={`card !p-4 ${b.is_active ? '' : 'opacity-70'}`}>
            <div className="flex items-start gap-3">
              <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-brand-50 text-[15px] font-semibold text-brand-700">{b.name.charAt(0).toUpperCase()}</span>
              <div className="min-w-0 flex-1">
                <div className="truncate font-semibold text-ink" title={b.name}>{b.name}</div>
                <div className="flex flex-wrap items-center gap-x-2 text-sm text-muted">
                  <span className="inline-flex items-center gap-1 tabular-nums"><Phone size={13} /> {b.mobile}</span>
                  <span aria-hidden="true">·</span>
                  <span>{t('dlv.staff.customersN', { n: b.customers })}</span>
                </div>
              </div>
              <button
                type="button"
                className={`inline-flex shrink-0 items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold ring-1 ring-inset ${b.is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-slate-100 text-slate-600 ring-slate-500/20'}`}
                onClick={() => setActive(b, !b.is_active)}
                aria-pressed={b.is_active}
              >
                {b.is_active ? <UserCheck size={14} /> : <UserX size={14} />} {b.is_active ? t('dlv.staff.on') : t('dlv.staff.off')}
              </button>
            </div>

            <div className="mt-3 grid grid-cols-3 gap-2 rounded-xl bg-surface-2 p-2.5 text-center">
              <div>
                <div className="text-[11px] font-medium text-muted">{t('dlv.staff.today')} · {t('dlv.staff.jarsShort')}</div>
                <div className="text-lg font-semibold tabular-nums text-ink">{b.today.jars_given}</div>
              </div>
              <div>
                <div className="text-[11px] font-medium text-muted">{t('dlv.staff.cashShort')}</div>
                <div className="text-lg font-semibold tabular-nums text-emerald-700">{money(b.today.cash)}</div>
              </div>
              <div>
                <div className="text-[11px] font-medium text-muted">{t('dlv.staff.upiShort')}</div>
                <div className="text-lg font-semibold tabular-nums text-ink">{money(b.today.upi)}</div>
              </div>
            </div>

            <div className="mt-3 flex justify-end gap-2">
              <button className="btn-light btn-sm" onClick={() => setForm({ id: b.id, name: b.name, mobile: b.mobile, password: '' })}>
                <Pencil size={15} /> {t('dlv.staff.edit')}
              </button>
            </div>
          </div>
        ))}
      </div>

      {form && <StaffForm initial={form} onClose={() => setForm(null)} onSaved={() => { setForm(null); reload(); }} />}
    </div>
  );
}

function StaffForm({ initial, onClose, onSaved }) {
  const { toast } = useUi();
  const editing = Boolean(initial.id);
  const [f, setF] = useState(initial);
  const [busy, setBusy] = useState(false);
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });

  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    try {
      const body = { name: f.name, mobile: f.mobile.replace(/\D/g, '').slice(-10) };
      if (f.password) body.password = f.password;
      const { data } = editing ? await api.put(`/staff/${initial.id}`, body) : await api.post('/staff', body);
      toast(data.message);
      onSaved();
    } catch (err) {
      toast(errorMessage(err), 'error');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={editing ? t('dlv.staff.edit') : t('dlv.staff.add')} onClose={onClose}>
      <form onSubmit={save} className="space-y-4">
        <Field label={t('dlv.staff.name')}>
          <input className="input" value={f.name} onChange={set('name')} maxLength={120} required autoFocus />
        </Field>
        <Field label={t('dlv.staff.mobile')}>
          <input className="input tabular-nums" type="tel" inputMode="numeric" value={f.mobile} onChange={set('mobile')} maxLength={16} required />
        </Field>
        <Field label={editing ? t('dlv.staff.newPassword') : t('dlv.staff.password')}>
          <span className="relative block">
            <KeyRound size={16} className="pointer-events-none absolute left-3 top-3.5 text-slate-400" aria-hidden="true" />
            <input className="input pl-9" type="text" autoComplete="off" value={f.password} onChange={set('password')} minLength={6} required={!editing} />
          </span>
        </Field>
        <p className="text-xs leading-relaxed text-muted">{t('dlv.staff.loginHint')}</p>
        <button className="btn-primary w-full" disabled={busy}>{editing ? t('entry.save') : t('dlv.staff.add')}</button>
      </form>
    </Modal>
  );
}
