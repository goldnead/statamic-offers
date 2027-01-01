<?php

namespace Goldnead\StatamicOffers\Support;

use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Counting what was accepted.
 *
 * Deliberately hung off the *paid* event and not off the click: a click is
 * interest, and an offer whose conversion rate counts clicks flatters itself
 * every time a card is declined.
 */
class OfferAcceptance
{
    public function __construct(protected OfferMoments $moments) {}

    public function handle(PaymentPaid $event): void
    {
        $this->countFor($event->payment);
    }

    protected function countFor(Payment $payment): void
    {
        // Every line, because an order bump is a line and it was accepted just
        // as much as the thing the buyer came for.
        $handles = $payment->items->pluck('product')->push($payment->product)->unique();
        $angebote = [];

        foreach ($handles as $handle) {
            // Mit Zusatz zerlegt: `offer:x:raten3` und `offer:x:=2500` sind
            // Annahmen von `x`. Die Gebuehr zaehlt nicht, und ein Angebot
            // zaehlt je Zahlung einmal, auch wenn es zwei Zeilen hat.
            $teile = is_string($handle) ? OfferHandle::parse($handle) : null;

            if ($teile !== null && $teile->countsAsSale()) {
                $angebote[$teile->offer] = true;
            }
        }

        foreach (array_keys($angebote) as $angebot) {
            $offer = Offer::query()->where('handle', $angebot)->first();

            if ($offer === null) {
                continue;
            }

            $this->guarded(fn () => $this->countOnce($payment, $offer), 'acceptance count', $payment, $angebot);

            // Ausverkauft und die Link-Weiche: bemerkt vom Kauf, der sie
            // ausloest. Nie auf Kosten des Kaufs: wirft das hier, gibt
            // payments die Erfuellung frei, und die bezahlte Zahlung bliebe
            // unerfuellt, bei jeder Neuzustellung wieder.
            $this->guarded(fn () => $this->moments->afterSale($offer), 'sold out / short link', $payment, $angebot);
        }

        $this->guarded(fn () => $this->moments->couponOf($payment), 'coupon redeemed', $payment);
    }

    /**
     * payments stellt „bezahlt" erneut zu, wenn ein anderer Zuhörer geworfen hat. Marke und Zähler entstehen in einer Transaktion.
     * Die Marke trägt die Zahlungs-ID, weil `meta` auf Folgezahlungen kopiert wird.
     */
    protected function countOnce(Payment $payment, Offer $offer): void
    {
        $marke = DB::transaction(function () use ($payment, $offer): ?array {
            $frisch = Payment::query()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $marke = $frisch->meta['offers_counted'] ?? null;
            $gezaehlt = ($marke['payment'] ?? null) === $frisch->getKey() ? $marke['offers'] : [];

            if (in_array($offer->handle, $gezaehlt, true)) {
                return null;
            }

            $offer->recordAccepted();

            $marke = ['payment' => $frisch->getKey(), 'offers' => [...$gezaehlt, $offer->handle]];
            $frisch->meta = [...($frisch->meta ?? []), 'offers_counted' => $marke];
            $frisch->save();

            return $marke;
        });

        if ($marke === null) {
            return;
        }

        // Auch am gereichten Modell: speichert ein späterer Zuhörer `meta`, bleibt die Marke. Das Modell gilt dadurch nicht als
        // geändert, sonst schriebe sein nächstes `save()` sein altes `meta` über das, was andere inzwischen eingetragen haben.
        $sauber = ! $payment->isDirty('meta');
        $payment->meta = [...($payment->meta ?? []), 'offers_counted' => $marke];

        if ($sauber) {
            $payment->syncOriginalAttribute('meta');
        }
    }

    protected function guarded(callable $moment, string $what, Payment $payment, ?string $offer = null): void
    {
        try {
            $moment();
        } catch (Throwable $e) {
            Log::error('statamic-offers: the '.$what.' moment failed; the purchase is unaffected.', [
                'payment_id' => $payment->getKey(),
                'offer' => $offer,
                // Die Exception selbst, nicht nur ihre Meldung: Laravel schreibt
                // dann Datei, Zeile und Stack mit. Kein eigener Retry, payments
                // stellt „bezahlt" bei einem Fehler weiter oben ohnehin neu zu,
                // und jeder Moment ist idempotent.
                'exception' => $e,
            ]);
        }
    }
}
