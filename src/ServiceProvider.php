<?php

namespace Goldnead\StatamicOffers;

use Goldnead\BrandContext\Http\Middleware\GuardSetup;
use Goldnead\BrandContext\Map\MapObjectRegistry;
use Goldnead\BrandContext\Settings\SettingsRegistry;
use Goldnead\StatamicOffers\Actions\ActivateCoupon;
use Goldnead\StatamicOffers\Actions\DeactivateCoupon;
use Goldnead\StatamicOffers\Contracts\BoxAudience;
use Goldnead\StatamicOffers\Contracts\SeatAccess;
use Goldnead\StatamicOffers\Http\Controllers\Cp\CouponActionsController;
use Goldnead\StatamicOffers\Http\Controllers\Cp\CouponsController;
use Goldnead\StatamicOffers\Http\Controllers\Cp\OffersController;
use Goldnead\StatamicOffers\Integrations\EntitlementsSeatAccess;
use Goldnead\StatamicOffers\Integrations\Map\ContentBoxMapObjects;
use Goldnead\StatamicOffers\Integrations\Map\OfferMapObjects;
use Goldnead\StatamicOffers\Integrations\WebhookManager\WebhookManagerBridge;
use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicOffers\Query\Scopes\Filters\CouponActive;
use Goldnead\StatamicOffers\Query\Scopes\Filters\CouponLive;
use Goldnead\StatamicOffers\Query\Scopes\Filters\OfferSlot;
use Goldnead\StatamicOffers\Support\CouponUses;
use Goldnead\StatamicOffers\Support\DefaultBoxAudience;
use Goldnead\StatamicOffers\Support\OfferHandle;
use Goldnead\StatamicOffers\Support\SeatPools;
use Goldnead\StatamicOffers\Support\Settings;
use Goldnead\StatamicOffers\Support\Setup;
use Goldnead\StatamicPayments\Cp\SuiteNav;
use Goldnead\StatamicPayments\Integrations\EntitlementsBridge;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Illuminate\Support\Facades\Log;
use Statamic\Actions\Action;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Facades\Utility;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Query\Scopes\Scope;

class ServiceProvider extends AddonServiceProvider
{
    protected $viewNamespace = 'statamic-offers';

    /**
     * Listed rather than left to the folder scan: autoloading resolves the
     * addon through the manifest, which is exactly what is missing in a package
     * test suite. A filter that is not registered does not fail loudly — it
     * simply never appears on the screen.
     *
     * @var list<class-string<Scope>>
     */
    protected $scopes = [
        CouponActive::class,
        CouponLive::class,
        OfferSlot::class,
    ];

    /**
     * @var list<class-string<Action>>
     */
    protected $actions = [
        ActivateCoupon::class,
        DeactivateCoupon::class,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $vite = [
        'hotFile' => __DIR__.'/../dist/hot',
        'publicDirectory' => 'dist',
        'input' => ['resources/js/cp.js', 'resources/css/cp.css'],
    ];

    /**
     * Ausdruecklich, damit die Datei auch in einer Paket-Testumgebung geladen
     * wird, wo der Ordner des Addons nicht ueber das Manifest aufzuloesen ist.
     *
     * @var array<string, string>
     */
    protected $routes = [
        'web' => __DIR__.'/../routes/web.php',
    ];

    /**
     * The parent boots config off the addon directory, which is resolved
     * through the manifest and comes up empty in package test suites.
     */
    protected $config = false;

    public function register()
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/statamic-offers.php', 'statamic-offers');

        // Wer einem angenommenen Platz den Zugang gibt. Ein Vertrag, damit eine
        // Site ohne statamic-entitlements ihren eigenen Weg einhaengen kann
        // (und ein Test eine Attrappe).
        $this->app->bindIf(SeatAccess::class, EntitlementsSeatAccess::class);

        // Wer einen Inhalts-Kasten sehen darf. Eine Site hängt hier ihre eigene
        // Regel ein (ein Merkmal aus einem Klick-Link, ein Cookie).
        $this->app->bindIf(BoxAudience::class, DefaultBoxAudience::class);

        // Singleton, damit die Boot-Sperre der Brücke auch für den Retry gilt.
        $this->app->singleton(WebhookManagerBridge::class);

        // Registered here rather than in `bootAddon()`, which only runs when
        // the addon is discovered through the manifest. Without it an offer
        // resolves to nothing and simply cannot be bought — a failure that
        // looks like a missing product rather than a missing registration.
        $this->bootCatalogue();
    }

