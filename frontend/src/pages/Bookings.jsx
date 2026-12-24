import { useState } from 'react';
import { Link } from 'react-router-dom';
import { AlertTriangle, CalendarClock, CalendarDays, CheckCircle2, ChevronRight, FileText, MessageCircle, Pencil, Phone, Plus, Search, StickyNote, Truck, User, X, XCircle } from 'lucide-react';
import api, { errorMessage } from '../api/client';
import CustomerPicker from '../components/CustomerPicker';
import { Empty, ErrorBox, Field, Loader, Modal, PageHeader, Stepper } from '../components/ui';
import { useSettings } from '../context/SettingsContext';
import { useUi } from '../context/UiContext';
import { t } from '../i18n';
import { addDays, fmtDate, fmtLongDate, money, today } from '../lib/format';
import { BOTTLE, countText, customerProducts, features } from '../lib/products';
import { refreshBell } from '../lib/push';
import { useApi, useDebounced } from '../lib/useApi';
import { messages, openWhatsApp } from '../lib/whatsapp';

/**
 * Advance jar bookings: "10 jars on 08-10-2026".
 * The owner gets a phone notification the night before (~8 PM) and that morning (~7 AM).
 * "Deliver" opens the normal Give Jar screen pre-filled; saving it closes the booking.
 * With bottles switched on a booking can also (or only) be for 20 L bottles.
 */

/** "3 जार" / "3 जार + 2 बाटल्या" / "2 बाटल्या". */
const bookingItems = (b) =>
  [b.jar_quantity > 0 || !(b.bottle_quantity > 0) ? countText('jar', b.jar_quantity) : null, b.bottle_quantity > 0 ? countText(BOTTLE, b.bottle_quantity) : null]
    .filter(Boolean)
    .join(t('prod.and'));
