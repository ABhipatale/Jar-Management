import { useState } from 'react';
import { Check, Pencil, Plus, Power, X } from 'lucide-react';
import api, { errorMessage } from '../../api/client';
import { Loader, Modal } from '../../components/ui';
import { useUi } from '../../context/UiContext';
import { t } from '../../i18n';
import { money } from '../../lib/format';
import { useApi } from '../../lib/useApi';

/**
 * The super admin's list of places plan money goes to (Cash in office, PhonePe, HDFC Bank ...).
 * An offline payment must pick one. Places are switched off, never deleted, so old payments keep their place.
 * onChanged() tells the screen behind (dashboard / company form) to reload its places and totals.
 */
export default function PlacesModal({ onClose, onChanged }) {
  const { toast } = useUi();
  const { data, loading, reload } = useApi('/admin/payment-places');
  const [name, setName] = useState('');
  const [editing, setEditing] = useState(null); // { id, name }
  const [busy, setBusy] = useState(false);
  const places = data?.data || [];

  const done = () => { reload(); onChanged?.(); };
  const run = async (fn) => {
    setBusy(true);
    try {
      const { data: res } = await fn();
      if (res?.message) toast(res.message);
      done();
      return true;
    } catch (err) {
      toast(errorMessage(err), 'error');
      return false;
    } finally {
      setBusy(false);
    }
  };

  const add = async (e) => {
    e.preventDefault();
    if (name.trim() && (await run(() => api.post('/admin/payment-places', { name: name.trim() })))) setName('');
  };
  const rename = async () => {
    if (editing?.name.trim() && (await run(() => api.put(`/admin/payment-places/${editing.id}`, { name: editing.name.trim() })))) setEditing(null);
  };

  return (
    <Modal title={t('adm.place.title')} onClose={onClose}>
      <div className="space-y-4">
        <p className="text-sm text-muted">{t('adm.place.hint')}</p>

        <form onSubmit={add} className="flex gap-2">
          <input className="input min-w-0 flex-1" value={name} onChange={(e) => setName(e.target.value)} placeholder={t('adm.place.ph')} maxLength={60} aria-label={t('adm.place.name')} />
          <button className="btn-primary shrink-0" disabled={busy || !name.trim()}>
            <Plus size={17} /> {t('adm.place.add')}
          </button>
        </form>

        {loading && !data && <Loader rows={2} />}
        {data && places.length === 0 && <p className="rounded-xl bg-surface-2 p-4 text-center text-sm text-muted">{t('adm.place.none')}</p>}
        <ul className="divide-y divide-line rounded-xl ring-1 ring-line">
          {places.map((p) => (
            <li key={p.id} className={`flex items-center gap-2 px-3 py-2.5 ${p.is_active ? '' : 'bg-surface-2 opacity-70'}`}>
              {editing?.id === p.id ? (
                <>
                  <input className="input min-w-0 flex-1 !py-1.5" value={editing.name} onChange={(e) => setEditing({ ...editing, name: e.target.value })} maxLength={60} autoFocus onKeyDown={(e) => e.key === 'Enter' && rename()} />
                  <button type="button" className="icon-btn text-emerald-700" onClick={rename} disabled={busy} aria-label={t('entry.save')}><Check size={18} /></button>
                  <button type="button" className="icon-btn" onClick={() => setEditing(null)} aria-label={t('common.cancel')}><X size={18} /></button>
                </>
              ) : (
                <>
                  <div className="min-w-0 flex-1">
                    <div className="truncate text-sm font-semibold text-ink" title={p.name}>{p.name}</div>
                    <div className="text-xs text-muted tabular-nums">{t('adm.split.n', { n: p.payments })} · {money(p.total)}</div>
                  </div>
                  <button type="button" className="icon-btn" onClick={() => setEditing({ id: p.id, name: p.name })} aria-label={t('adm.place.rename')} title={t('adm.place.rename')}><Pencil size={16} /></button>
                  <button
                    type="button"
                    className={`inline-flex shrink-0 items-center gap-1 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset ${p.is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-slate-100 text-slate-600 ring-slate-500/20'}`}
                    onClick={() => run(() => api.put(`/admin/payment-places/${p.id}`, { is_active: !p.is_active }))}
                    disabled={busy}
                    aria-pressed={p.is_active}
                  >
                    <Power size={12} /> {p.is_active ? t('adm.place.on') : t('adm.place.off')}
                  </button>
                </>
              )}
            </li>
          ))}
        </ul>
      </div>
    </Modal>
  );
}
