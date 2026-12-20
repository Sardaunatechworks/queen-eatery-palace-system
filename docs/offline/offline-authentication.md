# Offline Authentication & Security Boundaries

## 1. Security Invariants
- **Zero Plaintext Secrets:** Passwords, raw session tokens, JWTs, and Paystack secret keys are **never** stored in IndexedDB, `localStorage`, or `sessionStorage`.
- **Online First:** Staff must first sign in online (`POST /api/v2/auth/login`) with valid credentials so the Cloud issues HttpOnly session cookies and verifies role/active status.

## 2. Bounded 72-Hour Offline Staff Snapshot (`src/auth/offlineAuth.ts`)
- On successful online login or `/auth/me` verification for active staff (`super_admin`, `admin`, `cashier`, `kitchen`), a non-secret snapshot is saved to `qepDb.staffSessions` with `expiresAt = now + 72 hours`.
- Staff may optionally configure a 4–8 digit **Offline Terminal Unlock PIN** in **Profile Settings**. Only `pinSalt` (16 random bytes) and `pinHash` (`SHA-256(pinSalt + ":" + pin)`) are stored.
- When Cloud is unreachable (`navigator.onLine === false` or network timeout), `LoginPage.tsx` offers **Unlock Offline Session**.
- If `expiresAt` has passed, offline unlock is denied and Cloud login is required.
- Explicit **Sign Out** calls `clearOfflineStaffSessions()`, wiping all cached offline staff sessions immediately.
