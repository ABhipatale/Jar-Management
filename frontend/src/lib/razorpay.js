// Razorpay Checkout (their payment popup), loaded only when someone pays.
const SRC = 'https://checkout.razorpay.com/v1/checkout.js';
let loading = null;

function load() {
  if (window.Razorpay) return Promise.resolve();
  loading ??= new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = SRC;
    s.onload = resolve;
    s.onerror = () => {
      loading = null;
      reject(new Error('razorpay'));
    };
    document.head.appendChild(s);
  });
  return loading;
}

/**
 * Opens Checkout for a one-time order created by our API (/billing/order).
 * Resolves with { razorpay_payment_id, razorpay_order_id, razorpay_signature } when a payment succeeds,
 * or null when the popup is closed without one.
 *
 * A failed attempt (UPI declined, wrong OTP) does NOT end it: Razorpay keeps the popup open and the
 * customer can retry, and that retry's success must still reach us. Only success or closing settles.
 */
export async function payWithRazorpay(order, { color = '#1d45d8', onFailedAttempt } = {}) {
  await load();
  return new Promise((resolve) => {
    let settled = false;
    const finish = (value) => {
      if (settled) return;
      settled = true;
      resolve(value);
    };
    const rzp = new window.Razorpay({
      key: order.key_id,
      order_id: order.order_id,
      amount: order.amount,
      currency: order.currency,
      name: order.name,
      description: order.description,
      prefill: order.prefill,
      theme: { color },
      handler: finish,
      modal: { ondismiss: () => finish(null) },
    });
    rzp.on('payment.failed', (r) => onFailedAttempt?.(r?.error?.description));
    rzp.open();
  });
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/**
 * POST the Checkout result to /billing/verify, retrying network errors and 5xx (not 4xx: those are answers).
 * Resolves with the server's reply, or null when the server could not be reached after all tries.
 */
export async function confirmPayment(api, paid, tries = 3) {
  for (let i = 0; i < tries; i++) {
    try {
      const { data } = await api.post('/billing/verify', paid);
      return data;
    } catch (err) {
      const status = err?.response?.status;
      if (status && status < 500) throw err;
      if (i < tries - 1) await sleep(1200 * (i + 1));
    }
  }
  return null;
}
