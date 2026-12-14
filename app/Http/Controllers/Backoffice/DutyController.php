<?php

namespace App\Http\Controllers\Backoffice;

use App\Http\Controllers\Controller;
use App\Http\Controllers\DutyController as PublicDuty;
use App\Models\Backoffice\StaffAuditLog;
use App\Models\DutyShift;
use App\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** Back-office : calendrier des pharmacies de garde (§14). Tout est journalisé. */
class DutyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'shop_id' => ['nullable', 'integer'],
        ]);
        $from = isset($f['from']) ? Carbon::parse($f['from'])->startOfDay() : now()->startOfWeek();
        $to = isset($f['to']) ? Carbon::parse($f['to'])->endOfDay() : $from->copy()->addWeeks(5)->endOfDay();
        if ($from->diffInDays($to) > 120) {
            $to = $from->copy()->addDays(120)->endOfDay();
        }

        $shifts = DutyShift::query()
            ->where('ends_at', '>', $from)
            ->where('starts_at', '<', $to)
            ->when($f['shop_id'] ?? null, fn ($q, $id) => $q->where('shop_id', $id))
            ->with('shop:id,name,description,account_status,latitude,longitude,certified_at')
            ->orderBy('starts_at')
            ->get()
            ->map(fn (DutyShift $d) => PublicDuty::present($d) + [
                'published' => $d->published,
                'created_by_name' => $d->created_by_name,
                'shop_active' => $d->shop?->account_status === 'active',
            ]);

        return response()->json([
            'from' => $from->toIso8601String(),
            'to' => $to->toIso8601String(),
            'shifts' => $shifts,
            'on_duty_now' => count(DutyShift::onDutyShopIds()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $shift = DutyShift::create($data + ['created_by_name' => $request->user()?->name]);
        StaffAuditLog::record('duty.created', $shift, null, $this->snapshot($shift), null, $shift->shop?->name);

        return response()->json(['message' => 'Garde enregistrée.', 'shift' => PublicDuty::present($shift->load('shop'))], 201);
    }

    public function update(Request $request, DutyShift $shift): JsonResponse
    {
        $old = $this->snapshot($shift);
        $shift->update($this->validated($request, $shift));
        StaffAuditLog::record('duty.updated', $shift, $old, $this->snapshot($shift), null, $shift->shop?->name);

        return response()->json(['message' => 'Garde modifiée.']);
    }

    public function destroy(DutyShift $shift): JsonResponse
    {
        StaffAuditLog::record('duty.deleted', $shift, $this->snapshot($shift), null, null, $shift->shop?->name);
        $shift->delete();

        return response()->json(['message' => 'Garde supprimée.']);
    }

    private function validated(Request $request, ?DutyShift $current = null): array
    {
        $data = $request->validate([
            'shop_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'note' => ['nullable', 'string', 'max:255'],
            'published' => ['sometimes', 'boolean'],
        ], [
            'ends_at.after' => 'La fin de la garde doit être après son début.',
        ]);

        $shop = Shop::whereKey($data['shop_id'])->where('account_status', 'active')->first();
        if (! $shop) {
            throw ValidationException::withMessages(['shop_id' => 'Choisissez une pharmacie active.']);
        }

        // Heures reçues avec leur fuseau (ISO) : ramenées au fuseau de l'application avant enregistrement.
        $start = Carbon::parse($data['starts_at'])->setTimezone(config('app.timezone'));
        $end = Carbon::parse($data['ends_at'])->setTimezone(config('app.timezone'));
        if ($start->diffInDays($end) > DutyShift::MAX_DAYS) {
            throw ValidationException::withMessages(['ends_at' => 'Une garde ne peut pas dépasser ' . DutyShift::MAX_DAYS . ' jours.']);
        }

        $overlap = DutyShift::where('shop_id', $shop->id)
            ->when($current, fn ($q) => $q->whereKeyNot($current->id))
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->exists();
        if ($overlap) {
            throw ValidationException::withMessages(['starts_at' => 'Cette pharmacie est déjà de garde sur une partie de cette période.']);
        }

        return [
            'shop_id' => $shop->id,
            'starts_at' => $start,
            'ends_at' => $end,
            'note' => isset($data['note']) ? trim($data['note']) ?: null : null,
            'published' => (bool) ($data['published'] ?? $current?->published ?? true),
        ];
    }

    private function snapshot(DutyShift $d): array
    {
        return [
            'shop_id' => $d->shop_id,
            'starts_at' => $d->starts_at?->toIso8601String(),
            'ends_at' => $d->ends_at?->toIso8601String(),
            'note' => $d->note,
            'published' => $d->published,
        ];
    }
}
