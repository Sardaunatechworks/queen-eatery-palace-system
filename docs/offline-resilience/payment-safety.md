# Payment & Financial Safety Specification

## 1. Paystack Online Payments
- **Strict Online Verification:** `OrderService::createOrder` and `OrderService::recordPayment` reject `payment_method = 'paystack'` when `NODE_ROLE=local`. Browser redirects or client flags are **never** accepted as proof of payment.
- **Interrupted Attempts & Webhooks:** Online orders initiated before an outage remain `payment_status = 'pending'` until verified server-side via `PaystackService::verifyTransaction` or signed `X-Paystack-Signature` webhook (`PaymentController::webhook`). `verifyPayment()` is idempotent on `order_id` and `transaction_reference`.

## 2. Cash Payments
- Recorded atomically on Local LAN with `cashier_id`, `order_uuid`, `transaction_uuid`, unique `CASH_...` reference, timestamp, and device ID.
- Synced exact-once via `sync_inbox_ledger`; repeated worker retries never duplicate revenue rows in `transactions`.

## 3. Bank Transfers Offline
- Offline transfer claims are stored with `payment_status = 'pending'` (`payment.transfer_claimed`) and cannot mark an order `completed` until staff/admin confirms bank receipt after connectivity returns.
