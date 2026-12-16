<?php

declare(strict_types=1);

namespace App\Validators;

use App\Models\OrderPayment;
use Valitron\Validator;

class OrderValidator
{
    // "A reasonable limit" per docs/ROADMAP.md's v1.7.0 "Order validation" —
    // generous defaults, not values the roadmap itself specifies (spec 022).
    private const MAX_ITEM_QUANTITY = 50;
    private const MAX_NOTES_LENGTH = 500;
    private const DINING_OPTIONS = ['local', 'viagem_simples', 'viagem_vip'];
    // Build-your-own dish add-ons (spec 030).
    private const MAX_COMPONENTS = 30;
    private const MAX_COMPONENT_QUANTITY = 10;
    // Item discount (spec 058).
    private const DISCOUNT_TYPES = ['percent', 'fixed'];
    private const MAX_FIXED_DISCOUNT_CENTS = 9_999_999;
    // Order payment (spec 092).
    private const MAX_PAYMENTS = 10;

    private Validator $v;

    public function validateOrderData(array $data): bool
    {
        $this->v = new Validator($data);
        // order_number is optional: omitting it lets the server auto-assign the
        // next number for today, under a lock (see OrderRepository::allocateNextNumber()).
        $this->orderNumberRules();
        $this->v->rule('optional', 'customer_name');
        $this->v->rule('lengthMax', 'customer_name', 100);
        $this->v->rule('required', 'items');
        $this->v->rule('array', 'items');
        // Each item must have a valid id/quantity/dining_option/notes.
        // Existence/availability of the referenced menu item is checked in
        // OrderRepository::createOrder() — that's DB state, not input shape
        // (CLAUDE.md: "Validators validate input shape. Services enforce
        // business rules.") — spec 022.
        $this->v->rule(function ($field, $value, $params, $fields) {
            if (!is_array($value) || count($value) === 0) {
                return false;
            }
            foreach ($value as $item) {
                if (!isset($item['id'], $item['quantity'])) {
                    return false;
                }
                if (!is_numeric($item['id'])) {
                    return false;
                }
                if (!is_numeric($item['quantity'])) {
                    return false;
                }
                $quantity = $item['quantity'];
                if ((int) $quantity != $quantity) {
                    return false;
                } // must be an integer value
                if ((int) $quantity < 1 || (int) $quantity > self::MAX_ITEM_QUANTITY) {
                    return false;
                }
                if (isset($item['dining_option']) && !in_array($item['dining_option'], self::DINING_OPTIONS, true)) {
                    return false;
                }
                if (isset($item['notes'])) {
                    // A non-string notes value (array/number/bool) used to
                    // skip this check entirely instead of failing it (code
                    // review fix) — is_string() was a prerequisite for even
                    // attempting the length check, not a separate rejection.
                    if (!is_string($item['notes'])) {
                        return false;
                    }
                    if (mb_strlen($item['notes']) > self::MAX_NOTES_LENGTH) {
                        return false;
                    }
                }
                if (isset($item['components']) && !$this->validComponentsShape($item['components'])) {
                    return false;
                }
                if (isset($item['discount']) && !self::validDiscountShape($item['discount'])) {
                    return false;
                }
            }
            return true;
        }, 'items');
        // Checked directly, not as Valitron rules: those skip an empty value ([] or null).
        if (array_key_exists('payments', $data) && !self::validPaymentsShape($data['payments'], 1)) {
            $this->v->error('payments', 'Pagamento inválido.');
        }
        if (array_key_exists('fiscal_requested', $data) && !is_bool($data['fiscal_requested'])) {
            $this->v->error('fiscal_requested', 'fiscal_requested deve ser true ou false.');
        }
        return $this->v->validate();
    }

    /** PUT /api/orders/{id}/payment (spec 092): payments required, [] clears it. */
    public function validatePaymentUpdate(array $data): bool
    {
        $this->v = new Validator($data);
        if (!array_key_exists('payments', $data) || !self::validPaymentsShape($data['payments'], 0)) {
            $this->v->error('payments', 'Pagamento inválido.');
        }
        return $this->v->validate();
    }

    /**
     * Shape of an order's payment list (spec 092): $min to 10 entries of
     * {method, amount}, method one of NF-F7's six, amount positive with at
     * most 2 decimals. Whether it covers the total is a business rule
     * (PricingService::paymentChange()).
     */
    public static function validPaymentsShape(mixed $payments, int $min): bool
    {
        if (!is_array($payments) || !array_is_list($payments)) {
            return false;
        }
        if (count($payments) < $min || count($payments) > self::MAX_PAYMENTS) {
            return false;
        }
        foreach ($payments as $payment) {
            if (!is_array($payment) || !isset($payment['method'], $payment['amount'])) {
                return false;
            }
            if (!in_array($payment['method'], OrderPayment::METHODS, true)) {
                return false;
            }
            $cents = self::positiveHundredths($payment['amount']);
            if ($cents === null || $cents > self::MAX_FIXED_DISCOUNT_CENTS) {
                return false;
            }
        }
        return true;
    }

