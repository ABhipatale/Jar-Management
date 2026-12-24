import { useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { BadgeCheck, Clock, Plus, Save } from 'lucide-react';
import api, { errorMessage } from '../../api/client';
import { ErrorBox, Field, Loader, PageHeader, Segmented } from '../../components/ui';
import { useUi } from '../../context/UiContext';
import { t } from '../../i18n';
import PlacesModal from './PaymentPlaces';
import { useApi } from '../../lib/useApi';

const EMPTY = {
  name: '', name_mr: '', short_name: '', slug: '', locale: 'mr', plan_id: '', expires_at: '',
  owner_name: '', owner_email: '', owner_mobile: '', owner_password: '',
  payment: 'pending', // new companies: choose and pay a plan on first login
};
const METHODS = ['cash', 'upi', 'bank', 'cheque', 'other'];

/** Register a company (with its owner login) or edit an existing one. */
export default function CompanyForm() {
  const { id } = useParams();
  const editing = Boolean(id);
  const navigate = useNavigate();
  const { toast } = useUi();
  const [form, setForm] = useState(EMPTY);
  const [loading, setLoading] = useState(editing);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [offline, setOffline] = useState(null); // { amount, method, note } when money was received offline
  const plans = useApi('/admin/plans').data?.data || [];
  const placesApi = useApi('/admin/payment-places');
  const places = (placesApi.data?.data || []).filter((p) => p.is_active);
  const [managePlaces, setManagePlaces] = useState(false);

  useEffect(() => {
    if (!editing) return;
    api.get(`/admin/companies/${id}`).then(
      ({ data }) => {
        const c = data.data;
        setForm({
          ...EMPTY,
          ...Object.fromEntries(Object.entries(c).map(([k, v]) => [k, v ?? ''])),
          owner_name: c.owner?.name || '', owner_email: c.owner?.email || '', owner_mobile: c.owner?.mobile || '',
        });
        setLoading(false);
      },
      (err) => {
        setError(errorMessage(err));
        setLoading(false);
      }
    );
  }, [editing, id]);

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    const company = {
      name: form.name, name_mr: form.name_mr || null, short_name: form.short_name || null, slug: form.slug || null,
      locale: form.locale, plan_id: form.plan_id ? Number(form.plan_id) : null, expires_at: form.expires_at || null,
      offline_payment: offline && form.plan_id && (editing || form.payment === 'paid') ? { ...offline, amount: Number(offline.amount), place_id: offline.place_id ? Number(offline.place_id) : null } : undefined,
    };
    try {
      const owner = { owner_name: form.owner_name, owner_email: form.owner_email, owner_mobile: form.owner_mobile || null };
      const { data } = editing
        ? await api.put(`/admin/companies/${id}`, { ...company, ...owner })
        : await api.post('/admin/companies', {
            ...company,
            owner_name: form.owner_name, owner_email: form.owner_email,
            owner_mobile: form.owner_mobile || null, owner_password: form.owner_password,
            payment: form.payment,
          });
      toast(data.message);
      navigate(`/admin/companies/${data.data.id}`, { replace: true });
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  if (loading) return <Loader />;

  return (
    <form onSubmit={submit} className="mx-auto max-w-2xl space-y-4">
      <PageHeader title={editing ? t('adm.editCompany') : t('adm.newCompany')} back={editing ? `/admin/companies/${id}` : '/admin/companies'} />

      <section className="card space-y-4">
        <h2 className="font-semibold text-ink">{t('adm.section.company')}</h2>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label={t('adm.f.name')}>
            <input className="input" value={form.name} onChange={set('name')} required maxLength={120} />
          </Field>
          <Field label={t('adm.f.nameMr')}>
            <input className="input" value={form.name_mr} onChange={set('name_mr')} maxLength={120} />
          </Field>
          <Field label={t('adm.f.shortName')} hint={t('adm.f.shortNameHint')}>
            <input className="input" value={form.short_name} onChange={set('short_name')} maxLength={40} />
          </Field>
          <Field label={t('adm.f.slug')} hint={t('adm.f.slugHint')}>
            <input className="input" value={form.slug} onChange={set('slug')} maxLength={60} pattern="[A-Za-z0-9_-]*" autoCapitalize="none" />
          </Field>
        </div>
        <Field label={t('adm.f.locale')} group>
          <Segmented
            size="sm"
            value={form.locale}
            onChange={(v) => setForm((f) => ({ ...f, locale: v }))}
            options={[{ value: 'mr', label: 'मराठी' }, { value: 'en', label: 'English' }]}
          />
        </Field>
      </section>

      <section className="card space-y-4">
          <h2 className="font-semibold text-ink">{t('adm.section.owner')}</h2>
          {editing && <p className="-mt-2 text-xs text-muted">{t('adm.ownerEditHint')}</p>}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Field label={t('adm.f.ownerName')}>
              <input className="input" value={form.owner_name} onChange={set('owner_name')} required maxLength={120} />
            </Field>
            <Field label={t('adm.f.ownerMobile')}>
              <input className="input" value={form.owner_mobile} onChange={set('owner_mobile')} inputMode="numeric" maxLength={10} pattern="[6-9][0-9]{9}" />
            </Field>
            <Field label={t('adm.f.ownerEmail')}>
              <input className="input" type="email" value={form.owner_email} onChange={set('owner_email')} required autoCapitalize="none" />
            </Field>
            {!editing && (
              <Field label={t('adm.f.ownerPassword')}>
                <input className="input" type="text" value={form.owner_password} onChange={set('owner_password')} required minLength={6} autoComplete="new-password" />
              </Field>
            )}
          </div>
      </section>

      <section className="card space-y-4">
        <h2 className="font-semibold text-ink">{t('adm.section.plan')}</h2>
        {!editing && (
          <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2" role="radiogroup" aria-label={t('adm.pay.title')}>
            {[
              { v: 'pending', icon: Clock, title: t('adm.pay.pending'), hint: t('adm.pay.pendingHint') },
              { v: 'paid', icon: BadgeCheck, title: t('adm.pay.paid'), hint: t('adm.pay.paidHint') },
            ].map((o) => {
              const on = form.payment === o.v;
              return (
                <button
                  key={o.v}
                  type="button"
                  role="radio"
                  aria-checked={on}
                  onClick={() => setForm((f) => ({ ...f, payment: o.v }))}
                  className={`flex items-start gap-3 rounded-xl p-3.5 text-left transition ${on ? 'bg-brand-50 ring-2 ring-brand-500' : 'bg-surface ring-1 ring-line hover:bg-surface-2'}`}
                >
                  <span className={`grid h-9 w-9 shrink-0 place-items-center rounded-lg ${on ? 'bg-brand-600 text-white' : 'bg-surface-2 text-muted'}`}>
                    <o.icon size={18} aria-hidden="true" />
                  </span>
                  <span className="min-w-0">
                    <span className="block text-sm font-semibold text-ink">{o.title}</span>
                    <span className="mt-0.5 block text-xs text-muted">{o.hint}</span>
                  </span>
                </button>
              );
            })}
          </div>
        )}
        {(editing || form.payment === 'paid') && (
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <Field label={t('adm.f.plan')}>
            <select className="input" value={form.plan_id} onChange={set('plan_id')}>
              <option value="">—</option>
              {plans.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.name} · ₹{p.price}/{p.interval === 'year' ? t('bill.year') : t('bill.month')}
                </option>
              ))}
            </select>
          </Field>
          <Field label={t('adm.f.expires')} hint={editing ? t('adm.f.expiresHint') : t('adm.pay.dateHint')}>
            <input className="input" type="date" value={form.expires_at} onChange={set('expires_at')} />
          </Field>
        </div>
        )}
        {(editing || form.payment === 'paid') && (
          <div className="space-y-3 rounded-xl bg-surface p-3.5 ring-1 ring-line">
            <label className="flex items-center gap-2.5 text-sm font-semibold text-ink">
              <input
                type="checkbox"
                checked={!!offline}
                disabled={!form.plan_id}
                onChange={(e) => setOffline(e.target.checked ? { amount: plans.find((p) => String(p.id) === String(form.plan_id))?.price ?? '', method: 'cash', place_id: places[0]?.id ?? '', note: '' } : null)}
              />
              {t('adm.off.title')}
            </label>
            <p className="text-xs text-muted">{form.plan_id ? t('adm.off.hint') : t('adm.off.pickPlan')}</p>
            {offline && form.plan_id && (
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <Field label={t('adm.off.amount')}>
                  <input className="input" type="number" min="0" step="0.01" inputMode="decimal" required value={offline.amount} onChange={(e) => setOffline({ ...offline, amount: e.target.value })} />
                </Field>
                <div className="sm:col-span-2">
                  <Field label={t('adm.place.pick')} hint={t('adm.place.pickHint')}>
                    <div className="flex gap-2">
                      <select className="input min-w-0 flex-1" required value={offline.place_id} onChange={(e) => setOffline({ ...offline, place_id: e.target.value })}>
                        <option value="">{t('adm.place.choose')}</option>
                        {places.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                      </select>
                      <button type="button" className="btn-light shrink-0" onClick={() => setManagePlaces(true)}>
                        <Plus size={16} /> {t('adm.place.newShort')}
                      </button>
                    </div>
                  </Field>
                </div>
                <Field label={t('adm.off.method')}>
                  <select className="input" value={offline.method} onChange={(e) => setOffline({ ...offline, method: e.target.value })}>
                    {METHODS.map((m) => <option key={m} value={m}>{t(`adm.off.m.${m}`)}</option>)}
                  </select>
                </Field>
                <div className="sm:col-span-2">
                  <Field label={t('adm.off.note')}>
                    <input className="input" value={offline.note} maxLength={255} onChange={(e) => setOffline({ ...offline, note: e.target.value })} />
                  </Field>
                </div>
              </div>
            )}
          </div>
        )}
      </section>

      {managePlaces && (
        <PlacesModal
          onClose={() => setManagePlaces(false)}
          onChanged={placesApi.reload}
        />
      )}

      {error && <ErrorBox message={error} />}

      <button className="btn-primary w-full py-3.5 text-base sm:w-auto sm:px-8" disabled={busy}>
        <Save size={18} /> {editing ? t('adm.save') : t('adm.create')}
      </button>
    </form>
  );
}
