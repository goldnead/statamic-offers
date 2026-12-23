<?php

namespace Goldnead\StatamicOffers\Support;

use Goldnead\StatamicOffers\Models\Coupon;

final class CartCoupon
{
    /**
     * Quote catalogue lines in the cart currency without reserving a use.
     * Pass the discount to Payments. CouponUses claims it when the payment is created.
     *
     * @param  list<array{handle: string, amount_cent: int, quantity: int, price_bound?: bool, setup_fee?: bool}>  $lines
     * @param  int  $own  Uses that open checkouts of the same cart already hold.
     *                    Close those before the new payment is created: it claims a use again.
     * @return array{code: string, coupon_id: int, discount_cent: int, base_cent: int, currency: string}|null
     */
    public static function quote(string $code, array $lines, string $currency, int $own = 0): ?array
    {
        $coupon = Coupon::findByCode($code);

        if (! $coupon || ! $coupon->isLive($own) || $coupon->scope() !== Coupon::APPLIES_CART || $coupon->offers) {
            return null;
        }

        $currency = mb_strtoupper($currency);
        $base = 0;
        foreach ($lines as $line) {
            $total = self::lineTotal($line);
            if ($total === null) {
                return null;
            }

            if (($line['price_bound'] ?? false) || ($line['setup_fee'] ?? false)) {
                continue;
            }

            if ($total > PHP_INT_MAX - $base) {
                return null;
            }

            $base += $total;
        }

        $discount = $base - $coupon->apply($base, $currency);

        if ($discount <= 0) {
            return null;
        }

        return [
            'code' => $coupon->code,
            'coupon_id' => $coupon->id,
            'discount_cent' => $discount,
            'base_cent' => $base,
            'currency' => $currency,
        ];
    }

    private static function lineTotal(mixed $line): ?int
    {
        if (! is_array($line)) {
            return null;
        }

        $amount = $line['amount_cent'] ?? null;
        $quantity = $line['quantity'] ?? null;
        if (! is_int($amount) || $amount < 0 || ! is_int($quantity) || $quantity < 1
            || $amount > intdiv(PHP_INT_MAX, $quantity)) {
            return null;
        }

        return $amount * $quantity;
    }
}
