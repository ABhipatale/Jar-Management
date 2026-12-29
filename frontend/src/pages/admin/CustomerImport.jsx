import { useRef, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { AlertTriangle, CheckCircle2, Droplets, FileSpreadsheet, IndianRupee, Upload, Users, Wallet } from 'lucide-react';
import api, { errorMessage } from '../../api/client';
import { ErrorBox, Loader, MiniSpin, PageHeader, Segmented, StatCard } from '../../components/ui';
import { useUi } from '../../context/UiContext';
import { t } from '../../i18n';
import { readCustomerFile } from '../../lib/customerFile';
import { money } from '../../lib/format';
import { useApi } from '../../lib/useApi';

const LONG = { timeout: 120000 }; // hundreds of customers in one request

/** Super admin: a shop's customers from its old software. Choose file → check → import. */
export default function CustomerImport() {
  const { id } = useParams();
  const { toast, confirm } = useUi();
  const company = useApi(`/admin/companies/${id}`);
  const fileRef = useRef(null);
  const [fileName, setFileName] = useState('');
  const [rows, setRows] = useState(null);
  const [plan, setPlan] = useState(null);
  const [done, setDone] = useState(false);
  const [addStock, setAddStock] = useState(false);
  const [busy, setBusy] = useState('');
  const [error, setError] = useState('');

  if (company.error) return <ErrorBox message={company.error} onRetry={company.reload} />;
  if (!company.data) return <Loader />;
  const c = company.data.data;
  const name = c.name_mr || c.name;

  const choose = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    setBusy('read');
    setError('');
    setPlan(null);
    setDone(false);
    setAddStock(false);
    setFileName(file.name);
    try {
      const read = await readCustomerFile(file);
      const { data } = await api.post(`/admin/companies/${id}/customers/import/preview`, { rows: read }, LONG);
      setRows(read);
      setPlan(data);
    } catch (err) {
      setError(['type', 'columns', 'empty', 'read'].includes(err.message) ? t(`imp.err.${err.message}`) : errorMessage(err));
    } finally {
      setBusy('');
    }
  };

  const save = async () => {
    const ok = await confirm({ title: t('imp.confirmTitle'), message: t('imp.confirm', { n: plan.summary.ready, name }), confirmText: t('imp.confirmYes'), danger: false });
    if (!ok) return;
    setBusy('save');
    setError('');
    try {
      const { data } = await api.post(`/admin/companies/${id}/customers/import`, { rows, add_stock: addStock }, LONG);
      setPlan(data);
      setDone(true);
      toast(data.message);
    } catch (err) {
      setError(errorMessage(err));
    } finally {
      setBusy('');
    }
  };

  const s = plan?.summary;
  const short = plan ? Object.entries(plan.stock).filter(([, x]) => x.short > 0) : [];

  return (
    <div className="space-y-4">
      <PageHeader title={t('imp.title')} subtitle={name} back={`/admin/companies/${id}`} />

      {!done && (
        <section className="card space-y-3">
          <p className="text-sm text-muted">{t('imp.intro')}</p>
          <input ref={fileRef} type="file" accept=".xlsx,.csv" className="hidden" onChange={choose} />
          <div className="flex flex-wrap items-center gap-3">
            <button className={plan ? 'btn-light' : 'btn-primary'} onClick={() => fileRef.current?.click()} disabled={Boolean(busy)}>
              {busy === 'read' ? <MiniSpin /> : <FileSpreadsheet size={16} />} {busy === 'read' ? t('imp.reading') : plan ? t('imp.chooseOther') : t('imp.choose')}
            </button>
            {fileName && <span className="min-w-0 truncate text-sm text-ink">{fileName}</span>}
          </div>
        </section>
      )}

      {done && (
        <section className="card flex items-start gap-3" role="status">
          <CheckCircle2 size={22} className="mt-0.5 shrink-0 text-emerald-600" aria-hidden="true" />
          <div className="min-w-0 flex-1 space-y-3">
            <div>
              <h2 className="font-semibold text-ink">{t('imp.done', { n: s.ready })}</h2>
              <p className="text-sm text-muted">{t('imp.doneHint')}</p>
            </div>
            <Link to={`/admin/companies/${id}`} className="btn-light">{t('imp.back')}</Link>
          </div>
        </section>
      )}

      {plan && (
        <>
          <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label={done ? t('imp.imported') : t('imp.ready')} value={s.ready} icon={Users} tone="blue" sub={t('imp.ofTotal', { n: s.total })} />
            <StatCard label={t('imp.owes')} value={money(s.owes_total)} icon={IndianRupee} tone="amber" sub={t('imp.people', { n: s.owes_count })} />
            <StatCard label={t('imp.advance')} value={money(s.advance_total)} icon={Wallet} tone="green" sub={t('imp.people', { n: s.advance_count })} />
            <StatCard label={t('imp.held')} value={`${s.jars} + ${s.bottles}`} icon={Droplets} tone="purple" />
          </div>

          {!done && (
            <section className="card space-y-3">
              <h2 className="font-semibold text-ink">{t('imp.matchTitle')}</h2>
              <ul className="list-disc space-y-1 pl-5 text-sm text-muted">
                <li>{t('imp.match1')}</li>
                <li>{t('imp.match2')}</li>
                <li>{t('imp.match3')}</li>
              </ul>
              {s.exists > 0 && <p className="text-sm text-ink">{t('imp.existsNote', { n: s.exists })}</p>}
              {s.errors > 0 && <Note>{t('imp.errorsNote', { n: s.errors })}</Note>}
              {plan.needs_bottles && <Note>{t('imp.needsBottles')}</Note>}
              {short.length > 0 && s.ready > 0 && (
                <label className="flex cursor-pointer items-start gap-3 rounded-lg bg-surface-2 px-3.5 py-3 ring-1 ring-line">
                  <input type="checkbox" className="mt-0.5 h-5 w-5 shrink-0 accent-brand-700" checked={addStock} onChange={(e) => setAddStock(e.target.checked)} />
                  <span className="min-w-0 text-sm">
                    <span className="block font-medium text-ink">{t('imp.addStock')}</span>
                    {short.map(([p, x]) => (
                      <span key={p} className="block text-xs text-muted">{t(`imp.short.${p}`, { needed: x.needed, available: x.available, short: x.short })}</span>
                    ))}
                  </span>
                </label>
              )}
              <button className="btn-primary w-full sm:w-auto" onClick={save} disabled={Boolean(busy) || !s.ready || plan.needs_bottles || (short.length > 0 && !addStock)}>
                {busy === 'save' ? <MiniSpin /> : <Upload size={16} />} {busy === 'save' ? t('imp.saving') : t('imp.save', { n: s.ready })}
              </button>
            </section>
          )}
        </>
      )}

      {error && <ErrorBox message={error} />}
      {plan && <Rows rows={plan.rows} done={done} />}
    </div>
  );
}

