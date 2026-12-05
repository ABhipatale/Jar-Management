import { Link } from 'react-router-dom';
import { ChevronRight, Droplets, Wallet } from 'lucide-react';
import DeliveryDay from '../components/DeliveryDay';
import { ErrorBox, SkeletonCards } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { useSettings } from '../context/SettingsContext';
import { t } from '../i18n';
import { fmtLongDate } from '../lib/format';
import { features } from '../lib/products';
import { useApi } from '../lib/useApi';
import { DeliveryToday } from './Delivery';

/** A delivery boy's home: today's route, the two things he does all day, and his day so far. */
export default function DeliveryHome() {
  const { user } = useAuth();
  const { settings } = useSettings();
  const feat = features(settings);
  const { data, error, reload } = useApi('/delivery/summary');

  return (
    <div className="space-y-5">
      <div>
        <p className="text-sm font-medium text-muted">{fmtLongDate()}</p>
        <h1 className="mt-0.5 text-2xl font-semibold tracking-tight text-ink">{t('dlv.hello', { name: user?.name?.split(' ')[0] || '' })}</h1>
        <p className="mt-1 text-sm text-muted">{t('dlv.homeSub')}</p>
      </div>

      <div className="grid grid-cols-2 gap-3">
        <Link to="/entry?type=given" className="flex flex-col items-start gap-3 rounded-2xl bg-gradient-to-br from-brand-600 to-brand-800 p-4 text-white shadow-pop transition active:scale-[.98]">
          <span className="grid h-11 w-11 place-items-center rounded-xl bg-white/15 ring-1 ring-white/25"><Droplets size={22} /></span>
          <span className="text-[16px] font-semibold leading-tight">{t('dlv.giveJar')}</span>
        </Link>
        <Link to="/payments/new" className="card card-hover flex flex-col items-start gap-3 !p-4 transition active:scale-[.98]">
          <span className="grid h-11 w-11 place-items-center rounded-xl bg-emerald-50 text-emerald-700"><Wallet size={22} /></span>
          <span className="text-[16px] font-semibold leading-tight text-ink">{t('dlv.collectPay')}</span>
        </Link>
      </div>

      {feat.routes && <DeliveryToday />}

      <section className="space-y-3">
        <div className="flex items-center justify-between">
          <h2 className="section-title">{t('dlv.todayTitle')}</h2>
          <Link to="/summary" className="inline-flex items-center gap-0.5 text-sm font-semibold text-brand-700 hover:underline">
            {t('dlv.seeAll')} <ChevronRight size={15} />
          </Link>
        </div>
        {error && <ErrorBox message={error} onRetry={reload} />}
        {!data && !error && <SkeletonCards n={4} />}
        {data && <DeliveryDay s={data} bottles={feat.bottles} />}
      </section>
    </div>
  );
}