    public function boot()
    {
        parent::boot();

        // Diesem Addon seine Einstellungen bei der gemeinsamen Schicht
        // anmelden. Speicher, Formular, Validierung und Rechteprüfung stellt
        // `statamic-brand-context`; hier steht nur die Feldliste
        // (Support\Settings).
        //
        // In `boot()`, nicht in `bootAddon()`, und das ist keine Stilfrage:
        // brand-context schiebt die gespeicherten Überschreibungen aus einem
        // `app->booted()`-Callback auf die Config, damit vorher jeder Provider
        // seine Runde hatte. `bootAddon()` läuft selbst aus einem
        // `app->booted()`-Callback (Statamics AppServiceProvider), und welcher
        // von beiden zuerst feuert, hängt an der Ladereihenfolge der Pakete.
        // Eine Anmeldung dort erreichte die Live-Config auf manchen
        // Installationen und auf anderen nicht.
        $this->app->make(SettingsRegistry::class)->register(Settings::class);

        // Angebote als Ziel der Funnel-Karte. Dieselbe Stelle wie die
        // Einstellungen: in boot(), weil brand-context die Registry dort
        // erwartet. Eine Installation ohne brand-context gibt es nicht
        // (Pflicht in composer.json).
        $this->app->make(MapObjectRegistry::class)->register(OfferMapObjects::class);
        $this->app->make(MapObjectRegistry::class)->register(ContentBoxMapObjects::class);

        // Aus boot() eingereiht, nicht aus bootAddon(): dort feuerte ein
        // verschachteltes `booted()` sofort, womöglich vor dem bootAddon()
        // des Webhook-Managers.
        $this->registerWebhookManagerBridge();
    }

    /**
     * Angebots-Ereignisse als Auslöser im Webhook-Manager, wenn der
     * installiert ist. Ein Versuch nach dem Booten und einer ganz am Ende der
     * Schlange, für Installationen, auf denen der erste noch zu früh kommt.
     */
    protected function registerWebhookManagerBridge(): self
    {
        $boot = function (): void {
            $this->app->make(WebhookManagerBridge::class)->boot($this->app->make('events'));
        };

        $this->app->booted(function () use ($boot): void {
            $boot();
            $this->app->booted($boot);
        });

        return $this;
    }

