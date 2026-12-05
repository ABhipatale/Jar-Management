import { useState } from 'react';
import DeliveryDay from '../components/DeliveryDay';
import { ErrorBox, Field, Loader, PageHeader } from '../components/ui';
import { useSettings } from '../context/SettingsContext';
import { t } from '../i18n';
import { fmtDate, today } from '../lib/format';
import { features } from '../lib/products';
import { useApi } from '../lib/useApi';

/** "My day": the delivery boy's own numbers for any date (default today). */
export default function MySummary() {
  const { settings } = useSettings();
  const [date, setDate] = useState(today());
  const { data, loading, error, reload } = useApi('/delivery/summary', { date });

  return (
    <div className="space-y-4">
      <PageHeader title={t('dlv.sumTitle')} subtitle={t('dlv.sumSub')} />
      <section className="card !p-3.5">
        <Field label={t('dlv.date')}>
          <input type="date" className="input" value={date} max={today()} onChange={(e) => e.target.value && setDate(e.target.value)} />
        </Field>
        <p className="mt-2 text-xs text-muted">{fmtDate(date)}</p>
      </section>
      {error && <ErrorBox message={error} onRetry={reload} />}
      {loading && !data && <Loader rows={4} />}
      {data && <DeliveryDay s={data} bottles={features(settings).bottles} />}
    </div>
  );
}
