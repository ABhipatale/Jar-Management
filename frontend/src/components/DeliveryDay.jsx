import { Banknote, CircleDollarSign, Droplets, HandCoins, Receipt, Smartphone, Users } from 'lucide-react';
import { StatCard } from './ui';
import { t } from '../i18n';
import { money } from '../lib/format';
import { BOTTLE, countText } from '../lib/products';

/** One delivery boy's day (from /delivery/summary or /staff/:id/summary): what he gave, and the money he took. */
export default function DeliveryDay({ s, bottles = false }) {
  return (
    <div className="space-y-3">
      <div className="hero-card">
        <span className="hero-bubble -right-6 -top-8 h-32 w-32" />
        <div className="relative">
          <p className="text-sm font-medium text-white/80">{t('dlv.handover')}</p>
          <p className="mt-1 text-[34px] font-semibold leading-none tracking-tight tabular-nums">{money(s.cash)}</p>
          <p className="mt-2 text-xs leading-relaxed text-white/75">{t('dlv.handoverHint')}</p>
        </div>
      </div>
      <div className="grid grid-cols-2 gap-3">
        <StatCard icon={Users} label={t('dlv.customers')} value={s.customers_served} tone="slate" />
        <StatCard icon={Droplets} label={t('dlv.jarsGiven')} value={s.jars_given} tone="blue" sub={bottles ? `+ ${countText(BOTTLE, s.bottles_given)}` : undefined} />
        <StatCard icon={Droplets} label={t('dlv.jarsReturned')} value={s.jars_returned} tone="purple" sub={bottles ? `+ ${countText(BOTTLE, s.bottles_returned)}` : undefined} />
        <StatCard icon={Receipt} label={t('dlv.billed')} value={money(s.amount)} tone="slate" />
        <StatCard icon={HandCoins} label={t('dlv.udhari')} value={money(s.udhari)} tone="amber" />
        <StatCard icon={CircleDollarSign} label={t('dlv.collected')} value={money(s.collected)} tone="green" />
        <StatCard icon={Smartphone} label={t('dlv.upi')} value={money(s.upi)} tone="green" />
        <StatCard icon={Banknote} label={t('dlv.bank')} value={money(s.bank)} tone="slate" />
      </div>
    </div>
  );
}
