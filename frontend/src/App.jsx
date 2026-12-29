import { Navigate, Route, Routes } from 'react-router-dom';
import DeliveryLayout from './components/DeliveryLayout';
import Layout from './components/Layout';
import { useAuth } from './context/AuthContext';
import { t } from './i18n';
import { SettingsProvider } from './context/SettingsContext';
import Login from './pages/Login';
import Dashboard from './pages/Dashboard';
import Customers from './pages/Customers';
import CustomerForm from './pages/CustomerForm';
import CustomerDetail from './pages/CustomerDetail';
import Ledger from './pages/Ledger';
import Jars from './pages/Jars';
import DailyEntry from './pages/DailyEntry';
import Payments from './pages/Payments';
import PaymentForm from './pages/PaymentForm';
import Transactions from './pages/Transactions';
import Expenses from './pages/Expenses';
import Settings from './pages/Settings';
import Notifications from './pages/Notifications';
import Bookings from './pages/Bookings';
import Reports from './pages/reports/Reports';
import PeriodReport from './pages/reports/PeriodReport';
import CashReport from './pages/reports/CashReport';
import UdhariReport from './pages/reports/UdhariReport';
import PendingReport from './pages/reports/PendingReport';
import JarStatusReport from './pages/reports/JarStatusReport';
import ProfitReport from './pages/reports/ProfitReport';
import Broadcast from './pages/Broadcast';
import CustomerBill from './pages/CustomerBill';
import ManualBill from './pages/ManualBill';
import Account from './pages/Account';
import Delivery from './pages/Delivery';
import DeliveryHome from './pages/DeliveryHome';
import MySummary from './pages/MySummary';
import Staff from './pages/Staff';
import DeliveryRoute from './pages/DeliveryRoute';
import AdminLayout from './pages/admin/AdminLayout';
import AdminDashboard from './pages/admin/Dashboard';
import Companies from './pages/admin/Companies';
import CompanyForm from './pages/admin/CompanyForm';
import CompanyDetail from './pages/admin/CompanyDetail';
import CustomerImport from './pages/admin/CustomerImport';
import AuditLog from './pages/admin/AuditLog';
import Plans from './pages/admin/Plans';
import Billing from './pages/Billing';
import PlanExpired from './pages/PlanExpired';

/** A delivery boy cannot pay the plan: tell him to ask the owner. */
function DeliveryExpired() {
  const { logout } = useAuth();
  return (
    <div className="grid min-h-dvh place-items-center bg-app p-6">
      <div className="card max-w-sm space-y-4 text-center">
        <p className="text-ink">{t('dlv.expired')}</p>
        <button className="btn-light w-full" onClick={logout}>{t('nav.logout')}</button>
      </div>
    </div>
  );
}

export default function App() {
  const { user } = useAuth();

  if (!user) {
    return (
      <Routes>
        <Route path="*" element={<Login />} />
      </Routes>
    );
  }

  // Platform owner: the companies panel only (a company's app is opened via "Log in as company").
  if (user.role === 'super_admin') {
    return (
      <Routes>
        <Route path="admin" element={<AdminLayout />}>
          <Route index element={<AdminDashboard />} />
          <Route path="companies" element={<Companies />} />
          <Route path="companies/new" element={<CompanyForm />} />
          <Route path="companies/:id" element={<CompanyDetail />} />
          <Route path="companies/:id/edit" element={<CompanyForm />} />
          <Route path="companies/:id/import" element={<CustomerImport />} />
          <Route path="audit" element={<AuditLog />} />
          <Route path="plans" element={<Plans />} />
        </Route>
        <Route path="*" element={<Navigate to="/admin" replace />} />
      </Routes>
    );
  }

  // Delivery boy: his own small app (route, jars, collect money, my day). The server also limits what he can call.
  if (user.role === 'delivery') {
    if (user.company?.expired) return <DeliveryExpired />;
    return (
      <SettingsProvider>
        <Routes>
          <Route element={<DeliveryLayout />}>
            <Route index element={<DeliveryHome />} />
            <Route path="delivery" element={<Delivery />} />
            <Route path="delivery/:session" element={<DeliveryRoute />} />
            <Route path="entry" element={<DailyEntry />} />
            <Route path="payments/new" element={<PaymentForm />} />
            <Route path="summary" element={<MySummary />} />
            <Route path="account" element={<Account />} />
            <Route path="*" element={<Navigate to="/" replace />} />
          </Route>
        </Routes>
      </SettingsProvider>
    );
  }

  // Plan ended: only the plans screen until someone pays (every user of the company sees it).
  if (user.company?.expired) return <PlanExpired />;

  return (
    <SettingsProvider>
      <Routes>
        <Route element={<Layout />}>
          <Route index element={<Dashboard />} />
          <Route path="customers" element={<Customers />} />
          <Route path="customers/new" element={<CustomerForm />} />
          <Route path="customers/:id" element={<CustomerDetail />} />
          <Route path="customers/:id/edit" element={<CustomerForm />} />
          <Route path="customers/:id/ledger" element={<Ledger />} />
          <Route path="customers/:id/bill" element={<CustomerBill />} />
          <Route path="manual-bill" element={<ManualBill />} />
          <Route path="jars" element={<Jars />} />
          <Route path="entry" element={<DailyEntry />} />
          <Route path="payments" element={<Payments />} />
          <Route path="payments/new" element={<PaymentForm />} />
          <Route path="transactions" element={<Transactions />} />
          <Route path="expenses" element={<Expenses />} />
          <Route path="settings" element={<Settings />} />
          <Route path="billing" element={<Billing />} />
          <Route path="notifications" element={<Notifications />} />
          <Route path="bookings" element={<Bookings />} />
          <Route path="delivery" element={<Delivery />} />
          <Route path="delivery/:session" element={<DeliveryRoute />} />
          <Route path="reports" element={<Reports />} />
          <Route path="reports/daily" element={<PeriodReport kind="daily" />} />
          <Route path="reports/weekly" element={<PeriodReport kind="weekly" />} />
          <Route path="reports/monthly" element={<PeriodReport kind="monthly" />} />
          <Route path="reports/cash" element={<CashReport />} />
          <Route path="reports/udhari" element={<UdhariReport />} />
          <Route path="reports/pending" element={<PendingReport />} />
          <Route path="reports/jar-status" element={<JarStatusReport />} />
          <Route path="reports/profit" element={<ProfitReport />} />
          <Route path="broadcast" element={<Broadcast />} />
          <Route path="staff" element={<Staff />} />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Route>
      </Routes>
    </SettingsProvider>
  );
}
