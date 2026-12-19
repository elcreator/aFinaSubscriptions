# Scheduler

`php artisan afsub:tick` runs every minute through the aFina schedule. Each step is bounded and safe to repeat. The tick never charges. It:

- lets deadlines pass;
- asks the provider cancel of a refund that ended access before the process stopped, once (no money moves);
- records refunds aFina failed after they ended access, and queues one operator mail per failed refund or cancel attempt;
- ends access for subscriptions whose grace window ran out, without calling the provider (only the provider's dunning ends billing);
- reads back scheduled changes that are still shown after their time;
- settles waiting periods;
- re-applies allocations that the kernel only reserved, from the package's own periods, least recently tried first (the kernel's `held()` has no cursor, so unrelated held invoices could fill its page);
- retries due `aFinaSubscriptions.ConsentRecorded` confirmations and counts those still undelivered (`unannounced`);
- purges consent evidence past its retention;
- deletes payer addresses no order can need any more ([Data subjects](privacy.md#how-long-the-payers-address-is-kept));
- queues the dunning mails that fell due and sends due mails.
