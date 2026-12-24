<?php

declare(strict_types=1);

namespace VenPosTPV\Service\Coupon;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use VenPosTPV\Service\PrestaShop\CouponStatusLookup;

/**
 * Why the module rejected a coupon at «Validar y aplicar», for the cashier: the
 * module only says "rejected", so the coupon's state is read from PrestaShop.
 */
class CouponRejectionReason
{
    public const GENERIC = 'La tienda no acepta este cupón para esta venta: puede estar reservado a un cliente o necesitar un importe mínimo o unos productos concretos.';

    public const NO_DISCOUNT = 'Este cupón no descuenta nada en esta venta: puede ser solo para productos que no están en el ticket. No se ha gastado; puedes cobrar sin él.';

    public const GIFT_PRODUCT = 'Este cupón regala un producto y no se puede usar en el TPV. No se ha gastado; puedes cobrar sin él.';

    public const NEGATIVE_TOTAL = 'La tienda no puede cuadrar el IVA de esta venta si el vale la paga entera. No se ha gastado; reparte los artículos en dos tickets o cobra sin él.';

    /** What TPV Connect 0.10.0 answers for a valid coupon the till cannot use on this ticket. */
    private const MODULE_REFUSALS = [
        'Coupon discounts nothing on this order' => self::NO_DISCOUNT,
        'Coupon adds a gift product' => self::GIFT_PRODUCT,
        'Coupon leaves a negative order total' => self::NEGATIVE_TOTAL,
    ];

    private readonly \DateTimeZone $timezone;

    public function __construct(
        private readonly CouponStatusLookup $lookup,
        #[Autowire('%env(PS_SHOP_TIMEZONE)%')] string $shopTimezone = 'Europe/Madrid',
    ) {
        try {
            $this->timezone = new \DateTimeZone($shopTimezone);
        } catch (\Throwable) {
            $this->timezone = new \DateTimeZone('Europe/Madrid');
        }
    }

    /**
     * The cashier's sentence for a refusal the module explains itself; null for any other.
     *
     * @param string $details the module's answer
     */
    public static function ofModule(string $details): ?string
    {
        foreach (self::MODULE_REFUSALS as $answer => $reason) {
            if (str_contains($details, $answer)) {
                return $reason;
            }
        }

        return null;
    }

    public function explain(string $code, ?\DateTimeImmutable $now = null): string
    {
        $rules = $this->lookup->findByCode(trim($code));
        if ($rules === null) {
            return self::GENERIC;
        }
        $rule = reset($rules);
        if ($rule === false) {
            return 'Este código no existe en la tienda. Revisa que esté bien escrito.';
        }
        // PrestaShop dates are in the shop's timezone.
        $now = ($now ?? new \DateTimeImmutable())->setTimezone($this->timezone)->format('Y-m-d H:i:s');

        return match (true) {
            !$rule['active'] => 'Este cupón está desactivado en la tienda.',
            $rule['quantity'] <= 0 => 'Este cupón ya se ha usado.',
            $rule['date_to'] !== '' && $rule['date_to'] < $now => 'Este cupón caducó el ' . self::day($rule['date_to']) . '.',
            $rule['date_from'] !== '' && $rule['date_from'] > $now => 'Este cupón todavía no es válido: empieza el ' . self::day($rule['date_from']) . '.',
            default => self::GENERIC,
        };
    }

    private static function day(string $dateTime): string
    {
        $parts = explode('-', substr($dateTime, 0, 10));

        return \count($parts) === 3 ? $parts[2] . '/' . $parts[1] . '/' . $parts[0] : $dateTime;
    }
}
