<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One payment method and amount of an order (spec 092). */
class OrderPayment extends Model
{
    protected $table = 'order_payments';

    public $timestamps = false;

    protected $fillable = ['order_id', 'method', 'amount'];

    // Payment methods by NF-F7's names (its R-35): cash 01, credit_card 03,
    // debit_card 04, food_voucher 10, meal_voucher 11, pix 17.
    public const METHODS = ['cash', 'credit_card', 'debit_card', 'food_voucher', 'meal_voucher', 'pix'];
}
