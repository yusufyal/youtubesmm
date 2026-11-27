'use client';

import { useEffect, useState } from 'react';
import Link from 'next/link';
import { CheckCircle, Loader2, XCircle } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import api from '@/lib/api';

interface CheckoutCompleteClientProps {
  orderNumber?: string;
}

type PaymentState = 'paid' | 'waiting' | 'review' | 'failed';

const POLL_INTERVAL_MS = 5000;
const POLL_TIMEOUT_MS = 2 * 60 * 1000;

export function CheckoutCompleteClient({ orderNumber }: CheckoutCompleteClientProps) {
  const [status, setStatus] = useState<PaymentState>('waiting');
  const [timedOut, setTimedOut] = useState(false);

  useEffect(() => {
    if (!orderNumber) return;

    let cancelled = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    const startedAt = Date.now();

    const poll = async () => {
      let next: PaymentState = 'waiting';
      try {
        next = (await api.getRetapaysStatus(orderNumber)).status;
      } catch {
        // Transient error: keep waiting and try again.
      }
      if (cancelled) return;
      setStatus(next);
      if (next === 'paid' || next === 'failed') return;
      if (Date.now() - startedAt >= POLL_TIMEOUT_MS) {
        setTimedOut(true);
        return;
      }
      timer = setTimeout(poll, POLL_INTERVAL_MS);
    };

    poll();

    return () => {
      cancelled = true;
      if (timer) clearTimeout(timer);
    };
  }, [orderNumber]);

  const actions = (
    <div className="flex flex-col gap-2 pt-4">
      <Link href="/dashboard/orders">
        <Button className="w-full">View My Orders</Button>
      </Link>
      <Link href="/services">
        <Button variant="outline" className="w-full">
          Continue Shopping
        </Button>
      </Link>
    </div>
  );

  let icon = <CheckCircle className="h-10 w-10 text-green-600" />;
  let iconBg = 'bg-green-100 dark:bg-green-900';
  let title = 'Order Confirmed!';
  let description = 'Thank you for your purchase. Your order is being processed.';
  let body: React.ReactNode = (
    <>
      <div className="space-y-2 text-sm text-muted-foreground">
        <p>
          Your order will start processing shortly. Delivery typically begins
          within 0-6 hours.
        </p>
      </div>
      {actions}
    </>
  );

  if (orderNumber && (status === 'waiting' || status === 'review')) {
    icon = <Loader2 className="h-10 w-10 text-green-600 animate-spin" />;
    title = 'Confirming your payment…';
    description =
      "We're confirming your payment; this page updates by itself. You can also check the order later under My Orders.";
    // Stop leaving the buyer stuck once polling has given up or the payment is under review.
    body = timedOut || status === 'review' ? actions : null;
  } else if (orderNumber && status === 'failed') {
    icon = <XCircle className="h-10 w-10 text-red-600" />;
    iconBg = 'bg-red-100 dark:bg-red-900';
    title = "Payment wasn't completed";
    description = 'If you were charged, contact support with your order number.';
    body = (
      <div className="flex flex-col gap-2 pt-4">
        <Link href="/services">
          <Button className="w-full">Back to services</Button>
        </Link>
      </div>
    );
  }

  return (
    <div className="container flex min-h-[60vh] items-center justify-center pt-24 pb-12">
      <Card className="w-full max-w-md text-center">
        <CardHeader>
          <div className={`mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full ${iconBg}`}>
            {icon}
          </div>
          <CardTitle className="text-2xl">{title}</CardTitle>
          <CardDescription>{description}</CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          {orderNumber && (
            <div className="rounded-lg bg-muted p-4">
              <p className="text-sm text-muted-foreground">Order</p>
              <p className="text-lg font-semibold">#{orderNumber}</p>
            </div>
          )}
          {body}
        </CardContent>
      </Card>
    </div>
  );
}