    public function validateOrderUpdate(array $data): bool
    {
        $this->v = new Validator($data);
        $this->orderNumberRules();
        $this->v->rule('optional', 'customer_name');
        $this->v->rule('lengthMax', 'customer_name', 100);
        return $this->v->validate();
    }

    public function validateOrderItemAdd(array $data): bool
    {
        $this->v = new Validator($data);
        $this->v->rule('required', 'menu_item_id');
        $this->v->rule('integer', 'menu_item_id');
        $this->v->rule('optional', 'quantity');
        $this->v->rule('integer', 'quantity');
        $this->v->rule('min', 'quantity', 1);
        $this->v->rule('max', 'quantity', self::MAX_ITEM_QUANTITY);
        $this->v->rule('optional', 'dining_option');
        $this->v->rule('in', 'dining_option', self::DINING_OPTIONS);
        $this->v->rule('optional', 'notes');
        $this->v->rule('lengthMax', 'notes', self::MAX_NOTES_LENGTH);
        // A line added by the kitchen starts without a discount; it can be set
        // afterwards through PATCH (spec 058).
        $this->v->rule(fn () => false, 'discount')->message('Desconto não pode ser enviado ao adicionar um item.');
        return $this->v->validate();
    }

    public function validateOrderItemUpdate(array $data): bool
    {
        $this->v = new Validator($data);
        $this->v->rule('optional', 'quantity');
        $this->v->rule('integer', 'quantity');
        $this->v->rule('min', 'quantity', 1);
        $this->v->rule('max', 'quantity', self::MAX_ITEM_QUANTITY);
        $this->v->rule('optional', 'notes');
        $this->v->rule('lengthMax', 'notes', self::MAX_NOTES_LENGTH);
        $this->v->rule('optional', 'dining_option');
        $this->v->rule('in', 'dining_option', self::DINING_OPTIONS);
        // discount: object sets it, null removes it, absent keeps it (spec 058).
        if (array_key_exists('discount', $data) && $data['discount'] !== null) {
            $this->v->rule(fn ($field, $value) => self::validDiscountShape($value), 'discount')
                ->message('Desconto inválido.');
        }
        return $this->v->validate();
    }

    /**
     * order_number (the "Senha"), when sent, is a positive integer with no
     * leading zero, up to 7 digits (spec 076) — "07" and "7" would otherwise
     * be two different senhas under the per-day unique key. A closure rather
     * than Valitron's regex rule, which would hand an array to preg_match().
     */
    private function orderNumberRules(): void
    {
        $this->v->rule('optional', 'order_number');
        $this->v->rule(
            fn ($field, $value) => (is_int($value) || is_string($value))
                && preg_match('/^[1-9][0-9]{0,6}$/D', (string) $value) === 1,
            'order_number'
        )->message('Senha deve ser um número inteiro positivo, sem zeros à esquerda.');
    }

    /**
     * Shape of an item discount (spec 058): {type: percent|fixed, value}.
     * value is a positive number (or numeric string) with at most 2 decimal
     * places — no exponent, sign or comma; percent up to 100, fixed up to
     * 99999.99 (DECIMAL(10,2) with room to spare). Whether it fits the item's
     * value and the admin's maximum is a business rule (PricingService).
     */
    public static function validDiscountShape(mixed $discount): bool
    {
        if (!is_array($discount) || !isset($discount['type'], $discount['value'])) {
            return false;
        }
        if (!in_array($discount['type'], self::DISCOUNT_TYPES, true)) {
            return false;
        }
        $hundredths = self::positiveHundredths($discount['value']);
        if ($hundredths === null) {
            return false;
        }
        $max = $discount['type'] === 'percent' ? 10000 : self::MAX_FIXED_DISCOUNT_CENTS;
        return $hundredths <= $max;
    }

    /**
     * A positive decimal with at most 2 places (number or numeric string, no
     * exponent, sign or comma) in integer hundredths, or null.
     */
    private static function positiveHundredths(mixed $value): ?int
    {
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            // JSON 12.5 arrives as a float; its shortest representation is what was typed.
            $value = (string) $value;
        } elseif (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value) !== 1) {
            return null;
        }
        $hundredths = (int) round(((float) $value) * 100);
        return $hundredths > 0 ? $hundredths : null;
    }

    /**
     * Shape of a build-your-own dish's add-on list (spec 030): a list of
     * {id, quantity}. Whether the dish accepts add-ons, and whether each
     * add-on exists/is available/is an Adicional, is DB state checked in
     * OrderRepository::createOrder().
     */
    private function validComponentsShape(mixed $components): bool
    {
        if (!is_array($components) || count($components) > self::MAX_COMPONENTS) {
            return false;
        }
        foreach ($components as $component) {
            if (!is_array($component) || !isset($component['id'], $component['quantity'])) {
                return false;
            }
            if (!is_numeric($component['id']) || !is_numeric($component['quantity'])) {
                return false;
            }
            $quantity = $component['quantity'];
            if ((int) $quantity != $quantity) {
                return false;
            }
            if ((int) $quantity < 1 || (int) $quantity > self::MAX_COMPONENT_QUANTITY) {
                return false;
            }
        }
        return true;
    }

    public function errors(): array
    {
        return $this->v->errors();
    }
}