    public function bootAddon()
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'statamic-offers');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        // Ausdruecklich, aus demselben Grund wie `$routes`: der Namensraum der
        // Elternklasse loest ueber das Manifest auf.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'statamic-offers');

        Payment::created([app(CouponUses::class), 'claimCart']);

        $this->bootUtilities();
        $this->bootNavigation();
        $this->bootPermissions();

        $this->publishes([
            __DIR__.'/../config/statamic-offers.php' => config_path('statamic-offers.php'),
        ], 'statamic-offers-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'statamic-offers-migrations');
    }

    /**
     * Teach the payment catalogue about offers.
     *
     * `offer:fruehling-upsell` then resolves to a priced thing like any product
     * does, so the checkout, the follow-up charge and every guard around them
     * keep working untouched — and the price still never comes from a request,
     * which is the whole reason this indirection exists instead of a parameter.
     */
    protected function bootCatalogue(): self
    {
        // Handles currently being resolved. An offer whose *product* is another
        // offer would otherwise ask the catalogue, which asks this resolver,
        // which asks the offer — until the process runs out of memory. It is
        // reachable by a hand-made POST, by an import, by a seed; and once such
        // a row exists, the listing you would delete it from dies too, because
        // every row asks whether it is sellable.
        $resolving = [];

        Catalogue::extend(function (string $handle) use (&$resolving): ?array {
            $prefix = Offer::prefix();

            if (! str_starts_with($handle, $prefix)) {
                return null;
            }

            if (isset($resolving[$handle])) {
                return null;
            }

            $resolving[$handle] = true;

            try {
                return $this->resolveOffer($handle, $prefix);
            } finally {
                unset($resolving[$handle]);
            }
        });

        return $this;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function resolveOffer(string $handle, string $prefix): ?array
    {
        // `offer:choiraccelerator:raten3` — das Angebot, und darin die
        // gewaehlte Zahlweise.
        //
        // Getrennt wird am **letzten** Doppelpunkt, nicht am ersten: der
        // Praefix ist schon ab, und ein Angebots-Handle ist ein Slug ohne
        // Doppelpunkt. Der Schluessel steht hinten, weil das Angebot ohne ihn
        // dieselbe Zeichenkette bleibt wie vorher — `offer:choiraccelerator`
        // loest heute und morgen dasselbe auf, und eine Zahlung von gestern
        // findet ihr Angebot unveraendert wieder.
        //
        // Seit 1.12 zerlegt das {@see OfferHandle}, und mit ihm zwei weitere
        // Zusaetze: `:=2500` (frei gewaehlter Betrag) und `:+setup` (die
        // Einrichtungsgebuehr als eigene Zeile). Ein Zusatz, den das Paket nicht
        // kennt, ist nichts, und nicht „dann eben das Angebot".
        $teile = OfferHandle::parse($handle);

        if ($teile === null) {
            return null;
        }

        $optionKey = $teile->option;

        $offer = Offer::query()
            ->where('handle', $teile->offer)
            ->first();

        if (! $offer || ! $offer->isSellable()) {
            return null;
        }

        if ($teile->setupFee) {
            return $this->resolveSetupFee($offer);
        }

        // **Ein Betrag nur dort, wo die Person im Control Panel ihn erlaubt
        // hat.** An einem Festpreis-Angebot waere `:=1` sonst der Weg, jedes
        // Angebot fuer einen Cent zu kaufen. Und ein frei waehlbares Angebot
        // ohne Betrag im Handle kostet seinen Mindestpreis, nicht mehr.
        if ($teile->amountCent !== null && ! $offer->acceptsAmount($teile->amountCent)) {
            return null;
        }

        // Ein Schluessel, den dieses Angebot nicht fuehrt, ist **nichts**, und
        // nicht „dann eben der Grundpreis". Eine geloeschte Option, ein alter
        // Link, ein Tippfehler im Formular: in allen drei Faellen waere ein
        // stiller Rueckfall eine Abbuchung ueber einen Betrag, den niemand
        // ausgewaehlt hat. `Checkout::start()` verweigert bei `null` laut.
        $option = $optionKey === null ? null : $offer->pricingOption($optionKey);

        if ($optionKey !== null && $option === null) {
            return null;
        }

        // The product underneath, with the offer's own overrides on top.
        //
        // An offer is "a product, presented" — the class docblock says so, and
        // amountCent()/currency() already fall through to the product when the
        // offer has no opinion. Everything else about the thing being sold
        // belongs to the product and always did: whether it is digital, which
        // tax class applies, what access it grants.
        //
        // Returning only name and price is what broke the family. `digital`
        // and the tax class live on the product, so an invoice for an offer
        // purchase could not be written at all; `grants` lives there too, so
        // nobody who bought through an offer received the access they paid
        // for. Both failed silently — one produced no document, the other no
        // entitlement, and neither said anything.
        //
        // Merged in this order on purpose: the offer wins where it has an
        // opinion (its own name, its own discounted price), and inherits
        // everything it has none about. Inventing tax facts for an offer is
        // exactly what must not happen, and inheriting them from the product
        // the offer points at is the only answer that cannot be a guess.
        $product = (array) (app(Catalogue::class)->find($offer->product) ?? []);

        // `handle` would name the underlying product, and this line is the
        // offer. Dropped rather than overwritten so that Catalogue::find()
        // sets it, once, from the handle it was asked about.
        unset($product['handle']);

        // The subscription keys are NOT inherited, and that is a decision
        // rather than an oversight.
        //
        // Inheriting them was the accidental effect of merging the whole
        // product array, and it would have decided something about money that
        // nobody asked: `Subscriptions::start('offer:x')` was a guaranteed
        // no-op before (no `interval` in the resolver's answer) and would
        // suddenly open a running subscription whose recurring amount is the
        // *offer* price — the discount, forever. `trial_amount_cent` would
        // ride along unconverted on top of that, and silently vanish once it
        // reached the offer's price.
        //
        // "An upsell at €12 for a €29 product" says nothing about what the
        // second month costs. Until somebody decides that, an offer stays a
        // one-off, which is exactly what it was before this method learned to
        // inherit.
        unset($product['interval'], $product['times'], $product['trial_days'], $product['trial_amount_cent']);

        // **Der eigene Plan des Angebots — erklaert, nicht geerbt.**
        //
        // Der Riegel darueber bleibt und ist richtig. Was er verhindert, ist
        // ein *geerbter* Rhythmus ueber einen Rabattpreis; was er nicht
        // verhindern soll, ist ein Angebot, das seine Zahlungsbedingungen
        // selbst nennt.
        //
        // Genau das ist die Antwort auf den Satz oben („until somebody decides
        // that"): steht am Angebot ein `interval`, dann hat jemand entschieden,
        // und `amount_cent` dieses Angebots ist **die Ratenhoehe** — von der
        // Person eingetragen, die den Preis auch sonst setzt.
        //
        // Damit braucht „dasselbe in drei Raten" kein zweites Produkt mehr:
        // ein Produkt, zwei Angebote. Zahlungsbedingungen sind Praesentation,
        // und Praesentation ist, wofuer es Angebote gibt.
        // **Eine gewaehlte Zahlweise ersetzt den Rhythmus des Angebots, sie
        // ergaenzt ihn nicht.** Sonst erbte eine als `einmalig` ausgewiesene
        // Option das `interval` des Angebots und wuerde monatlich abgebucht,
        // obwohl in der Kasse „einmalig" stand.
        $intervall = $option !== null
            ? (string) ($option['interval'] ?? '')
            : (is_string($offer->interval) ? trim($offer->interval) : '');

        if ($intervall !== '') {
            $product['interval'] = $intervall;

            // Nur was gesetzt ist. `Subscriptions::planFor()` liest ein
            // fehlendes `times` selbst als `null` — also als Abo — und ein
            // ausgeschriebenes `null` waere dieselbe Aussage mit mehr Zeichen.
            foreach (['times', 'trial_days', 'trial_amount_cent'] as $feld) {
                $wert = $option !== null ? ($option[$feld] ?? null) : $offer->{$feld};

                if ($wert !== null) {
                    $product[$feld] = (int) $wert;
                }
            }
        }

        // Ein Buendel gibt her, was alle seine Teile hergeben.
        //
        // **`grants` ist die Vereinigung, und das ist der Punkt eines
        // Buendels.** Wer drei Kurse in einem Kauf bezahlt, bekommt drei
        // Zugaenge. `statamic-payments` nimmt dafuer eine Liste; eine aeltere
        // Fassung daneben laesst sie an `is_string()` fallen und vergibt dann
        // gar nichts — deshalb steht die Mindestversion in der composer.json.
        //
        // **`digital` muss ueber alle Teile dasselbe sagen, sonst gibt es das
        // Buendel nicht.** Es ist keine Beschreibung des Mediums, sondern die
        // Angabe, die ueber den Leistungsort und damit ueber den Pflichthinweis
        // auf der Rechnung entscheidet (§ 3a UStG). Eine Zeile, die zur Haelfte
        // elektronisch erbracht ist, hat keinen richtigen Hinweis, und einen
        // davon zu waehlen hiesse, eine Steuerfrage zu raten. Also lieber nicht
        // verkaufbar: `null` heisst hier, `Checkout::start()` verweigert den
        // ganzen Vorgang — laut, und bevor Geld fliesst.
        //
        // Links, damit die Buendel-Fakten die des Leitprodukts schlagen: sonst
        // stuende dessen einzelnes `grants` weiter da und die uebrigen Teile
        // waeren bezahlt und nicht freigeschaltet.
        if ($offer->isBundle()) {
            $gebuendelt = $this->bundleFacts($offer);

            if ($gebuendelt === null) {
                return null;
            }

            $product = $gebuendelt + $product;

            // Und die Teile selbst, benannt.
            //
            // `product` nennt nur das Leitprodukt — das ist richtig fuer die
            // Steuerklasse der Zeile und falsch fuer jeden, der wissen muss,
            // *was* geliefert wurde. Ohne diesen Schluessel muesste ein
            // Geschwister die Angebotstabelle selbst abfragen, um vom Handle
            // auf die Teile zu kommen, und genau solche Abkuerzungen an der
            // Naht vorbei haben in dieser Familie schon zweimal still nichts
            // ausgeliefert.
            $product['products'] = $offer->productHandles();
        }

        // **Plaetze fuer Gruppen: die Kaeuferin bekommt die Zugaenge nicht
        // selbst.** `statamic-payments` vergibt, was unter `grants` steht, an
        // die Adresse der Zahlung. Bei einem Kauf ueber zehn Plaetze waere das
        // ein elfter Zugang, fuer die Person, die oft gar nicht teilnimmt. Also
        // wandert die Liste unter einen Schluessel, den payments nicht liest;
        // das Kontingent darunter vergibt sie Platz fuer Platz, siehe
        // {@see SeatPools::openFor()}.
        if (($plaetze = $offer->seatCount()) !== null) {
            $product['seats'] = $plaetze;
            $product['seat_grants'] = self::grantList($product['grants'] ?? null);
            unset($product['grants']);
        }

        // The offer's own values on the LEFT: `+` keeps the left operand for
        // duplicate keys. The other way round the product's name and full price
        // would win over the offer's, which is the whole point of an offer.
        return [
            // Der Name bleibt der des Angebots, auch bei einer Option.
            //
            // Die Rechnungszeile sagt ohnehin „Rate n von m (Gesamt X)" dazu
            // ({@see Subscriptions::instalmentLine()}), und das ist die
            // Zuordnung, die eine Buchhaltung braucht. Die Bezeichnung der
            // Option („3 Raten") ist Kassensprache: sie hilft beim Auswaehlen
            // und hat auf einem Beleg nichts verloren, den jemand in zwei
            // Jahren gegen seine Kontoauszuege haelt.
            'name' => $offer->name,
            // Bei einer Option **ihr** Betrag, und das ist die Ratenhoehe,
            // nicht der Gesamtpreis. Genauso, wie `amount_cent` am Angebot
            // seit 1.8.0 die Ratenhoehe ist, sobald ein `interval` daneben
            // steht: eine Regel, nicht zwei.
            //
            // Bei einem frei gewaehlten Betrag **dieser**, oben gegen die
            // Grenzen geprueft. Ein Abo zu freiem Betrag bucht ihn jeden Zyklus
            // ab, weil `Subscriptions` den Betrag ueber denselben Handle liest.
            'amount_cent' => match (true) {
                $option !== null => $option['amount_cent'],
                $teile->amountCent !== null => $teile->amountCent,
                default => $offer->effectiveAmountCent(),
            },
            'currency' => $offer->currency(),
            // **Wem das Angebot gehoert, und nicht wem das Produkt darunter
            // gehoert.** Verkauft wird das Angebot: dieselbe Regel wie beim
            // Namen und beim Preis eine Zeile darueber.
            //
            // Ohne diesen Schluessel liefe der Fix in `statamic-payments`
            // 1.24.1 ins Leere — schlimmer noch, der Eintrag trug bis hierher
            // die geerbte `brand_id` des Produkts aus dem `+`-Merge unten und
            // behauptete damit etwas, das das Angebot nie gesagt hat.
            //
            // Null bleibt Null und wird nicht vom Produkt aufgefuellt. Auf
            // einem Betrieb ohne Mandanten ist das jede Zeile, und drueben
            // liest {@see FollowUp::brandFor()} die Null als „nennt keine
            // Marke" und erbt die der Vorgaengerzahlung — laut, mit `info`.
            'brand_id' => (int) $offer->brand_id,
            // What the payment line will remember it was sold as. An offer
            // renamed next year must not rewrite an old order.
            'offer' => $offer->handle,
            // The handle of the thing underneath. A site declares tax classes
            // per product handle, and an offer has a handle of its own — so
            // without this the offer would silently fall to the default class
            // and put the wrong rate on a tax document. Inheriting the array
            // is not enough; the *name* it was declared under has to travel
            // too.
            'product' => $offer->product,
        ] + $product;
    }

    /**
     * Die Einrichtungsgebuehr eines Angebots als eigene Katalogzeile.
     *
     * Die Steuerfakten (`digital`, Steuerklasse ueber `product`) kommen vom
     * Produkt darunter, genau wie bei der Hauptzeile: eine Gebuehr fuer die
     * Einrichtung eines Kurses ist Teil derselben Leistung. **Nicht** geerbt
     * werden der Rhythmus (sonst kaeme die Gebuehr jeden Monat wieder) und die
     * Zugaenge (die kommen mit der Hauptzeile; ein zweiter aus derselben
     * Zahlung haette keine Bedeutung).
     *
     * @return array<string, mixed>|null
     */
    protected function resolveSetupFee(Offer $offer): ?array
    {
        $gebuehr = $offer->setupFeeCent();

        if ($gebuehr === null) {
            return null;
        }

        $product = (array) (app(Catalogue::class)->find($offer->product) ?? []);

        unset(
            $product['handle'], $product['interval'], $product['times'], $product['trial_days'],
            $product['trial_amount_cent'], $product['grants'], $product['seats'], $product['seat_grants'],
        );

        return [
            'name' => $offer->setupFeeName(),
            'amount_cent' => $gebuehr,
            'currency' => $offer->currency(),
            'brand_id' => (int) $offer->brand_id,
            'offer' => $offer->handle,
            'product' => $offer->product,
            'setup_fee' => true,
        ] + $product;
    }

    /**
     * Ein Slug, eine Liste davon, oder nichts, als Liste.
     *
     * @return list<string>
     */
    protected static function grantList(mixed $grants): array
    {
        $liste = [];

        foreach (is_array($grants) ? $grants : [$grants] as $slug) {
            if (is_string($slug) && $slug !== '') {
                $liste[] = $slug;
            }
        }

        return array_values(array_unique($liste));
    }

    /**
     * Versteht die Zugangsbruecke nebenan eine Liste von `grants`?
     *
     * Gefragt wird die Methode, nicht die Version: eine Versionsnummer aus
     * `composer.json` zu lesen heisst, der Datei zu glauben statt dem Code, und
     * die beiden gehen bei einem Fork oder einem Pfad-Repository auseinander.
     * `method_exists` sieht auch geschuetzte Methoden — dieselbe Pruefung, die
     * die Bruecke selbst fuer `renew()` macht.
     */
    protected static function siblingUnderstandsGrantLists(): bool
    {
        if (! config('statamic-payments.entitlements.enabled', false)) {
            return true;
        }

        // Against the *installed* sibling, which the analyser reads as the
        // newest one; the check is for the older ones a site may still run.
        return method_exists(EntitlementsBridge::class, 'slugsFor'); // @phpstan-ignore function.alreadyNarrowedType
    }

    /**
     * Was ein Buendel gemeinsam behauptet, oder nichts, wenn seine Teile sich
     * widersprechen.
     *
     * @return array<string, mixed>|null
     */
    protected function bundleFacts(Offer $offer): ?array
    {
        $grants = [];
        $digital = null;

        // Wem die Teile gehoeren, Handle fuer Handle. Gesammelt statt nur
        // verglichen, damit die Meldung unten sagen kann, **welches** Teil aus
        // der Reihe faellt — „ein Buendel widerspricht sich" ohne Namen zwingt
        // den Betreiber, alle Teile von Hand nachzusehen.
        $marken = [];

        foreach ($offer->productHandles() as $teilHandle) {
            $teil = app(Catalogue::class)->find($teilHandle);

            if (! is_array($teil)) {
                // `isSellable()` hat das schon geprueft. Hier steht es noch
                // einmal, damit diese Methode auch dann stimmt, wenn sie
                // irgendwann von woanders gerufen wird.
                return null;
            }

            $teilGrants = $teil['grants'] ?? null;

            foreach (is_array($teilGrants) ? $teilGrants : [$teilGrants] as $slug) {
                if (is_string($slug) && $slug !== '') {
                    $grants[] = $slug;
                }
            }

            // **Die Marke muss ueber alle Teile dasselbe sagen, sonst gibt es
            // das Buendel nicht** — dieselbe Strenge wie bei `digital` direkt
            // darunter, und aus demselben Grund. Ein Buendel ist *eine* Zeile
            // zu *einem* Preis; eine Zeile gehoert einer Marke, mit deren
            // Rechnungsserie, deren Absender und deren Umsatz. Bei zwei
            // Antworten eine zu waehlen hiesse raten, wessen Geld das ist.
            //
            // Dieselbe Lesart wie {@see FollowUp::brandFor()} drueben: eine
            // Ziffernfolge im Text zaehlt (eine Eloquent-Spalte ohne Cast
            // liefert genau die), ein Array zaehlt nicht — ein blosser
            // `(int)`-Cast machte daraus die `1`, also eine echte Marke, die es
            // zufaellig gibt.
            $rohMarke = $teil['brand_id'] ?? null;
            $teilMarke = match (true) {
                is_int($rohMarke) => $rohMarke,
                is_string($rohMarke) && ctype_digit($rohMarke) => (int) $rohMarke,
                default => 0,
            };

            if ($teilMarke < 1 && $rohMarke !== null && $rohMarke !== 0 && $rohMarke !== '0') {
                // Geschwiegen und Unsinn gesagt ist nicht dasselbe, und nur das
                // erste ist harmlos. Behandelt wird beides als Schweigen —
                // raten waere schlimmer —, aber der Grund steht laut da.
                Log::warning('statamic-offers: a bundle part names something that is not a usable brand id; it is treated as naming no brand at all.', [
                    'offer' => $offer->handle,
                    'product' => $teilHandle,
                    // Der Typ, und der Wert nur bei einem Skalar: was hier
                    // steht, kommt aus fremdem Code.
                    'brand_id_type' => get_debug_type($rohMarke),
                    'brand_id' => is_scalar($rohMarke) ? $rohMarke : null,
                ]);
            }

            // Schweigen widerspricht niemandem. Auf einem Betrieb ohne
            // Mandanten ist das jedes Teil, und dort darf ein Buendel nicht an
            // einer Frage haengen, die niemand gestellt hat.
            //
            // Gesammelt und **erst nach der Schleife** verglichen, nicht beim
            // ersten Paar abgebrochen: sonst naehme die einzige Meldung, die es
            // zu diesem Vorgang gibt, nur die bis dahin gesehenen Teile auf.
            // Wer das gemeldete Paar korrigiert, liefe bei drei Marken erneut
            // in denselben Fehler — gemeldet, ohne je vollstaendig zu sein.
            if ($teilMarke > 0) {
                $marken[$teilHandle] = $teilMarke;
            }

            if (! array_key_exists('digital', $teil)) {
                continue;
            }

            $teilDigital = (bool) $teil['digital'];

            if ($digital !== null && $digital !== $teilDigital) {
                Log::warning('statamic-offers: a bundle whose parts disagree about `digital` is not sellable; the tax note on its invoice line would have to be guessed.', [
                    'offer' => $offer->handle,
                    'products' => $offer->productHandles(),
                ]);

                return null;
            }

            $digital = $teilDigital;
        }

        // **Die Marke muss ueber alle Teile dasselbe sagen, sonst gibt es das
        // Buendel nicht** — dieselbe Strenge wie bei `digital` darueber, und
        // aus demselben Grund. Ein Buendel ist *eine* Zeile zu *einem* Preis;
        // eine Zeile gehoert einer Marke, mit deren Rechnungsserie, deren
        // Absender und deren Umsatz. Bei zwei Antworten eine zu waehlen hiesse
        // raten, wessen Geld das ist.
        if (count(array_unique($marken)) > 1) {
            Log::warning('statamic-offers: a bundle whose parts disagree about the brand they belong to is not sellable; one invoice line cannot belong to two brands.', [
                'offer' => $offer->handle,
                'products' => $offer->productHandles(),
                // Handle => Marke, und zwar aller Teile, die eine nennen.
                // „Ein Buendel widerspricht sich" ohne Namen zwingt den
                // Betreiber, alle Teile von Hand nachzusehen.
                'brands' => $marken,
            ]);

            return null;
        }

        $fakten = [];

        if ($grants !== []) {
            $fakten['grants'] = array_values(array_unique($grants));
        }

        // Kann das Geschwister nebenan ueberhaupt mehrere Zugaenge vergeben?
        //
        // Vor `statamic-payments` 1.14 nimmt `grants` nur eine Zeichenkette;
        // eine Liste faellt dort an `is_string()` heraus und vergibt **gar
        // nichts** — nicht etwa das erste Stueck. Ein Buendel wuerde also
        // bezahlt, berechnet und nie geliefert, ohne dass irgendwo ein Fehler
        // steht.
        //
        // Lieber nicht verkaufbar. Das ist unbequem und sichtbar: das Angebot
        // erscheint nicht, jemand sucht danach und findet diese Zeile im Log.
        // Die Alternative waere ein Verkauf, bei dem erst der Kaeufer merkt,
        // dass nichts ankam.
        //
        // Nur wenn Zugaenge ueberhaupt vergeben werden. Ist die Bruecke aus,
        // sagt `grants` nichts ueber diese Installation, und ein Buendel aus
        // drei Dingen ohne Zugangsverwaltung ist voellig in Ordnung.
        if (count($fakten['grants'] ?? []) > 1 && ! self::siblingUnderstandsGrantLists()) {
            Log::warning('statamic-offers: a bundle that grants several things needs statamic-payments 1.14 or newer; on this version the grants would silently arrive as none at all.', [
                'offer' => $offer->handle,
                'grants' => $fakten['grants'],
            ]);

            return null;
        }

        if ($digital !== null) {
            $fakten['digital'] = $digital;
        }

        return $fakten;
    }

    /**
     * Angebote und Gutscheine in die Seitenleiste holen.
     *
     * Sie bleiben Statamic-Utilities — dieselbe Route, dasselbe Recht. Was
     * fehlte, war der Weg dorthin: unter „Hilfsmittel" stehen sie zwischen
     * Cache und PHP-Info, und genau das hat Adrian am 03.09.2026 als verwirrend
     * gemeldet.
     *
     * Der Abschnittsname kommt aus `statamic-payments`, an dem dieses Addon
     * ohnehin haengt. Ein eigener String hier waere ein zweiter Abschnitt mit
     * fast demselben Namen, denn Statamic uebersetzt Abschnittsnamen nicht.
     */
    protected function bootNavigation(): self
    {
        Nav::extend(function ($nav) {
            // `SuiteNav` gibt es erst seit payments 1.18.0, der Constraint
            // erlaubt aelter. Ohne Wache faellt die ganze CP-Navigation mit
            // "Class not found"; mit ihr bekommt eine Installation mit
            // aelterem payments einen eigenen Abschnitt, wie booking es macht.
            $section = class_exists(SuiteNav::class)
                ? SuiteNav::section()
                : __('statamic-offers::messages.utility_nav');

            // Erst aushaengen, dann einhaengen — sonst steht jeder Bildschirm
            // zweimal da: einmal unter „Hilfsmittel", wohin `Utility::register`
            // ihn haengt, und einmal hier. Die Registrierung bleibt, sie traegt
            // Route, Recht und Middleware; nur der Eintrag unter Hilfsmittel
            // faellt weg. Der Elternpunkt heisst intern `Utilities`, das Kind
            // traegt seinen bereits uebersetzten `navTitle`.
            foreach ([
                'statamic-offers::messages.utility_nav',
                'statamic-offers::messages.coupons_utility_nav',
            ] as $schluessel) {
                $nav->remove('Tools', 'Utilities', __($schluessel));
            }

            $nav->create(__('statamic-offers::messages.utility_nav'))
                ->section($section)
                ->icon('money-cashier-price-tag')
                ->route('utilities.offers')
                ->can('access offers utility');

            $nav->create(__('statamic-offers::messages.coupons_utility_nav'))
                ->section($section)
                ->icon('media-ticket')
                ->route('utilities.coupons')
                ->can('access coupons utility');
        });

        return $this;
    }

    /**
     * Das Recht, das den Einstellungs-Abschnitt bewacht.
     *
     * Neu vergeben: dieses Addon hatte bisher keine Einstellungen. Die beiden
     * bestehenden Rechte (`access offers utility`, `access coupons utility`)
     * kommen von den Utilities und bleiben, wie sie sind — ein Umbenennen wäre
     * ein stiller Rechteentzug auf jeder Installation, die sie vergeben hat.
     *
     * Registriert wird es hier, weil die Schicht nebenan nur fragt, welches
     * Recht zu prüfen ist, und keines anlegt. Ohne diese Zeilen ist der
     * Abschnitt nur für Super-Nutzer erreichbar und in der Rechteverwaltung
     * nicht ankreuzbar.
     */
    protected function bootPermissions(): self
    {
        Permission::extend(function () {
            Permission::register('manage offers settings')
                ->label(__('statamic-offers::settings.permission'));
        });

        return $this;
    }

    protected function bootUtilities(): self
    {
        // Inside `Utility::extend`, not straight in boot: `__()` during boot
        // resolves before core's `Localize` middleware has set the user's
        // language, and the nav entry would freeze in the application locale.
        Utility::extend(function () {
            $this->registerOffersUtility();
            $this->registerCouponsUtility();
        });

        return $this;
    }

    /**
     * Coupons get their own utility, which is what buys the nav entry, the
     * `access coupons utility` permission and the `can:` middleware on every
     * route below it. A second screen hung off the offers utility would have
     * inherited the offers permission, and "may edit the words on an upsell"
     * is not the same authority as "may hand out discounts".
     */
    protected function registerCouponsUtility(): void
    {
        Utility::register('coupons')
            ->action([CouponsController::class, 'index'])
            ->title(__('statamic-offers::messages.coupons_utility_title'))
            ->navTitle(__('statamic-offers::messages.coupons_utility_nav'))
            ->icon('shopping-store-discount-percent')
            ->description(__('statamic-offers::messages.coupons_utility_description'))
            ->docsUrl('https://github.com/goldnead/statamic-offers#readme')
            ->routes(function ($router) {
                // Die Detailrouten binden `{coupon}` schon vor dem Controller
                // (Route-Model-Binding), also vor jeder Wache im Controller.
                // Die Middleware steht davor und fragt dieselbe Setup-Wache.
                $guard = GuardSetup::using(Setup::class, 'statamic-offers::messages.coupons_utility_nav', 'offer_coupons', 'offers');

                // Before the `{coupon}` routes, or "actions" is read as a
                // coupon id on the way in.
                $router->post('actions', [CouponActionsController::class, 'run'])->name('actions');
                $router->post('actions/list', [CouponActionsController::class, 'bulkActions'])->name('actions.list');
                // Same reason: "generate" must not be read as a coupon id.
                $router->post('generate', [CouponsController::class, 'generate'])->name('generate');
                // Der QR-Code eines Gutschein-Links, als Download. Nur fuer
                // Links, die der Gutschein selbst fuehrt: kein freier
                // QR-Erzeuger hinter dem Control Panel.
                $router->get('{coupon}/qr.{format}', [CouponsController::class, 'qr'])
                    ->where('format', 'svg|png')
                    ->middleware($guard)
                    ->name('qr');
                $router->post('/', [CouponsController::class, 'store'])->name('store');
                $router->patch('{coupon}', [CouponsController::class, 'update'])
                    ->middleware($guard)
                    ->name('update');
                $router->delete('{coupon}', [CouponsController::class, 'destroy'])
                    ->middleware($guard)
                    ->name('destroy');
            });
    }

    protected function registerOffersUtility(): void
    {
        Utility::register('offers')
            ->action([OffersController::class, 'index'])
            ->title(__('statamic-offers::messages.utility_title'))
            ->navTitle(__('statamic-offers::messages.utility_nav'))
            ->icon('money-cashier-price-tag')
            ->description(__('statamic-offers::messages.utility_description'))
            ->docsUrl('https://github.com/goldnead/statamic-offers#readme')
            ->routes(function ($router) {
                // Die Detailrouten binden ihre Modelle vor dem Controller
                // (Route-Model-Binding, Seats und Angebot), also vor jeder
                // Wache im Controller. Die Middleware steht davor und fragt
                // dieselbe Setup-Wache wie die Liste.
                $guard = GuardSetup::using(Setup::class, 'statamic-offers::messages.utility_nav', 'offers');

                // Kein `{offer}/edit` und kein Stack: die Detailseite ist das
                // Formular, wie beim Collection-Entry. `new` steht vor
                // `{offer}`, sonst liest der Router es als Angebotsnummer.
                //
                // `new` und nicht `create`: eine Adresse, die auf `/create`
                // endet, haelt Statamic fuer ein restful Kind und markiert
                // dann den Elternpunkt „Hilfsmittel" statt „Angebote"
                // (NavItem::currentUrlIsRestfulDescendant). Der Routenname
                // bleibt `create`.
                $router->get('new', [OffersController::class, 'create'])->name('create');
                $router->post('/', [OffersController::class, 'store'])->name('store');
                // Plaetze: Verwaltungslink neu senden, einen Platz zurueckholen.
                // Vor `{offer}`, sonst liest der Router „seats" als Angebot.
                $router->post('seats/{pool}/resend', [OffersController::class, 'resendSeats'])
                    ->whereNumber('pool')
                    ->middleware($guard)
                    ->name('seats.resend');
                $router->post('seats/{pool}/{seat}/revoke', [OffersController::class, 'revokeSeat'])
                    ->whereNumber('pool')
                    ->whereNumber('seat')
                    ->middleware($guard)
                    ->name('seats.revoke');
                // Der QR-Code des Kurzlinks, als Download.
                $router->get('{offer}/qr.{format}', [OffersController::class, 'qr'])
                    ->where('format', 'svg|png')
                    ->middleware($guard)
                    ->name('qr');
                $router->get('{offer}', [OffersController::class, 'show'])
                    ->middleware($guard)
                    ->name('show');
                $router->patch('{offer}', [OffersController::class, 'update'])
                    ->middleware($guard)
                    ->name('update');
                $router->delete('{offer}', [OffersController::class, 'destroy'])
                    ->middleware($guard)
                    ->name('destroy');
            });
    }
}
