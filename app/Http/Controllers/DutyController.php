<?php

namespace App\Http\Controllers;

use App\Models\DutyShift;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Site public : pharmacies de garde maintenant et prochaines gardes. */
class DutyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $days = (int) ($request->validate(['days' => ['nullable', 'integer', 'between:1,31']])['days'] ?? 14);

        $shifts = DutyShift::visible()
            ->where('ends_at', '>', now())
            ->where('starts_at', '<', now()->addDays($days))
            ->with('shop:id,name,description,latitude,longitude,certified_at')
            ->orderBy('starts_at')
            ->limit(300)
            ->get()
            ->map(fn (DutyShift $d) => self::present($d));

        return response()->json([
            'now' => $shifts->where('current', true)->values(),
            'upcoming' => $shifts->where('current', false)->values(),
        ]);
    }

    public static function present(DutyShift $d): array
    {
        return [
            'id' => $d->id,
            'starts_at' => $d->starts_at->toIso8601String(),
            'ends_at' => $d->ends_at->toIso8601String(),
            'note' => $d->note,
            'current' => $d->starts_at->lte(now()) && $d->ends_at->gt(now()),
            'shop' => $d->shop?->only(['id', 'name', 'description', 'latitude', 'longitude', 'certified_at']),
        ];
    }
}
