import { useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { CalendarRange, Clock, Droplets, FileText, MessageCircle, Receipt, X } from 'lucide-react';
import ExportBar from '../components/ExportBar';
import EditEntryModal from '../components/EditEntryModal';
import LedgerTable from '../components/LedgerTable';
import { Empty, ErrorBox, Field, Loader, PageHeader, PendingText, PrintHeader, StatCard } from '../components/ui';
import { useSettings } from '../context/SettingsContext';
import { t } from '../i18n';
import { exportExcel } from '../lib/export';
import { businessName, fmtDate, money } from '../lib/format';
import { features, productName } from '../lib/products';
import { useApi } from '../lib/useApi';
import { ledgerText, openWhatsApp } from '../lib/whatsapp';

export default function Ledger() {
  const { id } = useParams();
  const { settings } = useSettings();
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const { data, loading, error, reload } = useApi(`/customers/${id}/ledger`, { from: from || undefined, to: to || undefined });
  const [editing, setEditing] = useState(null);
  const feat = features(settings);

  if (error) return <ErrorBox message={error} onRetry={reload} />;
  if (!data) return <Loader />;

  const c = data.customer;
  const rows = data.rows;
  const period = from || to ? `${from ? fmtDate(from) : t('ledger.start')} – ${to ? fmtDate(to) : t('ledger.today')}` : t('ledger.allEntries');

  const excel = () =>
    exportExcel(
      t('ledger.fileName', { name: c.name }),
      t('ledger.sheet'),
      [
        { label: t('ledger.date'), value: (r) => fmtDate(r.entry_date) },
        { label: t('ledger.type'), value: (r) => ({ given: t('ledger.typeGiven'), returned: t('ledger.typeReturned'), payment: t('ledger.typePayment') })[r.entry_type] || r.entry_type },
        ...(feat.bottles ? [{ label: t('prod.custSection'), value: (r) => (r.entry_type === 'payment' ? '' : productName(r.product)) }] : []),
        { label: t('ledger.given'), key: 'jars_given' },
        { label: t('ledger.returned'), key: 'jars_returned' },
        { label: t('ledger.netJar'), key: 'net_jars' },
        { label: t('ledger.amount'), key: 'amount' },
        { label: t('ledger.paid'), key: 'paid' },
        { label: t('ledger.udhari'), key: 'udhari' },
        { label: t('ledger.balance'), key: 'balance' },
        { label: t('ledger.jarsWithCustomer'), key: 'jar_balance' },
        ...(feat.bottles ? [{ label: t('prod.ledgerBottles'), key: 'bottle_balance' }] : []),
        ...(feat.deposit ? [{ label: t('prod.ledgerDeposit'), type: 'money', value: (r) => (r.entry_type === 'returned' ? -r.deposit : r.deposit) }, { label: t('prod.depositHeld'), key: 'deposit_balance' }] : []),
      ],
      rows,
      [businessName(settings), t('ledger.excelTitle', { name: c.name, mobile: c.mobile }), period, t('ledger.excelSummary', { jars: c.current_jars, pending: c.pending_amount })]
    );

  return (
    <div className="space-y-5">
      <PageHeader title={t('ledger.title')} subtitle={`${c.name} · ${c.mobile}`} back />
      <PrintHeader settings={settings} title={t('ledger.printTitle', { name: c.name, mobile: c.mobile })} subtitle={period} />

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-3">
        <StatCard label={t('common.currentJars')} value={c.current_jars} icon={Droplets} tone="blue" />
        {feat.bottles && <StatCard label={t('prod.currentBottlesRow')} value={c.current_bottles ?? 0} icon={Droplets} tone="blue" />}
        {feat.deposit && <StatCard label={t('prod.depositHeld')} value={money(c.deposit_held ?? 0)} icon={Receipt} tone="slate" />}
        <StatCard label={t('common.totalPending')} value={<PendingText amount={c.pending_amount} />} icon={Clock} tone={c.pending_amount > 0 ? 'red' : 'green'} />
        <div className="col-span-2 lg:col-span-1">
          <StatCard label={t('ledger.entriesCount')} value={rows.length} icon={Receipt} tone="slate" sub={period} />
        </div>
      </div>

      <section className="no-print card space-y-3">
        <div className="flex items-center justify-between gap-3">
          <h2 className="flex items-center gap-2 font-semibold text-ink">
            <CalendarRange size={18} className="text-muted" aria-hidden="true" /> {t('ledger.period')}
          </h2>
          {(from || to) && (
            <button
              type="button"
              className="btn-ghost btn-sm"
              onClick={() => {
                setFrom('');
                setTo('');
              }}
            >
              <X size={15} /> {t('ledger.clearDates')}
            </button>
          )}
        </div>
        <div className="grid grid-cols-2 gap-3 lg:max-w-lg">
          <Field label={t('ledger.fromDate')}>
            <input type="date" className="input" value={from} onChange={(e) => setFrom(e.target.value)} />
          </Field>
          <Field label={t('ledger.toDate')}>
            <input type="date" className="input" value={to} onChange={(e) => setTo(e.target.value)} />
          </Field>
        </div>
      </section>

      <ExportBar
        landscape
        onExcel={excel}
        extra={
          <>
            <button className="btn-wa btn-sm shrink-0" onClick={() => openWhatsApp(c.mobile, ledgerText(settings, c, rows))}>
              <MessageCircle size={16} /> {t('ledger.sendWhatsApp')}
            </button>
            <Link to={`/customers/${c.id}/bill${from ? `?from=${from}${to ? `&to=${to}` : ''}` : ''}`} className="btn-light btn-sm shrink-0">
              <FileText size={16} /> {t('bill.title')}
            </Link>
          </>
        }
      />

      <section className="card overflow-hidden !p-0">
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line px-4 py-3.5">
          <div className="min-w-0">
            <h2 className="font-semibold text-ink">{t('ledger.entries')}</h2>
            <p className="text-xs text-muted">{period}</p>
          </div>
          {!from && (Boolean(data?.customer?.opening_balance) || data?.customer?.opening_jars > 0 || data?.customer?.opening_bottles > 0) && (
            <div className="flex flex-wrap gap-2 text-xs">
              {data.customer.opening_balance > 0 && (
                <span className="rounded-md bg-amber-50 px-2 py-1 text-amber-900 ring-1 ring-amber-200">
                  {t('ledger.oldUdhari')} <b className="font-semibold tabular-nums">{money(data.customer.opening_balance)}</b>
                </span>
              )}
              {data.customer.opening_balance < 0 && (
                <span className="rounded-md bg-emerald-50 px-2 py-1 text-emerald-900 ring-1 ring-emerald-200">
                  {t('ledger.oldAdvance')} <b className="font-semibold tabular-nums">{money(-data.customer.opening_balance)}</b>
                </span>
              )}
              {data.customer.opening_jars > 0 && (
                <span className="rounded-md bg-sky-50 px-2 py-1 text-sky-900 ring-1 ring-sky-200">
                  {t('ledger.oldJars')} <b className="font-semibold tabular-nums">{data.customer.opening_jars}</b>
                </span>
              )}
              {data.customer.opening_bottles > 0 && (
                <span className="rounded-md bg-sky-50 px-2 py-1 text-sky-900 ring-1 ring-sky-200">
                  {t('ledger.oldBottles')} <b className="font-semibold tabular-nums">{data.customer.opening_bottles}</b>
                </span>
              )}
            </div>
          )}
          {from && (
            <div className="flex flex-wrap gap-2 text-xs">
              <span className="rounded-md bg-surface-2 px-2 py-1 text-muted ring-1 ring-line">
                {t('ledger.openingBalance')} <b className="font-semibold tabular-nums text-ink">{money(data.opening.balance)}</b>
              </span>
              <span className="rounded-md bg-surface-2 px-2 py-1 text-muted ring-1 ring-line">
                {t('ledger.openingJars')} <b className="font-semibold tabular-nums text-ink">{data.opening.jar_balance}</b>
              </span>
            </div>
          )}
        </div>
        {loading ? (
          <div className="p-4">
            <Loader />
          </div>
        ) : rows.length === 0 ? (
          <div className="p-4">
            <Empty icon={Receipt}>{t('ledger.noEntries')}</Empty>
          </div>
        ) : (
          <LedgerTable rows={rows} onEdit={setEditing} flush />
        )}
      </section>
      {editing && <EditEntryModal kind={editing.kind} id={editing.id} onClose={() => setEditing(null)} onSaved={reload} />}
    </div>
  );
}
