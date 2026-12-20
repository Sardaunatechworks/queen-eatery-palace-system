import React, { useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';

/**
 * Non-intrusive PWA update prompt.
 * Lets staff finish an active POS order before activating a newly deployed app shell.
 */
export const PwaUpdateBanner: React.FC = () => {
  const [waitingWorker, setWaitingWorker] = useState<ServiceWorker | null>(null);

  useEffect(() => {
    if (typeof window === 'undefined' || !('serviceWorker' in navigator)) return;

    let mounted = true;
    navigator.serviceWorker.getRegistration().then((reg) => {
      if (!reg || !mounted) return;
      if (reg.waiting) {
        setWaitingWorker(reg.waiting);
      }
      reg.addEventListener('updatefound', () => {
        const installing = reg.installing;
        if (!installing) return;
        installing.addEventListener('statechange', () => {
          if (installing.state === 'installed' && navigator.serviceWorker.controller && mounted) {
            setWaitingWorker(installing);
          }
        });
      });
    }).catch(() => {});

    return () => {
      mounted = false;
    };
  }, []);

  if (!waitingWorker) return null;

  const handleApplyUpdate = () => {
    waitingWorker.postMessage({ type: 'SKIP_WAITING' });
    navigator.serviceWorker.addEventListener('controllerchange', () => {
      window.location.reload();
    });
  };

  return (
    <div className="fixed bottom-4 right-4 z-50 bg-stone-900 text-white px-4 py-2.5 rounded-xl shadow-lg border border-stone-700 flex items-center gap-3 text-xs">
      <span>A new app update is ready.</span>
      <button
        type="button"
        onClick={handleApplyUpdate}
        className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-[#8B1E1E] hover:bg-[#A52B2B] font-semibold text-white"
      >
        <RefreshCw size={12} />
        Update When Idle
      </button>
    </div>
  );
};