export default function Bookings() {
  const { settings } = useSettings();
  const { toast, confirm, alert } = useUi();
  // Find bookings: by customer name / mobile, delivery date (from – to) and status.
  const [search, setSearch] = useState('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [status, setStatus] = useState('');
  const q = useDebounced(search);
  const filtered = Boolean(search.trim() || from || to || status);
  const clearFilters = () => { setSearch(''); setFrom(''); setTo(''); setStatus(''); };
  const { data, loading, error, reload } = useApi('/bookings', { search: q.trim() || undefined, from: from || undefined, to: to || undefined, status: status || undefined });
  const [showForm, setShowForm] = useState(false);
  const [editing, setEditing] = useState(null);
  const [opened, setOpened] = useState(null); // a delivered booking: its entry and bill

  const tomorrow = addDays(today(), 1);
  const groups = groupByDate(data?.open || []);

  const cancel = async (b) => {
    if (!(await confirm({ message: t('book.cancelConfirm', { name: b.customer_name, n: b.jar_quantity, date: fmtDate(b.delivery_date) }), confirmText: t('book.cancelYes') }))) return;
    try {
      await api.post(`/bookings/${b.id}/cancel`);
      toast(t('book.cancelled'));
      reload();
      refreshBell();
    } catch (err) {
      alert({ message: errorMessage(err) });
    }
  };

  return (
    <div className="space-y-5">
      <PageHeader
        title={t('book.title')}
        subtitle={t('book.subtitle')}
        back
        right={
          <button className="btn-primary btn-sm hidden sm:inline-flex" onClick={() => setShowForm(true)}>
            <Plus size={16} /> {t('book.ui.new')}
          </button>
        }
      />

      <button className="btn-primary w-full py-3.5 sm:hidden" onClick={() => setShowForm(true)}>
        <Plus size={20} /> {t('book.ui.new')}
      </button>

      {/* Filters */}
      <section className="card space-y-3 !p-3.5">
        <div className="relative">
          <Search size={18} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true" />
          <input
            className="input pl-10 pr-10"
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder={t('book.f.search')}
            aria-label={t('book.f.search')}
          />
          {search && (
            <button type="button" className="icon-btn absolute right-1 top-1/2 h-8 w-8 -translate-y-1/2" onClick={() => setSearch('')} aria-label={t('book.f.clear')}>
              <X size={16} />
            </button>
          )}
        </div>
        <div className="grid grid-cols-2 gap-2">
          <Field label={t('book.f.from')}>
            <input type="date" className="input" value={from} max={to || undefined} onChange={(e) => setFrom(e.target.value)} />
          </Field>
          <Field label={t('book.f.to')}>
            <input type="date" className="input" value={to} min={from || undefined} onChange={(e) => setTo(e.target.value)} />
          </Field>
        </div>
        <div className="no-scrollbar -mx-1 flex items-center gap-2 overflow-x-auto px-1">
          {[['', t('book.f.all')], ['booked', t('book.f.pending')], ['delivered', t('book.f.delivered')], ['cancelled', t('book.f.cancelled')]].map(([v, label]) => (
            <button key={v || 'all'} type="button" className={`chip ${status === v ? 'chip-active' : ''}`} onClick={() => setStatus(v)} aria-pressed={status === v}>
              {label}
            </button>
          ))}
          {filtered && (
            <button type="button" className="btn-ghost btn-sm ml-auto shrink-0 text-red-600" onClick={clearFilters}>
              <X size={15} /> {t('book.f.clear')}
            </button>
          )}
        </div>
      </section>

      {error && <ErrorBox message={error} onRetry={reload} />}
      {loading && !data && <Loader />}

      {data && filtered && data.open.length === 0 && data.closed.length === 0 && (
        <Empty icon={Search} title={t('book.f.none')}>
          <button type="button" className="btn-light btn-sm" onClick={clearFilters}>
            <X size={15} /> {t('book.f.clear')}
          </button>
        </Empty>
      )}

      {data && !filtered && data.open.length === 0 && (
        <Empty
          icon={CalendarClock}
          title={t('book.none')}
          action={
            <button className="btn-light btn-sm" onClick={() => setShowForm(true)}>
              <Plus size={16} /> {t('book.ui.new')}
            </button>
          }
        >
          {t('book.ui.emptyHint')}
        </Empty>
      )}

      {groups.map(([date, items]) => {
        const late = date < today();
        const isToday = date === today();
        const label = late ? t('book.ui.overdue') : isToday ? t('book.today') : date === tomorrow ? t('book.tomorrow') : fmtLongDate(date);
        const jars = items.reduce((s, b) => s + b.jar_quantity, 0);
        const bottles = items.reduce((s, b) => s + (b.bottle_quantity || 0), 0);
        return (
          <section key={date} className="space-y-3">
            <h2 className={`section-title flex items-center justify-between gap-2 ${late ? '!text-red-600' : isToday ? '!text-amber-700' : ''}`}>
              <span className="flex min-w-0 items-center gap-1.5">
                {late ? <AlertTriangle size={15} /> : <CalendarDays size={15} />}
                <span className="truncate">
                  {label} {!late && !isToday && date !== tomorrow ? '' : `· ${fmtDate(date)}`}
                </span>
              </span>
              <span className="shrink-0 rounded-md bg-slate-100 px-1.5 py-0.5 text-xs font-semibold normal-case tracking-normal text-slate-600 tabular-nums">
                {t('book.dayTotal', { n: items.length, jars })}
                {bottles > 0 && ` + ${countText(BOTTLE, bottles)}`}
              </span>
            </h2>
            <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
              {items.map((b) => (
                <div key={b.id} className={`card min-w-0 !py-3.5 ${late ? '!ring-red-300' : isToday ? '!ring-amber-300' : ''}`}>
                  <div className="flex items-start gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-brand-50 text-sm font-semibold text-brand-700">
                      {(b.customer_name || '?').charAt(0).toUpperCase()}
                    </span>
                    <Link to={`/customers/${b.customer_id}`} className="min-w-0 flex-1">
                      <div className="truncate font-semibold text-ink hover:text-brand-700">{b.customer_name}</div>
                      <div className="flex flex-wrap items-center gap-x-1.5 text-xs text-muted">
                        <span className="inline-flex items-center gap-1">
                          <CalendarClock size={12} /> {fmtDate(b.delivery_date)}
                        </span>
                        {b.customer_mobile && (
                          <>
                            <span aria-hidden="true">·</span>
                            <span className="inline-flex items-center gap-1 tabular-nums">
                              <Phone size={12} /> {b.customer_mobile}
                            </span>
                          </>
                        )}
                      </div>
                      {b.notes && (
                        <div className="mt-1 flex items-start gap-1.5 text-sm text-slate-600">
                          <StickyNote size={14} className="mt-0.5 shrink-0 text-slate-400" /> <span className="min-w-0">{b.notes}</span>
                        </div>
                      )}
                    </Link>
                    <div className="flex shrink-0 gap-3 text-right">
                      {(b.jar_quantity > 0 || !(b.bottle_quantity > 0)) && (
                        <div>
                          <div className="text-2xl font-semibold leading-none tracking-tight text-brand-700 tabular-nums">{b.jar_quantity}</div>
                          <div className="mt-1 text-xs font-medium text-muted">{t('book.jars')}</div>
                        </div>
                      )}
                      {b.bottle_quantity > 0 && (
                        <div>
                          <div className="text-2xl font-semibold leading-none tracking-tight text-sky-700 tabular-nums">{b.bottle_quantity}</div>
                          <div className="mt-1 text-xs font-medium text-muted">{t('prod.bottlesWord')}</div>
                        </div>
                      )}
                    </div>
                  </div>
                  <div className="mt-3 flex flex-wrap items-center justify-end gap-2 border-t border-line pt-3">
                    <button className="btn-light btn-sm text-red-600" onClick={() => cancel(b)}>
                      <X size={15} /> {t('book.ui.cancel')}
                    </button>
                    <button className="icon-btn" onClick={() => setEditing(b)} aria-label={t('book.edit')} title={t('book.edit')}>
                      <Pencil size={17} />
                    </button>
                    <button className="btn-wa btn-sm !px-2.5" onClick={() => openWhatsApp(b.customer_mobile, messages.booking(settings, b))} aria-label="WhatsApp" title="WhatsApp">
                      <MessageCircle size={16} />
                    </button>
                    {date <= today() && (
                      <Link
                        to={`/entry?type=given&customer=${b.customer_id}&qty=${b.jar_quantity}${b.bottle_quantity > 0 ? `&bqty=${b.bottle_quantity}` : ''}&booking=${b.id}`}
                        className="btn-primary btn-sm"
                      >
                        <Truck size={16} /> {t('book.ui.deliver')}
                      </Link>
                    )}
                  </div>
                </div>
              ))}
            </div>
          </section>
        );
      })}

      {data && data.closed.length > 0 && (
        <section className="space-y-3">
          <h2 className="section-title">{t('book.closed')}</h2>
          <div className="card divide-y divide-line !p-0">
            {data.closed.map((b) => {
              // A delivered booking opens its entry and bill; a cancelled one has nothing to open.
              const Row = b.delivery ? 'button' : 'div';
              return (
              <Row
                key={b.id}
                {...(b.delivery ? { type: 'button', onClick: () => setOpened(b) } : {})}
                className={`flex w-full items-center gap-3 px-4 py-3 text-left ${b.delivery ? 'transition hover:bg-surface-2 active:bg-surface-2' : ''}`}
              >
                <span className={`grid h-8 w-8 shrink-0 place-items-center rounded-full ${b.status === 'delivered' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500'}`}>
                  {b.status === 'delivered' ? <CheckCircle2 size={16} /> : <XCircle size={16} />}
                </span>
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-sm font-medium text-ink">{b.customer_name}</span>
                  <span className="block text-xs text-muted tabular-nums">
                    {bookingItems(b)} · {fmtDate(b.delivery_date)}
                  </span>
                </span>
                <span className={`shrink-0 text-xs font-semibold ${b.status === 'delivered' ? 'text-emerald-700' : 'text-slate-500'}`}>
                  {b.status === 'delivered' ? t('book.ui.delivered') : t('book.cancelledLabel')}
                </span>
                {b.delivery && <ChevronRight size={17} className="shrink-0 text-slate-400" aria-hidden="true" />}
              </Row>
              );
            })}
          </div>
        </section>
      )}

      {opened && <DeliveredModal booking={opened} onClose={() => setOpened(null)} />}

      {(showForm || editing) && (
        <BookingForm
          booking={editing}
          onClose={() => { setShowForm(false); setEditing(null); }}
          onSaved={(saved, isNew) => {
            setShowForm(false);
            setEditing(null);
            reload();
            refreshBell();
            if (isNew) {
              confirm({ title: t('book.savedTitle'), message: t('book.sendConfirmQ'), confirmText: t('book.sendWa'), danger: false }).then((yes) => {
                if (yes) openWhatsApp(saved.customer_mobile, messages.booking(settings, saved));
              });
            }
          }}
        />
      )}
    </div>
  );
}

function groupByDate(list) {
  const map = new Map();
  for (const b of list) {
    const key = b.delivery_date < today() ? '0000-overdue' : b.delivery_date;
    if (!map.has(key)) map.set(key, []);
    map.get(key).push(b);
  }
  return [...map.entries()].sort(([a], [b]) => (a < b ? -1 : 1)).map(([k, v]) => [k === '0000-overdue' ? v[0].delivery_date : k, v]);
}

/** A delivered booking: what was given in that delivery, and the customer's bill for it. */
function DeliveredModal({ booking: b, onClose }) {
  const d = b.delivery;
  const rows = [
    [t('book.d.date'), fmtDate(d.date)],
    d.jars > 0 && [t('book.d.jars'), d.jars],
    d.bottles > 0 && [t('book.d.bottles'), d.bottles],
    d.empties > 0 && [t('book.d.empties'), d.empties],
    [t('book.d.amount'), money(d.amount)],
    [t('book.d.paid'), money(d.paid), 'text-emerald-700'],
    d.udhari > 0 && [t('book.d.udhari'), money(d.udhari), 'text-amber-700'],
  ].filter(Boolean);
  return (
    <Modal title={t('book.d.title')} onClose={onClose}>
      <div className="space-y-4">
        <div className="min-w-0">
          <Link to={`/customers/${b.customer_id}`} className="block truncate font-semibold text-ink hover:text-brand-700">{b.customer_name}</Link>
          <p className="text-sm text-muted tabular-nums">{b.customer_mobile}</p>
          <p className="mt-1 text-xs text-muted">{t('book.d.booked')}: {bookingItems(b)} · {fmtDate(b.delivery_date)}</p>
          {b.notes && <p className="mt-1 text-sm text-slate-600">{b.notes}</p>}
        </div>
        <dl className="divide-y divide-line rounded-xl bg-surface-2 px-3.5 ring-1 ring-line">
          {rows.map(([label, value, cls]) => (
            <div key={label} className="flex items-center justify-between gap-3 py-2.5">
              <dt className="text-sm text-muted">{label}</dt>
              <dd className={`font-semibold tabular-nums ${cls || 'text-ink'}`}>{value}</dd>
            </div>
          ))}
        </dl>
        <Link to={`/customers/${b.customer_id}/bill?from=${d.date}&to=${d.date}`} className="btn-primary w-full py-3">
          <FileText size={18} /> {t('book.d.bill')}
        </Link>
      </div>
    </Modal>
  );
}

function BookingForm({ booking, onClose, onSaved }) {
  const { alert } = useUi();
  const { settings } = useSettings();
  const bottlesOn = features(settings).bottles;
  const editing = Boolean(booking);
  const [customerId, setCustomerId] = useState(booking?.customer_id || '');
  const [customer, setCustomer] = useState(null);
  const [date, setDate] = useState(booking?.delivery_date || addDays(today(), 1));
  const [qty, setQty] = useState(String(booking?.jar_quantity ?? 10));
  const [bQty, setBQty] = useState(String(booking?.bottle_quantity || 0));
  const [notes, setNotes] = useState(booking?.notes || '');
  const [busy, setBusy] = useState(false);

  const save = async () => {
    if (!editing && !customerId) return alert({ message: t('book.selectCustomer') });
    const jars = parseInt(qty, 10) || 0;
    const bottles = bottlesOn ? parseInt(bQty, 10) || 0 : 0;
    if (bottlesOn ? jars + bottles < 1 : jars < 1) return alert({ message: bottlesOn ? t('prod.qtyMin') : t('book.qtyMin') });
    setBusy(true);
    try {
      const body = { delivery_date: date, jar_quantity: jars, ...(bottlesOn && { bottle_quantity: bottles }), notes: notes || null };
      const { data } = editing ? await api.put(`/bookings/${booking.id}`, body) : await api.post('/bookings', { ...body, customer_id: Number(customerId) });
      const saved = { ...booking, ...data.data, customer_name: editing ? booking.customer_name : customer?.name, customer_mobile: editing ? booking.customer_mobile : customer?.mobile };
      onSaved(saved, !editing);
    } catch (err) {
      alert({ message: errorMessage(err) });
    } finally {
      setBusy(false);
    }
  };

  return (
    <Modal title={editing ? t('book.editTitle') : t('book.ui.new')} onClose={onClose}>
      <div className="space-y-4">
        {editing ? (
          <div className="flex items-center gap-2.5 rounded-lg bg-surface-2 px-3 py-2.5 font-semibold text-ink ring-1 ring-line">
            <User size={17} className="text-muted" /> {booking.customer_name}
          </div>
        ) : (
          <Field group label={t('book.customer')}>
            <CustomerPicker
              value={customerId}
              onChange={(id, c, opts) => {
                setCustomerId(id || '');
                setCustomer(c);
                // A bottles-only customer: start with bottles instead of jars.
                if (bottlesOn && c && !opts?.silent && !customerProducts(c, settings).includes('jar')) {
                  setQty('0');
                  setBQty((v) => (parseInt(v, 10) > 0 ? v : '10'));
                }
              }}
            />
          </Field>
        )}
        <Field label={t('book.date')} hint={t('book.dateHint')}>
          <input type="date" className="input" value={date} min={today()} onChange={(e) => setDate(e.target.value)} />
        </Field>
        <Field group label={t('book.qty')}>
          <Stepper value={qty} onChange={(v) => setQty(String(v))} min={bottlesOn ? 0 : 1} />
        </Field>
        {bottlesOn && (
          <Field group label={t('prod.bookQtyBottles')}>
            <Stepper value={bQty} onChange={(v) => setBQty(String(v))} min={0} />
          </Field>
        )}
        <Field label={t('book.notes')}>
          <input className="input" value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} placeholder={t('book.notesPh')} />
        </Field>
        <div className="grid grid-cols-2 gap-3">
          <button type="button" className="btn-light" onClick={onClose}>{t('book.close')}</button>
          <button type="button" className="btn-primary" disabled={busy} onClick={save}>
            <CalendarClock size={18} /> {busy ? t('book.saving') : t('book.save')}
          </button>
        </div>
      </div>
    </Modal>
  );
}
