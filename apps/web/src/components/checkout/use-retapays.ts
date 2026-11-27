'use client';

import { useEffect, useState } from 'react';
import api from '@/lib/api';

export const PAYMENTS_UNAVAILABLE_MESSAGE =
  'Payments are temporarily unavailable. Please try again later.';

/** Loads Retapays availability and the USD to EUR rate once on mount. */
export function useRetapaysInfo() {
  const [info, setInfo] = useState<{ ready: boolean; rate: number | null } | null>(null);

  useEffect(() => {
    let cancelled = false;
    api
      .getRetapaysInfo()
      .then((res) => {
        if (!cancelled) setInfo(res);
      })
      .catch(() => {
        if (!cancelled) setInfo({ ready: false, rate: null });
      });
    return () => {
      cancelled = true;
    };
  }, []);

  return {
    ready: info?.ready === true,
    unavailable: info !== null && !info.ready,
    rate: info?.rate ?? null,
  };
}

/** Creates the Retapays checkout for an existing order and sends the browser to it. */
export async function redirectToRetapays(orderId: number): Promise<void> {
  const { url } = await api.startRetapaysCheckout(orderId);
  window.location.href = url;
}
