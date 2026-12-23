<?php

namespace Goldnead\StatamicOffers\Http\Controllers\Cp;

use DateTimeInterface;
use Goldnead\StatamicOffers\Http\Resources\Cp\CouponsCollection;
use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicOffers\Offers;
use Goldnead\StatamicOffers\Support\CouponBatch;
use Goldnead\StatamicOffers\Support\QrDownload;
use Goldnead\StatamicOffers\Support\Setup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;
use Inertia\Inertia;
use RuntimeException;
use Statamic\Facades\Scope;
use Statamic\Http\Controllers\CP\CpController;
use Statamic\Http\Requests\FilteredRequest;
use Statamic\Query\Scopes\Filters\Concerns\QueriesFilters;
use Statamic\Statamic;

/**
 * Coupons in the Control Panel.
 *
 * The second writing screen in this addon, and the one with the most direct
 * line to money: every row here is permission for a stranger to pay less. The
 * rule the payment family is built on still holds — the browser sends a *code*,
 * never an amount — but that only holds as long as what a code is worth is
 * decided on this side of the wire, which is what the validation below is for.
 */
class CouponsController extends CpController
{
    use QueriesFilters;

    public const SCOPE = 'statamic-offers-coupons';

    public function index(FilteredRequest $request)
    {
        $this->authorizeAccess();

        // Two tables, because the offer picker on this screen reads the offers
        // a code may be limited to. Before the branch, so the listing's own XHR
        // is guarded too — it hits the same tables and would answer 500 behind
        // a page that rendered fine.
        if ($setup = Setup::guard(__('statamic-offers::messages.coupons_utility_nav'), 'offer_coupons', 'offers')) {
            return $setup;
        }

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return $this->json($request);
        }

