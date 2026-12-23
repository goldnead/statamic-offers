<?php

namespace Goldnead\StatamicOffers\Tests\Feature;

use Goldnead\StatamicOffers\Models\Coupon;
use Goldnead\StatamicOffers\Models\Offer;
use Goldnead\StatamicOffers\Support\Basket;
use Goldnead\StatamicOffers\Support\CartCoupon;
use Goldnead\StatamicOffers\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

class CartCouponTest extends TestCase
{
    private const LINES = [
        ['handle' => 'shirt', 'amount_cent' => 1500, 'quantity' => 2],
        ['handle' => 'cd', 'amount_cent' => 900, 'quantity' => 1],
        ['handle' => 'noten', 'amount_cent' => 2900, 'quantity' => 2, 'price_bound' => true],
        ['handle' => 'fee', 'amount_cent' => 500, 'quantity' => 1, 'setup_fee' => true],
    ];

    private function coupon(array $overrides = []): Coupon
    {
        return Coupon::create($overrides + [
            'code' => 'SHOP', 'percent' => 15, 'active' => true, 'applies_to' => Coupon::APPLIES_CART,
        ]);
    }

    #[Test]
    public function fixed_currency_matches_the_cart_and_percent_is_currency_independent(): void
    {
        config(['statamic-payments.currency' => 'EUR']);
        $coupon = $this->coupon(['percent' => null, 'amount_cent' => 500]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'CHF'));
        $this->assertSame(500, CartCoupon::quote('SHOP', self::LINES, 'eur')['discount_cent']);
        $coupon->update(['currency' => 'chf']);
        $this->assertSame('CHF', CartCoupon::quote('SHOP', self::LINES, 'ChF')['currency']);
        $coupon->update(['percent' => 10, 'amount_cent' => null]);
        $this->assertSame(390, CartCoupon::quote('SHOP', self::LINES, 'USD')['discount_cent']);
    }

    #[Test]
    public function uses_held_by_the_same_cart_do_not_count_against_it(): void
    {
        $coupon = $this->coupon(['max_uses' => 2, 'used_count' => 2]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $this->assertSame('SHOP', CartCoupon::quote('SHOP', self::LINES, 'EUR', own: 1)['code']);

        // Only the uses. An expired code stays expired.
        $coupon->update(['ends_at' => now()->subDay()]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR', own: 1));
    }

    #[Test]
    public function invalid_lines_reject_the_entire_cart(): void
    {
        $this->coupon();
        foreach ([[-1, 1], [1, 0], [1, -1], ['1', 1], [1, 1.0], [true, 1], [1, null]] as [$amount, $quantity]) {
            $line = ['handle' => 'bad', 'amount_cent' => $amount, 'quantity' => $quantity];
            $this->assertNull(CartCoupon::quote('SHOP', [...self::LINES, $line], 'EUR'));
            $this->assertNull(CartCoupon::quote('SHOP', [...self::LINES, $line + ['price_bound' => true]], 'EUR'));
        }
    }

    #[Test]
    public function product_and_sum_overflow_reject_the_quote(): void
    {
        $this->coupon(['percent' => null, 'amount_cent' => 100]);
        $line = ['handle' => 'large', 'amount_cent' => PHP_INT_MAX, 'quantity' => 1];
        $this->assertSame(PHP_INT_MAX, CartCoupon::quote('SHOP', [$line], 'EUR')['base_cent']);
        $this->assertNull(CartCoupon::quote('SHOP', [...self::LINES, $line], 'EUR'));
        $line['quantity'] = 2;
        $this->assertNull(CartCoupon::quote('SHOP', [$line], 'EUR'));
    }

    #[Test]
    public function percentage_uses_quantities_without_sheet_music_or_setup_fees(): void
    {
        $coupon = $this->coupon();

        $this->assertSame([
            'code' => 'SHOP', 'coupon_id' => $coupon->id, 'discount_cent' => 585, 'base_cent' => 3900, 'currency' => 'EUR',
        ], CartCoupon::quote(' shop ', self::LINES, 'EUR'));
    }

    #[Test]
    public function fixed_discount_is_capped_at_the_eligible_base(): void
    {
        $coupon = $this->coupon(['percent' => null, 'amount_cent' => 6000, 'currency' => 'EUR']);
        $this->assertSame(3900, CartCoupon::quote('SHOP', self::LINES, 'EUR')['discount_cent']);
        $coupon->update(['currency' => 'CHF']);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
    }

    #[Test]
    public function offer_and_cart_scopes_are_mutually_exclusive(): void
    {
        $coupon = $this->coupon();
        $this->assertNull(Basket::make(new Offer(['handle' => 'shirt', 'amount_cent' => 1500]), [], 'SHOP')->coupon());
        $coupon->update(['offers' => ['shirt']]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $coupon->update(['applies_to' => Coupon::APPLIES_ORDER]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $coupon->update(['offers' => []]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
    }

    #[Test]
    public function only_one_claim_per_order_counts_towards_max_uses(): void
    {
        $coupon = $this->coupon(['max_uses' => 1]);
        $quote = CartCoupon::quote('SHOP', self::LINES, 'EUR');
        $this->assertSame($quote, CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $this->assertSame(0, $coupon->fresh()->used_count);

        $claim = Coupon::findOrFail($quote['coupon_id']);
        $this->assertTrue($claim->claim());
        $claim->release();
        $this->assertNotNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $this->assertTrue($claim->claim());
        $this->assertSame(1, $coupon->fresh()->used_count);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $this->assertFalse($claim->claim());
    }

    #[Test]
    public function unavailable_or_ineffective_codes_leave_usage_unchanged(): void
    {
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $coupon = $this->coupon();
        $this->assertNull(CartCoupon::quote('SHOP', array_slice(self::LINES, 2), 'EUR'));
        $this->assertNull(CartCoupon::quote('SHOP', [['handle' => 'tiny', 'amount_cent' => 1, 'quantity' => 1]], 'EUR'));
        $coupon->update(['ends_at' => now()->subDay()]);
        $this->assertNull(CartCoupon::quote('SHOP', self::LINES, 'EUR'));
        $this->assertSame(0, $coupon->fresh()->used_count);
    }

    #[Test]
    public function price_bound_bumps_stay_in_gross_but_cannot_consume_a_coupon(): void
    {
        config(['statamic-payments.products.noten-paket.price_bound' => true]);
        Offer::create(['handle' => 'noten', 'name' => 'Noten', 'product' => 'noten-paket', 'amount_cent' => 2900,
            'slot' => Offer::SLOT_BUMP, 'active' => true]);
        $main = Offer::create(['handle' => 'cd', 'name' => 'CD', 'product' => 'begleit-cd', 'amount_cent' => 1000,
            'slot' => Offer::SLOT_STANDALONE, 'bumps' => ['noten'], 'active' => true]);
        $coupon = $this->coupon(['applies_to' => Coupon::APPLIES_ORDER]);
        $this->assertSame(3750, Basket::make($main, ['noten'], 'SHOP')->netCent());

        $coupon->update(['applies_to' => Coupon::APPLIES_BUMPS]);
        $basket = Basket::make($main, ['noten'], 'SHOP');
        $this->assertSame(3900, $basket->netCent());
        $this->assertNull($basket->discount());
        $this->assertSame(0, $coupon->fresh()->used_count);
    }
}
