/**
 * Scoped Offline Staff Authentication & Permission Snapshot Manager
 *
 * Security rules:
 * - Never stores plaintext passwords or raw reusable auth tokens in IndexedDB/localStorage.
 * - Caches the last online-authenticated staff profile & permission snapshot with a
 *   strict 72-hour offline validity window.
 * - Supports an optional salted SHA-256 offline unlock PIN so staff can unlock the
 *   Windows 11 PWA during an internet outage without bypassing access control.
 * - Forces server revalidation as soon as Cloud API connectivity returns.
 */

import { qepDb, type QepLocalDatabase, type LocalStaffSession } from '../db/qepDatabase';
import type { UserProfile } from '../types';

export const OFFLINE_VALIDITY_MS = 72 * 60 * 60 * 1000; // 72 hours
const STAFF_ROLES = new Set(['super_admin', 'admin', 'cashier', 'kitchen']);

async function hashPinWithSalt(pin: string, salt: string): Promise<string> {
  const data = new TextEncoder().encode(`${salt}:${pin}`);
  if (typeof crypto !== 'undefined' && crypto.subtle) {
    const digest = await crypto.subtle.digest('SHA-256', data);
    return Array.from(new Uint8Array(digest))
      .map((b) => b.toString(16).padStart(2, '0'))
      .join('');
  }
  // Fallback for non-secure test contexts without SubtleCrypto
  let h = 2166136261;
  for (let i = 0; i < data.length; i++) {
    h ^= data[i];
    h = Math.imul(h, 16777619);
  }
  return (h >>> 0).toString(16);
}

function generateSalt(): string {
  if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    return Array.from(bytes)
      .map((b) => b.toString(16).padStart(2, '0'))
      .join('');
  }
  return Math.random().toString(36).slice(2, 18);
}

/**
 * Persist a verified online staff session snapshot for bounded offline use.
 */
export async function saveOfflineStaffSnapshot(
  profile: UserProfile,
  db: QepLocalDatabase = qepDb
): Promise<void> {
  if (!profile || !STAFF_ROLES.has(profile.role) || profile.status !== 'active') {
    return;
  }

  const now = Date.now();
  const existing = await db.staffSessions.get(String(profile.uid));

  const record: LocalStaffSession = {
    userId: String(profile.uid),
    email: profile.email,
    name: profile.name,
    role: profile.role,
    roleDisplay: profile.roleDisplay,
    status: profile.status,
    permissions: (profile.permissions as Record<string, boolean>) || {},
    pinSalt: existing?.pinSalt,
    pinHash: existing?.pinHash,
    lastOnlineVerifiedAt: new Date(now).toISOString(),
    expiresAt: new Date(now + OFFLINE_VALIDITY_MS).toISOString(),
  };

  await db.staffSessions.put(record);
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem(
      'qep_offline_actor_hint',
      JSON.stringify({ id: Number(profile.uid) || 0, name: profile.name, role: profile.role })
    );
  }
}

/**
 * Set or update an optional 4-8 digit offline unlock PIN (salted hash only).
 */
export async function setOfflineUnlockPin(
  userId: string,
  pin: string,
  db: QepLocalDatabase = qepDb
): Promise<void> {
  const cleanPin = pin.trim();
  if (!/^\d{4,8}$/.test(cleanPin)) {
    throw new Error('Offline unlock PIN must be 4 to 8 digits.');
  }

  const session = await db.staffSessions.get(String(userId));
  if (!session) {
    throw new Error('Sign in online at least once before configuring an offline PIN.');
  }

  const salt = generateSalt();
  const hash = await hashPinWithSalt(cleanPin, salt);
  await db.staffSessions.update(session.userId, { pinSalt: salt, pinHash: hash });
}

/**
 * Check whether an unexpired offline staff snapshot exists for this browser.
 */
export async function getValidOfflineStaffSession(
  emailOrId?: string,
  nowMs: number = Date.now(),
  db: QepLocalDatabase = qepDb
): Promise<LocalStaffSession | null> {
  let session: LocalStaffSession | undefined;
  if (emailOrId) {
    session =
      (await db.staffSessions.get(emailOrId)) ||
      (await db.staffSessions.where('email').equalsIgnoreCase(emailOrId.trim()).first());
  } else {
    const all = await db.staffSessions.toArray();
    all.sort((a, b) => Date.parse(b.lastOnlineVerifiedAt) - Date.parse(a.lastOnlineVerifiedAt));
    session = all[0];
  }

  if (!session || session.status !== 'active') return null;
  if (Date.parse(session.expiresAt) <= nowMs) return null;
  return session;
}

/**
 * Unlock an offline staff session using email + optional PIN (if configured).
 */
export async function unlockOfflineStaffSession(
  email: string,
  pin?: string,
  nowMs: number = Date.now(),
  db: QepLocalDatabase = qepDb
): Promise<UserProfile> {
  const session = await getValidOfflineStaffSession(email, nowMs, db);
  if (!session) {
    throw new Error(
      'No valid offline staff session found (or the 72-hour offline window expired). Connect to internet to sign in.'
    );
  }

  if (session.pinHash && session.pinSalt) {
    const candidateHash = await hashPinWithSalt((pin || '').trim(), session.pinSalt);
    if (candidateHash !== session.pinHash) {
      throw new Error('Invalid offline unlock PIN.');
    }
  }

  return {
    uid: session.userId,
    name: session.name,
    email: session.email,
    phone: '',
    role: session.role as UserProfile['role'],
    roleDisplay: session.roleDisplay,
    status: session.status as UserProfile['status'],
    permissions: session.permissions,
  };
}

/**
 * Clear cached offline staff sessions on explicit logout / lock.
 */
export async function clearOfflineStaffSessions(db: QepLocalDatabase = qepDb): Promise<void> {
  await db.staffSessions.clear();
  if (typeof localStorage !== 'undefined') {
    localStorage.removeItem('qep_offline_actor_hint');
  }
}