function Note({ children }) {
  return (
    <p className="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 ring-1 ring-amber-200">
      <AlertTriangle size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> <span>{children}</span>
    </p>
  );
}

const TONE = { ready: 'bg-emerald-50 text-emerald-700', exists: 'bg-slate-100 text-slate-600', error: 'bg-red-50 text-red-600' };

/** Every row: what the file says, and what EasyJar stores. */
function Rows({ rows, done }) {
  const attention = rows
    .filter((r) => r.status !== 'ready' || r.issues.length > 0)
    .sort((a, b) => (b.status === 'error') - (a.status === 'error')); // rows left out come first
  const [tab, setTab] = useState(attention.length ? 'attention' : 'all');
  const list = tab === 'all' ? rows : attention;

  return (
    <section className="card !p-0">
      <div className="border-b border-line p-3">
        <div className="sm:max-w-md">
        <Segmented
          size="sm"
          value={tab}
          onChange={setTab}
          options={[
            { value: 'attention', label: `${t('imp.tab.attention')} (${attention.length})` },
            { value: 'all', label: `${t('imp.tab.all')} (${rows.length})` },
          ]}
        />
        </div>
      </div>
      <div className="max-h-[32rem] overflow-auto">
        <table className="w-full min-w-[44rem] text-left text-sm">
          <thead className="sticky top-0 z-10 bg-surface-2 text-xs text-muted">
            <tr>
              {['row', 'name', 'mobile', 'fileMoney', 'balance', 'fileItems', 'held', 'status'].map((k) => (
                <th key={k} className="px-3 py-2 font-medium">{t(`imp.col.${k}`)}</th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {list.map((r) => {
              const b = r.data.opening_balance;
              const bad = r.status === 'error';
              return (
                <tr key={r.row} className="align-top">
                  <td className="px-3 py-2 tabular-nums text-muted">{r.row}</td>
                  <td className="px-3 py-2 font-medium text-ink">{r.data.name || '—'}</td>
                  <td className="whitespace-nowrap px-3 py-2 tabular-nums text-ink">{r.data.mobile}</td>
                  <td className="px-3 py-2 tabular-nums text-muted">{r.file.balance}</td>
                  <td className={`whitespace-nowrap px-3 py-2 tabular-nums ${b > 0 ? 'text-amber-800' : b < 0 ? 'text-emerald-700' : 'text-muted'}`}>
                    {bad ? '—' : b === 0 ? money(0) : t(b > 0 ? 'imp.owesAmt' : 'imp.advanceAmt', { amount: money(Math.abs(b)) })}
                  </td>
                  <td className="px-3 py-2 text-muted">{r.file.items}</td>
                  <td className="whitespace-nowrap px-3 py-2 tabular-nums text-ink">{bad ? '—' : `${r.data.opening_jars} + ${r.data.opening_bottles}`}</td>
                  <td className="px-3 py-2">
                    <span className={`whitespace-nowrap rounded-full px-2 py-0.5 text-[11px] font-semibold ${TONE[r.status]}`}>{t(done && r.status === 'ready' ? 'imp.st.done' : `imp.st.${r.status}`)}</span>
                    {r.issues.map((i) => (
                      <span key={i} className="mt-1 block text-xs text-muted">{t(`imp.issue.${i}`)}</span>
                    ))}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </section>
  );
}
