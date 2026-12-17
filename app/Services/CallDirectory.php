<?php

namespace App\Services;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Models\Backoffice\CrmAccount;
use App\Models\Order;
use App\Models\Shop;
use App\Support\PhoneNumber;

/** Qui est derrière ce numéro ? Fiche commerciale, pharmacie inscrite, puis client ayant commandé. */
class CallDirectory
{
    use ShopDetails;

    /** @return array{crm_account_id: ?int, shop_id: ?int, user_id: ?int, contact_label: ?string} */
    public static function identify(?string $number): array
    {
        $none = ['crm_account_id' => null, 'shop_id' => null, 'user_id' => null, 'contact_label' => null];
        if (!$number) {
            return $none;
        }
        if ($a = CrmAccount::withPhone($number)->whereNull('archived_at')->orderByRaw('shop_id IS NULL')->first()) {
            return ['crm_account_id' => $a->id, 'shop_id' => $a->shop_id, 'contact_label' => $a->name] + $none;
        }

        // Le téléphone d'une pharmacie est écrit librement dans sa description.
        $tail = substr($number, -2);
        $self = new self;
        foreach (Shop::where('description', 'like', "%{$tail}%")->get(['id', 'name', 'description']) as $shop) {
            if (PhoneNumber::normalize($self->details($shop->description)['phone']) === $number) {
                return ['shop_id' => $shop->id, 'crm_account_id' => CrmAccount::where('shop_id', $shop->id)->value('id'), 'contact_label' => $shop->name] + $none;
            }
        }

        $digits = "REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', ''), '+', '')";
        $order = Order::with('user:id,name')->whereNotNull('user_id')->whereRaw("{$digits} LIKE ?", ['%' . substr($number, -8)])->latest('id')->limit(20)->get()
            ->first(fn ($o) => PhoneNumber::normalize($o->phone) === $number);

        return $order?->user ? ['user_id' => $order->user->id, 'contact_label' => $order->user->name] + $none : $none;
    }
}
