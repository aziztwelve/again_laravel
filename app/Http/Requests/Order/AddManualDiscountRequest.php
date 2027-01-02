<?php

namespace App\Http\Requests\Order;

use App\Models\OrderManualDiscount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** Разовая ручная скидка: название, значение, % или ₽. Те же правила действуют при создании заказа. */
class AddManualDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return self::discountRules();
    }

    public function messages(): array
    {
        return self::discountMessages();
    }

    public static function discountRules(string $prefix = ''): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'max:255'],
            $prefix.'type' => ['required', Rule::in([OrderManualDiscount::TYPE_PERCENTAGE, OrderManualDiscount::TYPE_FIXED])],
            $prefix.'value' => ['required', 'numeric', 'min:0.01', 'max:9999999', function (string $attribute, mixed $value, \Closure $fail, Validator $validator) {
                $type = data_get($validator->getData(), preg_replace('/value$/', 'type', $attribute));
                if ($type === OrderManualDiscount::TYPE_PERCENTAGE && (float) $value > 100) {
                    $fail('Скидка не может быть больше 100%.');
                }
            }],
        ];
    }

    public static function discountMessages(string $prefix = ''): array
    {
        return [
            $prefix.'name.required' => 'Укажите название скидки.',
            $prefix.'name.max' => 'Название скидки слишком длинное.',
            $prefix.'type.required' => 'Выберите % или ₽.',
            $prefix.'type.in' => 'Выберите % или ₽.',
            $prefix.'value.required' => 'Укажите размер скидки.',
            $prefix.'value.numeric' => 'Размер скидки должен быть числом.',
            $prefix.'value.min' => 'Размер скидки должен быть больше нуля.',
            $prefix.'value.max' => 'Размер скидки слишком большой.',
        ];
    }
}
