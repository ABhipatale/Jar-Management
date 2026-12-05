import { useEffect, useState } from 'react';
import { Link, NavLink, Outlet } from 'react-router-dom';
import { ClipboardList, CloudOff, Droplets, Truck, UserRound, Wallet } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { useUi } from '../context/UiContext';
import { t, tx } from '../i18n';
import { logoSrc, useBranding } from '../lib/branding';
import { businessName } from '../lib/format';
import { outboxItems, subscribe, syncOutbox } from '../lib/outbox';
import { DevCredit } from './ui';

/**
 * The delivery boy's app: a small phone-first shell with four things (route, jars, collect money,
 * my day). Offline entries wait in the outbox and are sent when the phone is online again.
 * What he may open is also enforced by the server (see EnsureRoleAccess), not just hidden here.
 */
export default function DeliveryLayout() {
  const { user } = useAuth();
  const { settings } = useSettings();
  const branding = useBranding();
  const { toast } = useUi();
  const [online, setOnline] = useState(navigator.onLine);
  const [queue, setQueue] = useState(outboxItems);

  useEffect(() => {
    const unsub = subscribe(setQueue);
    const trySync = async () => {
      const n = await syncOutbox();
      if (n) toast(t(n === 1 ? 'layout.syncedOne' : 'layout.synced', { n }));
    };
    const on = () => { setOnline(true); trySync(); };
    const off = () => setOnline(false);
    window.addEventListener('online', on);
    window.addEventListener('offline', off);
    trySync();
    const timer = setInterval(trySync, 30000);
    return () => {
      unsub();
      window.removeEventListener('online', on);
      window.removeEventListener('offline', off);
      clearInterval(timer);
    };
  }, [toast]);

  const nav = [
    { to: '/', label: t('dlv.nav.route'), icon: Truck, end: true },
    { to: '/entry', label: t('dlv.nav.entry'), icon: Droplets },
    { to: '/payments/new', label: t('dlv.nav.collect'), icon: Wallet },
    { to: '/summary', label: t('dlv.nav.summary'), icon: ClipboardList },
  ];
  const logo = logoSrc(branding);

  return (
    <div className="min-h-dvh bg-app">
      <header className="no-print sticky top-0 z-30 border-b border-line bg-surface/95 backdrop-blur-md pt-safe">
        <div className="mx-auto flex h-14 max-w-2xl items-center gap-2.5 px-4">
          {logo && <img src={logo} alt="" className="h-8 w-8 shrink-0 rounded-lg object-contain" />}
          <div className="min-w-0 flex-1 leading-tight">
            <div className="truncate text-[15px] font-semibold text-ink">{businessName(settings)}</div>
            <div className="truncate text-xs text-muted">{user?.name}</div>
          </div>
          <Link to="/account" className="icon-btn" aria-label={t('dlv.account')} title={t('dlv.account')}>
            <UserRound size={21} />
          </Link>
        </div>
        {(!online || queue.length > 0) && (
          <div className={`flex w-full items-center justify-center gap-2 px-4 py-1.5 text-sm font-medium text-white ${queue.some((q) => q.error) ? 'bg-red-600' : 'bg-amber-500'}`}>
            <CloudOff size={15} />
            {!online ? tx('layout.offline') : ''}
            {queue.length > 0 && t(queue.length === 1 ? 'layout.waitingOne' : 'layout.waiting', { n: queue.length })}
          </div>
        )}
      </header>

      <main className="main-above-nav mx-auto max-w-2xl px-4 pt-4">
        <Outlet />
        <DevCredit className="mt-8" />
      </main>

      <nav className="no-print pb-safe fixed inset-x-0 bottom-0 z-40 border-t border-line bg-surface/95 backdrop-blur-md" aria-label={t('layout.menu')}>
        <div className="mx-auto grid h-16 max-w-2xl grid-cols-4">
          {nav.map((n) => (
            <NavLink
              key={n.to}
              to={n.to}
              end={n.end}
              className={({ isActive }) => `relative flex h-16 flex-col items-center justify-center gap-1 text-[11px] font-medium leading-none ${isActive ? 'text-brand-700' : 'text-slate-500'}`}
            >
              {({ isActive }) => (
                <>
                  {isActive && <span className="absolute inset-x-5 top-0 h-[2.5px] rounded-b-full bg-brand-600" />}
                  <n.icon size={21} strokeWidth={isActive ? 2.3 : 1.9} />
                  <span className={isActive ? 'font-semibold' : ''}>{n.label}</span>
                </>
              )}
            </NavLink>
          ))}
        </div>
      </nav>
    </div>
  );
}
