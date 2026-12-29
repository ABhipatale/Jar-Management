import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import api, { errorMessage } from '../api/client';
import { AlertTriangle, ArrowRight, Clock, Droplets, IndianRupee, MapPin, Phone, Save, User, UserCheck, UserPlus, Users } from 'lucide-react';
import ContactButton from '../components/ContactButton';
import DeliveryScheduleFields, { ROUTE_DEFAULTS, routeFromCustomer, routeProblem, routeToApi } from '../components/DeliveryScheduleFields';
import { Field, Loader, PageHeader, Segmented } from '../components/ui';
import { useSettings } from '../context/SettingsContext';
import { useApi } from '../lib/useApi';
import { useUi } from '../context/UiContext';
import { t } from '../i18n';
import { normalizeMobile } from '../lib/contacts';
import { num } from '../lib/format';
import { BOTTLE, JAR, defaultRate, features, productName } from '../lib/products';

/** Another EasyJar customer (this company only) with exactly this mobile, or null. */
async function findByMobile(mobile, exceptId) {
  if (!mobile) return null;
  const { data } = await api.get('/customers', { params: { search: mobile } });
  return data.data.find((c) => normalizeMobile(c.mobile) === mobile && c.id !== Number(exceptId)) || null;
}

/** Where to go after saving: ?return=/entry?type=given → /entry?type=given&customer=<id>. */
function returnTo(ret, id) {
  if (!ret || !ret.startsWith('/') || ret.startsWith('//')) return null;
  const u = new URL(ret, window.location.origin);
  u.searchParams.set('customer', id);
  return u.pathname + u.search;
}

/** Label with a red required marker (existing labels end with " *"). */
const req = (key) => (
  <>
    {t(key).replace(/\s*\*\s*$/, '')} <span className="text-red-600" aria-hidden="true">*</span>
  </>
);

/** Input with a leading Lucide icon. */
function WithIcon({ icon: I, children }) {
  return (
    <span className="relative block">
      <I size={17} className="pointer-events-none absolute left-3 top-3.5 text-slate-400" aria-hidden="true" />
      {children}
    </span>
  );
}

/** "Delivery boy" on the customer: who serves this customer (empty = any delivery boy). Shown when delivery logins are on. */
function DeliveryBoyField({ value, onChange }) {
  const { data } = useApi('/staff');
  const boys = (data?.data || []).filter((b) => b.is_active || b.id === value);
  if (boys.length === 0) return null;
  return (
    <Field label={t('dlv.cust.field')} hint={t('dlv.cust.hint')}>
      <select className="input" value={value ?? ''} onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}>
        <option value="">{t('dlv.cust.anyone')}</option>
        {boys.map((b) => (
          <option key={b.id} value={b.id}>{b.name} · {b.mobile}</option>
        ))}
      </select>
    </Field>
  );
}