        return Inertia::render('statamic-offers::Coupons/Index', [
            'listingUrl' => cp_route('utilities.coupons'),
            'storeUrl' => cp_route('utilities.coupons.store'),
            'generateUrl' => cp_route('utilities.coupons.generate'),
            // Named beside the date fields: a "valid until" typed without
            // knowing which clock it runs on ends a campaign hours early.
            'timezone' => Offers::displayTimezone(),
            'batch' => [
                'maxCount' => CouponBatch::MAX_COUNT,
                'maxPrefix' => CouponBatch::MAX_PREFIX,
                'minLength' => CouponBatch::MIN_LENGTH,
                'maxLength' => CouponBatch::MAX_LENGTH,
                'defaultLength' => CouponBatch::DEFAULT_LENGTH,
            ],
            // Without an action URL the listing renders no checkboxes and no
            // bulk toolbar, which is the difference between this screen and
            // the Entries screen a user just came from.
            'actionUrl' => cp_route('utilities.coupons.actions'),
            'filters' => Scope::filters(self::SCOPE, ['scope' => self::SCOPE]),
            'sortColumn' => 'code',
            'sortDirection' => 'asc',
            'hasAny' => Coupon::query()->exists(),
            'offers' => $this->offers(),
            'currency' => (string) config('statamic-payments.currency', 'EUR'),
            // Every label on the screen, translated here. Building them in the
            // template would work today and quietly stop working the moment
            // this addon is installed somewhere its language files are not part
            // of the Control Panel's dictionary — and a raw
            // `statamic-offers::messages.field_code` where a label belongs is
            // the loudest possible "third-party addon".
            't' => $this->strings(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeAccess();

        $coupon = Coupon::create($this->validated($request));

        return back()->with('message', __('statamic-offers::messages.coupon_saved', ['code' => $coupon->code]));
    }

    public function update(Request $request, Coupon $coupon)
    {
        $this->authorizeAccess();

        $coupon->update($this->validated($request, $coupon));

        return back()->with('message', __('statamic-offers::messages.coupon_saved', ['code' => $coupon->code]));
    }

    public function destroy(Request $request, Coupon $coupon)
    {
        $this->authorizeAccess();

        $coupon->delete();

        return back()->with('message', __('statamic-offers::messages.coupon_deleted'));
    }

    /**
     * Many codes at once. Same shape as one, minus the code, plus a count.
     */
    public function generate(Request $request, CouponBatch $batch)
    {
        $this->authorizeAccess();

        $validator = Validator::make($request->all(), [
            'count' => ['required', 'integer', 'min:1', 'max:'.CouponBatch::MAX_COUNT],
            'prefix' => ['nullable', 'string', 'max:'.CouponBatch::MAX_PREFIX, 'regex:/^\S*$/'],
            'length' => ['nullable', 'integer', 'min:'.CouponBatch::MIN_LENGTH, 'max:'.CouponBatch::MAX_LENGTH],
            'name' => ['nullable', 'string', 'max:191'],
            'percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'amount_cent' => ['nullable', 'integer', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'offers' => ['nullable', 'array'],
            'offers.*' => ['string', Rule::exists('offers', 'handle')],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => array_filter([
                'nullable', 'date', $request->filled('starts_at') ? 'after_or_equal:starts_at' : null,
            ]),
            // Nullable here means "no limit", which a batch has to ask for;
            // the form sends 1 unless somebody changes it.
            'max_uses' => ['nullable', 'integer', 'min:1'],
        ], [
            'offers.*.exists' => __('statamic-offers::messages.coupon_offers_invalid'),
        ]);

        $validator->after(fn (ValidatorInstance $validator) => $this->checkExactlyOneDiscount($validator, $request));

        $data = $validator->validate();

        try {
            $made = $batch->generate([
                'count' => (int) $data['count'],
                'prefix' => $data['prefix'] ?? null,
                'length' => isset($data['length']) ? (int) $data['length'] : null,
                'name' => $data['name'] ?? null,
                'percent' => isset($data['percent']) ? (int) $data['percent'] : null,
                'amount_cent' => isset($data['amount_cent']) ? (int) $data['amount_cent'] : null,
                'currency' => $data['currency'] ?? null,
                'offers' => (array) ($data['offers'] ?? []),
                'starts_at' => Offers::dayStart($data['starts_at'] ?? null),
                'ends_at' => Offers::dayEnd($data['ends_at'] ?? null),
                'max_uses' => array_key_exists('max_uses', $data) && $data['max_uses'] !== null ? (int) $data['max_uses'] : null,
                'active' => true,
            ]);
        } catch (QueryException $e) {
            // The database said no — a unique index the lookup did not see, a
            // connection gone. Nothing was written, the batch is one
            // transaction; the reason belongs in the log, not on the form,
            // where a driver message would be noise to the person and a
            // schema hint to anyone else.
            Log::error('statamic-offers: coupon batch failed in the database.', ['exception' => $e]);

            throw ValidationException::withMessages(['count' => __('statamic-offers::messages.coupon_batch_failed')]);
        } catch (RuntimeException $e) {
            // Nothing was written — the batch is one transaction — so the
            // person gets the reason on the form instead of a partial set.
            throw ValidationException::withMessages(['count' => $e->getMessage()]);
        }

        return back()->with('message', trans_choice('statamic-offers::messages.coupons_generated', $made->count(), [
            'count' => $made->count(),
            'prefix' => mb_strtoupper(trim((string) ($data['prefix'] ?? ''))),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request, ?Coupon $coupon = null): array
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:64', 'regex:/^\S+$/'],
            'name' => ['nullable', 'string', 'max:191'],
            // Nullable *integer* on both, so nobody can post "20,5" and have it
            // read as twenty. The "exactly one of the two" part is below, where
            // it can name both fields at once.
            'percent' => ['nullable', 'integer', 'min:1', 'max:100'],
            'amount_cent' => ['nullable', 'integer', 'min:1'],
            'currency' => ['nullable', 'string', 'size:3'],
            'offers' => ['nullable', 'array'],
            'offers.*' => ['string', Rule::exists('offers', 'handle')],
            'starts_at' => ['nullable', 'date'],
            // `after_or_equal:starts_at` compares against a *field* only while that field
            // holds a date. With `starts_at` empty, Laravel reads the rule's
            // argument as a literal date string, fails to parse it, and refuses
            // every end date on a coupon that has no start.
            'ends_at' => array_filter([
                'nullable', 'date', $request->filled('starts_at') ? 'after_or_equal:starts_at' : null,
            ]),
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'active' => ['boolean'],
            // O6: wie lange und worauf.
            'duration' => ['nullable', Rule::in(Coupon::durations())],
            'duration_cycles' => ['nullable', 'integer', 'min:2', 'max:120'],
            'applies_to' => ['nullable', Rule::in(Coupon::scopes())],
            'funnel_wide' => ['nullable', 'boolean'],
            // O4: die Zielseite des Gutschein-Links.
            'link_url' => ['nullable', 'string', 'max:2000', 'regex:#^(/|https?://)#i'],
        ], [
            'offers.*.exists' => __('statamic-offers::messages.coupon_offers_invalid'),
            'link_url.regex' => __('statamic-offers::messages.field_link_url_invalid'),
        ]);

        $validator->after(function (ValidatorInstance $validator) use ($request, $coupon) {
            $this->checkExactlyOneDiscount($validator, $request);
            $this->checkCodeIsFree($validator, $request, $coupon);

            if ($request->input('applies_to') === Coupon::APPLIES_CART && $request->input('offers')) {
                $validator->errors()->add('offers', __('statamic-offers::messages.coupon_cart_no_offers'));
            }

            // Eine Wiederholung ohne Anzahl ist keine Anweisung. Gespeichert
            // haette sie still wie „nur die erste Zahlung" gewirkt.
            if ($request->input('duration') === Coupon::DURATION_REPEATING && ! $request->filled('duration_cycles')) {
                $validator->errors()->add('duration_cycles', __('statamic-offers::messages.coupon_duration_cycles_required'));
            }
        });

        $data = $validator->validate();

        // `validate()` drops a nullable key that was never sent, so reading one
        // directly is a 500 on every client that leaves it out — which is every
        // client that is not this addon's own form.
        $data['active'] = $request->boolean('active');
        $data['currency'] = ($data['currency'] ?? null) ? mb_strtoupper($data['currency']) : null;
        $data['percent'] = $data['percent'] ?? null;
        $data['amount_cent'] = $data['amount_cent'] ?? null;
        $data['name'] = $data['name'] ?? null;
        $data['max_uses'] = $data['max_uses'] ?? null;

        // Ein Client, der die Felder nicht kennt, sagt nichts, und nichts ist
        // der Stand vor 1.12: erste Zahlung, ganzer Korb. Die Anzahl nur bei
        // `repeating`, sonst wirkte sie beim naechsten Umstellen, ohne dass
        // jemand sie bestaetigt hat.
        $data['duration'] = ($data['duration'] ?? null) ?: Coupon::DURATION_ONCE;
        $data['duration_cycles'] = $data['duration'] === Coupon::DURATION_REPEATING && isset($data['duration_cycles'])
            ? (int) $data['duration_cycles']
            : null;
        $data['applies_to'] = ($data['applies_to'] ?? null) ?: Coupon::APPLIES_ORDER;
        $data['funnel_wide'] = $request->boolean('funnel_wide');
        $data['link_url'] = trim((string) ($data['link_url'] ?? '')) ?: null;

        // Duplicates would be shown twice and counted twice; the order is kept
        // because it is the order somebody chose.
        $data['offers'] = array_values(array_unique(array_filter(
            (array) ($data['offers'] ?? []), 'is_string'
        )));

        $data['starts_at'] = $this->sameDay($coupon?->starts_at, $data['starts_at'] ?? null)
            ?? Offers::dayStart($data['starts_at'] ?? null);
        // The last day counts in full. Stored as midnight it would mean "dead
        // from the first second of the day you wrote down", which is not what
        // anybody types into a field labelled "until".
        $data['ends_at'] = $this->sameDay($coupon?->ends_at, $data['ends_at'] ?? null)
            ?? Offers::dayEnd($data['ends_at'] ?? null);

        return $data;
    }

    /**
     * The stored moment, when the form sent back the day it was shown.
     *
     * A coupon from before 1.23.2 holds its day in the application's timezone.
     * Renaming it must not move its end by two hours.
     */
    protected function sameDay(?DateTimeInterface $stored, ?string $day): ?DateTimeInterface
    {
        return $stored !== null && $day !== null && Offers::dayOf($stored)?->toDateString() === $day ? $stored : null;
    }

    /**
     * Der QR-Code eines Links dieses Gutscheins, als Download.
     *
     * `link` ist der Schluessel aus {@see Coupon::links()}, nie eine Adresse:
     * wer hier eine beliebige Adresse kodieren koennte, haette hinter dem
     * Control Panel einen QR-Erzeuger fuer fremde Links.
     */
    public function qr(Request $request, Coupon $coupon, string $format)
    {
        $this->authorizeAccess();

        $url = $coupon->linkFor((string) $request->query('link', 'page'));

        abort_if($url === null, 404);

        return QrDownload::response($url, $format, 'qr-'.mb_strtolower($coupon->code));
    }

    protected function checkExactlyOneDiscount(ValidatorInstance $validator, Request $request): void
    {
        $percent = $request->input('percent');
        $amount = $request->input('amount_cent');

        $hasPercent = $percent !== null && $percent !== '';
        $hasAmount = $amount !== null && $amount !== '';

        if ($hasPercent === $hasAmount) {
            // On both fields, because the person reading the message is looking
            // at the pair and cannot tell which half the screen means.
            $validator->errors()->add('percent', __('statamic-offers::messages.coupon_discount_exactly_one'));
            $validator->errors()->add('amount_cent', __('statamic-offers::messages.coupon_discount_exactly_one'));
        }

        // Ein Festbetrag ohne Waehrung rabattierte bis 1.21.1 jede Waehrung.
        if ($hasAmount && trim((string) $request->input('currency', '')) === '') {
            $validator->errors()->add('currency', __('statamic-offers::messages.coupon_currency_required'));
        }
    }

    /**
     * Uniqueness the way the checkout asks the question.
     *
     * A database unique index is case-sensitive on SQLite, so `FRUEHLING` and
     * `fruehling` would both be accepted — and `Coupon::findByCode()`, which
     * matches case-insensitively, would then return whichever of the two the
     * table happens to hand over first. The lookup is the authority, so the
     * check is done through it.
     */
    protected function checkCodeIsFree(ValidatorInstance $validator, Request $request, ?Coupon $coupon): void
    {
        $existing = Coupon::findByCode((string) $request->input('code'));

        if ($existing && $existing->getKey() !== $coupon?->getKey()) {
            $validator->errors()->add('code', __('statamic-offers::messages.coupon_code_taken'));
        }
    }

    protected function json(FilteredRequest $request)
    {
        $query = Coupon::query();

        if ($search = trim((string) $request->input('search', ''))) {
            $this->applySearch($query, $search);
        }

        $badges = $this->queryFilters($query, $request->filters, ['scope' => self::SCOPE]);

        [$column, $direction] = $this->order($request);
        $query->orderBy($column, $direction);

        return (new CouponsCollection($query->paginate(Statamic::cpPerPage($request->input('perPage')))))
            ->columnPreferenceKey('statamic-offers.coupons.columns')
            ->additional(['meta' => ['activeFilterBadges' => $badges]]);
    }

    protected function authorizeAccess(): void
    {
        // Through the Gate, where `Utility::register` puts the permission and
        // where the route's `can:` middleware looks. Repeated in the controller
        // because a route is a place a middleware can be forgotten, and what is
        // behind it is the discount everybody gets.
        abort_unless(Gate::allows('access coupons utility'), 403);
    }

    /**
     * @param  Builder<Coupon>  $query
     */
    protected function applySearch(Builder $query, string $term): void
    {
        // `%` and `_` are LIKE wildcards; the ESCAPE clause is spelled out
        // because SQLite, unlike MySQL and Postgres, has no default one.
        $escaped = addcslashes($term, '%_\\');

        $query->where(function (Builder $q) use ($escaped) {
            foreach (['code', 'name'] as $column) {
                $q->orWhereRaw($column." LIKE ? ESCAPE '\\'", ['%'.$escaped.'%']);
            }
        });
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function order(FilteredRequest $request): array
    {
        // A positive list: `sort` arrives in the query string and would
        // otherwise order by any column in the table, including ones the screen
        // never shows.
        $sortable = [
            'code' => 'code',
            'name' => 'name',
            'validity' => 'ends_at',
            'usage' => 'used_count',
            'active' => 'active',
        ];

        $requested = (string) $request->input('sort', 'code');
        $direction = strtolower((string) $request->input('order', 'asc')) === 'desc' ? 'desc' : 'asc';

        return [$sortable[$requested] ?? 'code', $direction];
    }

    /**
     * @return list<array<string, string>>
     */
    protected function offers(): array
    {
        // Ein Auswahlfeld, also verengt: ein Gutschein, der auf das Angebot
        // einer fremden Marke gelegt wird, ist nicht nur unsichtbar falsch, er
        // gibt beim Aufklappen deren Angebotsnamen preis.
        return Offer::query()
            ->forBrand()
            ->orderBy('name')
            ->get(['handle', 'name'])
            ->map(fn (Offer $offer) => ['value' => $offer->handle, 'label' => $offer->name])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected function strings(): array
    {
        return [
            'title' => __('statamic-offers::messages.coupons_utility_title'),
            'utilities' => __('Utilities'),
            'empty_heading' => __('statamic-offers::messages.coupons_empty_heading'),
            'empty_title' => __('statamic-offers::messages.coupons_empty_title'),
            'empty_description' => __('statamic-offers::messages.coupons_empty_description'),
            'new' => __('statamic-offers::messages.new_coupon'),
            'edit' => __('statamic-offers::messages.edit_coupon'),
            'delete_title' => __('statamic-offers::messages.coupon_delete_title'),
            // The placeholder survives translation and the row's code is put in
            // on the screen. Assembling the sentence in Javascript instead would
            // mean shipping half of it in English.
            'delete_body' => __('statamic-offers::messages.coupon_delete_body', ['code' => ':code']),
            'usage_unlimited' => __('statamic-offers::messages.coupon_usage_unlimited'),
            'field_code' => __('statamic-offers::messages.coupon_field_code'),
            'field_code_help' => __('statamic-offers::messages.coupon_field_code_help'),
            'field_name' => __('statamic-offers::messages.coupon_field_name'),
            'field_name_help' => __('statamic-offers::messages.coupon_field_name_help'),
            'field_percent' => __('statamic-offers::messages.coupon_field_percent'),
            'field_amount' => __('statamic-offers::messages.coupon_field_amount'),
            'unit_cent' => __('statamic-offers::messages.unit_cent'),
            'field_discount_help' => __('statamic-offers::messages.coupon_field_discount_help'),
            'field_currency' => __('statamic-offers::messages.coupon_field_currency'),
            'field_currency_help' => __('statamic-offers::messages.coupon_field_currency_help'),
            'field_offers' => __('statamic-offers::messages.coupon_field_offers'),
            'field_offers_help' => __('statamic-offers::messages.coupon_field_offers_help'),
            'field_offers_placeholder' => __('statamic-offers::messages.coupon_field_offers_placeholder'),
            'field_starts_at' => __('statamic-offers::messages.coupon_field_starts_at'),
            'field_ends_at' => __('statamic-offers::messages.coupon_field_ends_at'),
            'field_dates_help' => __('statamic-offers::messages.coupon_field_dates_help'),
            'field_max_uses' => __('statamic-offers::messages.coupon_field_max_uses'),
            'field_max_uses_help' => __('statamic-offers::messages.coupon_field_max_uses_help'),
            'field_active' => __('statamic-offers::messages.coupon_field_active'),
            'field_duration' => __('statamic-offers::messages.coupon_field_duration'),
            'field_duration_help' => __('statamic-offers::messages.coupon_field_duration_help'),
            'duration_once' => __('statamic-offers::messages.coupon_duration_once'),
            'duration_repeating' => __('statamic-offers::messages.coupon_duration_repeating'),
            'duration_forever' => __('statamic-offers::messages.coupon_duration_forever'),
            'field_duration_cycles' => __('statamic-offers::messages.coupon_field_duration_cycles'),
            'field_duration_cycles_help' => __('statamic-offers::messages.coupon_field_duration_cycles_help'),
            'field_applies_to' => __('statamic-offers::messages.coupon_field_applies_to'),
            'applies_order' => __('statamic-offers::messages.coupon_applies_order'),
            'applies_main' => __('statamic-offers::messages.coupon_applies_main'),
            'applies_cart' => __('statamic-offers::messages.coupon_applies_cart'),
            'applies_bumps' => __('statamic-offers::messages.coupon_applies_bumps'),
            'field_funnel_wide' => __('statamic-offers::messages.coupon_field_funnel_wide'),
            'field_funnel_wide_help' => __('statamic-offers::messages.coupon_field_funnel_wide_help'),
            'field_link_url' => __('statamic-offers::messages.coupon_field_link_url'),
            'field_link_url_help' => __('statamic-offers::messages.coupon_field_link_url_help'),
            'links' => __('statamic-offers::messages.coupon_links'),
            'links_help' => __('statamic-offers::messages.coupon_links_help', ['parameter' => Offers::couponParameter()]),
            'links_save_first' => __('statamic-offers::messages.coupon_links_save_first'),
            'link_copy' => __('statamic-offers::messages.link_copy'),
            'link_copied' => __('statamic-offers::messages.link_copied'),
            'link_download_svg' => __('statamic-offers::messages.link_download_svg'),
            'link_download_png' => __('statamic-offers::messages.link_download_png'),
            'link_qr' => __('statamic-offers::messages.link_qr'),
            'generate' => __('statamic-offers::messages.coupons_generate'),
            'generate_title' => __('statamic-offers::messages.coupons_generate_title'),
            'generate_help' => __('statamic-offers::messages.coupons_generate_help'),
            'generate_action' => __('statamic-offers::messages.coupons_generate_action'),
            'field_count' => __('statamic-offers::messages.coupon_field_count'),
            'field_prefix' => __('statamic-offers::messages.coupon_field_prefix'),
            'field_prefix_help' => __('statamic-offers::messages.coupon_field_prefix_help'),
            'field_length' => __('statamic-offers::messages.coupon_field_length'),
            'field_length_help' => __('statamic-offers::messages.coupon_field_length_help'),
            'field_name_pattern' => __('statamic-offers::messages.coupon_field_name_pattern'),
            'field_name_pattern_help' => __('statamic-offers::messages.coupon_field_name_pattern_help'),
            'field_max_uses_batch_help' => __('statamic-offers::messages.coupon_field_max_uses_batch_help'),
            'timezone_note' => __('statamic-offers::messages.timezone_note'),
            'yes' => __('statamic-offers::messages.yes'),
            'no' => __('statamic-offers::messages.no'),
            'save' => __('Save'),
            'cancel' => __('Cancel'),
            'edit_action' => __('Edit'),
            'delete_action' => __('Delete'),
        ];
    }
}
