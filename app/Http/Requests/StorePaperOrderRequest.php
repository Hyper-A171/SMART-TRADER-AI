<?php

namespace App\Http\Requests;

use App\Enums\OrderSide;
use App\Enums\OrderType;
use App\Enums\TradingStyle;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaperOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'instrument_id' => ['required', 'integer', 'exists:instruments,id'],
            'side' => ['required', Rule::in([OrderSide::Buy->value, OrderSide::Sell->value])],
            'order_type' => ['required', Rule::in([OrderType::Market->value, OrderType::Limit->value])],
            'trading_style' => ['required', Rule::in([TradingStyle::Intraday->value, TradingStyle::Swing->value])],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'limit_price' => ['nullable', 'required_if:order_type,LIMIT', 'numeric', 'min:0.05'],
            'stop_loss_price' => ['nullable', 'required_if:side,BUY', 'numeric', 'min:0.05'],
            'target_price' => ['nullable', 'numeric', 'min:0.05'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'stop_loss_price.required_if' => 'A mandatory stop-loss price is required for every BUY order.',
            'limit_price.required_if' => 'A limit price is required when placing a LIMIT order.',
        ];
    }
}