export default function CustomerForm() {
  const { id } = useParams();
  const editing = Boolean(id);
  const navigate = useNavigate();
  const { toast, confirm } = useUi();
  const [params] = useSearchParams();
  // "Add as new customer" from a contact picked elsewhere pre-fills name + mobile.
  const [form, setForm] = useState(() => ({ name: params.get('name') || '', mobile: params.get('mobile') || '', address: '', delivery_user_id: null, status: 'active', opening_balance: '', opening_jars: '', opening_bottles: '' }));
  // What the customer takes and their special rates (the jar rate always; bottle / deposit only when switched on).
  const { settings } = useSettings();
  const feat = features(settings);
  const [items, setItems] = useState({ takes_jar: true, takes_bottle: false, jar_rate: '', bottle_rate: '', no_deposit: false });
  // Daily delivery route (only when routes are switched on for the company).
  const [route, setRoute] = useState(ROUTE_DEFAULTS);
  // Permanent (regular) or temporary (walk-in / one-time). A new customer starts as the owner's Settings choice.
  // The choice is offered only when the super admin switched the feature on, and only when adding from the
  // "+" next to the customer search (?quick=1). The "Add customer" button always adds a permanent customer.
  const quick = Boolean(params.get('quick'));
  const startsTemporary = !editing && feat.temporary && quick && settings?.new_customer_type === 'temporary';
  const [temporary, setTemporary] = useState(startsTemporary);
  const [temporaryOrig, setTemporaryOrig] = useState(false);
  const typeTouched = useRef(false);
  useEffect(() => {
    if (!editing && !typeTouched.current) setTemporary(startsTemporary);
  }, [editing, startsTemporary]);
  // Editing: shown for a temporary customer (so it can be made permanent).
  const showType = feat.temporary && (editing ? temporaryOrig : quick);
  const [oldAdvance, setOldAdvance] = useState(false); // imported with an advance: the old balance is below zero
  const [dup, setDup] = useState(null); // existing customer with the same mobile
  const [mismatch, setMismatch] = useState(false); // picked contact doesn't have the typed number
  const [loading, setLoading] = useState(editing);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!editing) return;
    api
      .get(`/customers/${id}`)
      .then(({ data }) => {
        const c = data.data;
        setForm({ name: c.name, mobile: c.mobile, address: c.address || '', delivery_user_id: c.delivery_user_id ?? null, status: c.status,
          opening_balance: c.opening_balance ? String(c.opening_balance) : '',
          opening_jars: c.opening_jars ? String(c.opening_jars) : '',
          opening_bottles: c.opening_bottles ? String(c.opening_bottles) : '',
        });
        setOldAdvance(c.opening_balance < 0);
        setItems({
          takes_jar: c.takes_jar !== false,
          takes_bottle: Boolean(c.takes_bottle),
          jar_rate: c.jar_rate ?? '',
          bottle_rate: c.bottle_rate ?? '',
          no_deposit: Boolean(c.no_deposit),
        });
        setRoute(routeFromCustomer(c));
        setTemporary(Boolean(c.is_temporary));
        setTemporaryOrig(Boolean(c.is_temporary));
      })
      .catch((e) => setError(errorMessage(e)))
      .finally(() => setLoading(false));
  }, [editing, id]);

  const set = (k) => (e) => {
    setForm({ ...form, [k]: e.target.value });
    if (k === 'mobile') { setMismatch(false); setDup(null); }
  };

  // Contact picked: fill name + mobile, unless the number already typed doesn't match it.
  const onContact = async ({ name, mobiles }) => {
    const typed = normalizeMobile(form.mobile);
    if (typed && !mobiles.includes(typed)) {
      setMismatch(true);
      return;
    }
    const mobile = typed || mobiles[0];
    setMismatch(false);
    setForm((f) => ({ ...f, name: name || f.name, mobile }));
    try {
      setDup(await findByMobile(mobile, id));
    } catch {
      setDup(null); // lookup is a convenience; saving still works
    }
  };

  const submit = async (e) => {
    e.preventDefault();
    if (!form.name.trim()) return setError(t('cust.enterName'));
    const digits = normalizeMobile(form.mobile);
    if (!digits) return setError(t('cust.enterMobile'));
    if (!temporary && feat.bottles && !items.takes_jar && !items.takes_bottle) return setError(t('prod.pickOne'));
    if (feat.routes && !temporary && routeProblem(route)) return setError(routeProblem(route));
    const extra = {
      ...(feat.bottles && { takes_jar: items.takes_jar, takes_bottle: items.takes_bottle, bottle_rate: items.bottle_rate === '' ? null : num(items.bottle_rate) }),
      jar_rate: items.jar_rate === '' ? null : num(items.jar_rate),
      ...(feat.deposit && { no_deposit: items.no_deposit }),
      ...(feat.temporary && { is_temporary: temporary }),
      // A temporary customer is never on a daily route.
      ...(feat.routes && (temporary ? { route_morning: false, route_evening: false } : routeToApi(route))),
    };
    setBusy(true);
    setError('');
    try {
      // Never create a second customer with the same mobile by accident.
      const other = await findByMobile(digits, id).catch(() => null);
      if (other && !(await confirm({ title: t('contact.dupTitle'), message: t('contact.dupConfirm', { name: other.name, mobile: other.mobile }), confirmText: t('contact.dupSave'), danger: false }))) {
        setDup(other);
        return;
      }
      const body = {
        ...form,
        opening_balance: num(form.opening_balance),
        opening_jars: parseInt(form.opening_jars, 10) || 0,
        ...extra,
      };
      if (feat.bottles) body.opening_bottles = parseInt(form.opening_bottles, 10) || 0;
      else delete body.opening_bottles;
      const { data } = editing ? await api.put(`/customers/${id}`, body) : await api.post('/customers', body);
      toast(data.message || t('cust.saved'));
      navigate(returnTo(params.get('return'), data.data.id) || `/customers/${data.data.id}`, { replace: true });
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };

  if (loading) return <Loader />;

  return (
    <form onSubmit={submit} className="mx-auto max-w-2xl space-y-5">
      <PageHeader title={editing ? t('cust.editTitle') : t('cust.add')} subtitle={editing ? form.name : t('cust.formSub')} back />

      <section className="card space-y-4 sm:!p-6">
        <div className="flex items-center gap-3 border-b border-line pb-4">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-brand-50 text-[15px] font-semibold text-brand-700">
            {form.name.trim() ? form.name.trim().charAt(0).toUpperCase() : <UserPlus size={18} />}
          </span>
          <div className="min-w-0">
            <h2 className="font-semibold text-ink">{t('cust.detailsTitle')}</h2>
            <p className="text-xs text-muted">{temporary ? t('cust.typeTempHint') : t('cust.requiredNote')}</p>
          </div>
          {/* Tiny Permanent / Temporary radio circles, on the same line as the heading */}
          {showType && <div className="ml-auto flex shrink-0 flex-col gap-1 text-xs" role="radiogroup" aria-label={t('cust.type')}>
            {[['permanent', t('cust.typePerm')], ['temporary', t('cust.typeTemp')]].map(([v, label]) => (
              <label key={v} className="flex cursor-pointer items-center gap-1.5 text-ink">
                <input
                  type="radio"
                  name="cust_type"
                  className="h-3.5 w-3.5 accent-brand-700"
                  checked={(v === 'temporary') === temporary}
                  onChange={() => { typeTouched.current = true; setTemporary(v === 'temporary'); }}
                />
                {label}
              </label>
            ))}
          </div>}
        </div>

        <Field label={req('cust.name')} hint={t('cust.nameHint')}>
          <WithIcon icon={User}>
            <input className="input pl-10" value={form.name} onChange={set('name')} autoFocus={!editing} maxLength={120} aria-required="true" />
          </WithIcon>
        </Field>
        <Field label={req('cust.mobile')} hint={t('cust.mobileHint')}>
          <span className="flex gap-2">
            <span className="min-w-0 flex-1">
              <WithIcon icon={Phone}>
                <input className="input pl-10 tabular-nums" type="tel" inputMode="numeric" value={form.mobile} onChange={set('mobile')} maxLength={16} aria-required="true" />
              </WithIcon>
            </span>
            <ContactButton onPick={onContact} className="h-auto self-stretch" />
          </span>
        </Field>
        {mismatch && (
          <div className="-mt-2 flex animate-fade-in items-start gap-2.5 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200" role="alert">
            <AlertTriangle size={17} className="mt-0.5 shrink-0" />
            <span>{t('contact.mismatch', { mobile: form.mobile })}</span>
          </div>
        )}
        {dup && (
          <div className="-mt-2 flex animate-fade-in flex-wrap items-center gap-3 rounded-lg bg-sky-50 p-3 text-sm text-sky-900 ring-1 ring-sky-200" role="status">
            <Users size={17} className="shrink-0" />
            <span className="min-w-0 flex-1">{t('contact.exists', { name: dup.name })}</span>
            <Link to={`/customers/${dup.id}`} className="btn-light btn-sm">
              {t('contact.openExisting')} <ArrowRight size={14} />
            </Link>
          </div>
        )}
        {!temporary && (<>
        {feat.delivery && <DeliveryBoyField value={form.delivery_user_id} onChange={(v) => setForm((f) => ({ ...f, delivery_user_id: v }))} />}
        <Field label={t('cust.address')} hint={t('cust.addressHint')}>
          <WithIcon icon={MapPin}>
            <textarea className="input pl-10" rows={2} value={form.address} onChange={set('address')} maxLength={500} />
          </WithIcon>
        </Field>
        <Field label={t('cust.openingBalance')} hint={oldAdvance ? t('cust.openingAdvanceHint') : editing ? t('cust.openingBalanceEditHint') : t('cust.openingBalanceHint')}>
          <WithIcon icon={IndianRupee}>
            <input
              className="input pl-10 tabular-nums"
              inputMode="decimal"
              value={form.opening_balance}
              placeholder="0"
              onChange={(e) => setForm({ ...form, opening_balance: (oldAdvance && e.target.value.trim().startsWith('-') ? '-' : '') + e.target.value.replace(/[^\d.]/g, '') })}
            />
          </WithIcon>
        </Field>
        <div className={`grid gap-3 ${feat.bottles ? 'grid-cols-2' : ''}`}>
          <Field label={t('cust.openingJars')}>
            <WithIcon icon={Droplets}>
              <input
                className="input pl-10 tabular-nums"
                inputMode="numeric"
                value={form.opening_jars}
                placeholder="0"
                onChange={(e) => setForm({ ...form, opening_jars: e.target.value.replace(/\D/g, '') })}
              />
            </WithIcon>
          </Field>
          {feat.bottles && (
            <Field label={t('cust.openingBottles')}>
              <WithIcon icon={Droplets}>
                <input
                  className="input pl-10 tabular-nums"
                  inputMode="numeric"
                  value={form.opening_bottles}
                  placeholder="0"
                  onChange={(e) => setForm({ ...form, opening_bottles: e.target.value.replace(/\D/g, '') })}
                />
              </WithIcon>
            </Field>
          )}
        </div>
        <p className="-mt-2 text-xs leading-relaxed text-muted">{editing ? t('cust.openingJarsEditHint') : t('cust.openingJarsHint')}</p>
        {editing && (
          <Field group label={t('cust.status')} hint={t('cust.statusHint')}>
            <Segmented
              size="sm"
              value={form.status}
              onChange={(v) => setForm({ ...form, status: v })}
              options={[
                { value: 'active', label: t('cust.active'), activeClass: 'bg-emerald-600 text-white ring-emerald-600' },
                { value: 'inactive', label: t('cust.inactive'), activeClass: 'bg-slate-600 text-white ring-slate-600' },
              ]}
            />
          </Field>
        )}
        </>)}
      </section>

      {!temporary && (
      <section className="card space-y-4 sm:!p-6">
        <div className="flex items-center gap-3 border-b border-line pb-4">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-full bg-sky-50 text-sky-700">
            <Droplets size={18} />
          </span>
          <div className="min-w-0">
            <h2 className="font-semibold text-ink">{t('prod.custSection')}</h2>
            <p className="text-xs text-muted">{t('prod.custSectionSub')}</p>
          </div>
        </div>

        {(feat.bottles ? [JAR, BOTTLE] : [JAR]).map((p) => {
          const takes = p === JAR ? items.takes_jar : items.takes_bottle;
          const rateKey = `${p}_rate`;
          return (
            <div key={p} className={`grid grid-cols-[minmax(0,1fr)_9rem] items-end gap-3 rounded-lg p-3 ring-1 ring-inset ${takes ? 'ring-line' : 'bg-surface-2 ring-line'}`}>
              {feat.bottles ? (
                <label className="flex cursor-pointer items-center gap-3 self-center">
                  <input
                    type="checkbox"
                    className="h-5 w-5 accent-brand-700"
                    checked={takes}
                    onChange={(e) => setItems({ ...items, [p === JAR ? 'takes_jar' : 'takes_bottle']: e.target.checked })}
                  />
                  <span className="text-sm font-medium text-ink">{productName(p)}</span>
                </label>
              ) : (
                <span className="self-center text-sm font-medium text-ink">{productName(p)}</span>
              )}
              <Field label={t('prod.specialRate')}>
                <input
                  className="input tabular-nums"
                  inputMode="decimal"
                  disabled={!takes}
                  value={items[rateKey]}
                  placeholder={t('prod.ratePh', { r: defaultRate(settings, p) || 0 })}
                  onChange={(e) => setItems({ ...items, [rateKey]: e.target.value.replace(/[^\d.]/g, '') })}
                />
              </Field>
            </div>
          );
        })}

        {feat.deposit && (
          <label className="flex cursor-pointer items-center gap-3 rounded-lg bg-surface-2 px-3.5 py-3 ring-1 ring-line">
            <input type="checkbox" className="h-5 w-5 accent-brand-700" checked={items.no_deposit} onChange={(e) => setItems({ ...items, no_deposit: e.target.checked })} />
            <span className="text-sm font-medium text-ink">{t('prod.noDeposit')}</span>
          </label>
        )}
      </section>
      )}

      {feat.routes && !temporary && <DeliveryScheduleFields value={route} onChange={setRoute} />}

      {error && (
        <div className="flex animate-fade-in items-start gap-2.5 rounded-lg bg-red-50 p-3 text-sm font-medium text-red-700 ring-1 ring-red-200" role="alert">
          <AlertTriangle size={17} className="mt-0.5 shrink-0" />
          <span>{error}</span>
        </div>
      )}

      <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
        <button type="button" className="btn-light sm:w-auto" onClick={() => navigate(-1)}>
          {t('common.cancel')}
        </button>
        <button className="btn-primary w-full py-3.5 text-base sm:w-auto sm:px-6 sm:py-2.5" disabled={busy}>
          <Save size={18} /> {busy ? t('common.saving') : editing ? t('cust.saveChanges') : t('cust.add')}
        </button>
      </div>
    </form>
  );
}
