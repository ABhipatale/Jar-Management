import { useState } from 'react';
import { KeyRound, LogOut } from 'lucide-react';
import api, { errorMessage } from '../api/client';
import { ThemeSwitch } from '../components/Layout';
import { Field, PageHeader, Segmented } from '../components/ui';
import { useAuth } from '../context/AuthContext';
import { useUi } from '../context/UiContext';
import { LANGS, lang, setLang, t } from '../i18n';
import { outboxItems } from '../lib/outbox';

/** The delivery boy's own account: language, theme, password and logout. */
export default function Account() {
  const { user, logout } = useAuth();
  const { toast, confirm } = useUi();
  const [pw, setPw] = useState({ current_password: '', password: '', password_confirmation: '' });
  const [busy, setBusy] = useState(false);

  const save = async (e) => {
    e.preventDefault();
    setBusy(true);
    try {
      const { data } = await api.put('/me/password', pw);
      toast(data.message);
      setPw({ current_password: '', password: '', password_confirmation: '' });
    } catch (err) {
      toast(errorMessage(err), 'error');
    } finally {
      setBusy(false);
    }
  };

  const doLogout = async () => {
    if (outboxItems().length && !(await confirm({ message: t('layout.logoutConfirm'), confirmText: t('nav.logout') }))) return;
    logout();
  };

  return (
    <div className="space-y-4">
      <PageHeader title={t('dlv.account')} subtitle={`${user?.name} · ${user?.mobile || ''}`} />

      <section className="card space-y-3">
        <Field group label={t('dlv.language')}>
          <Segmented value={lang} onChange={(v) => v !== lang && setLang(v)} options={Object.entries(LANGS).map(([value, label]) => ({ value, label }))} />
        </Field>
        <Field group label={t('dlv.theme')}>
          <ThemeSwitch />
        </Field>
      </section>

      <form onSubmit={save} className="card space-y-3">
        <h2 className="flex items-center gap-2 font-semibold text-ink"><KeyRound size={17} className="text-muted" /> {t('dlv.changePw')}</h2>
        <Field label={t('dlv.curPw')}>
          <input className="input" type="password" autoComplete="current-password" value={pw.current_password} onChange={(e) => setPw({ ...pw, current_password: e.target.value })} required />
        </Field>
        <Field label={t('dlv.newPw')}>
          <input className="input" type="password" autoComplete="new-password" value={pw.password} onChange={(e) => setPw({ ...pw, password: e.target.value })} required minLength={6} />
        </Field>
        <Field label={t('dlv.confirmPw')}>
          <input className="input" type="password" autoComplete="new-password" value={pw.password_confirmation} onChange={(e) => setPw({ ...pw, password_confirmation: e.target.value })} required minLength={6} />
        </Field>
        <button className="btn-primary w-full" disabled={busy}>{t('dlv.savePw')}</button>
      </form>

      <button type="button" className="btn-light w-full text-red-600" onClick={doLogout}>
        <LogOut size={17} /> {t('nav.logout')}
      </button>
    </div>
  );
}
