<?php

namespace App\Services;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\CrmActivity;
use App\Models\Backoffice\CrmFollowup;
use App\Models\Backoffice\RingoverCall;
use App\Models\Backoffice\StaffUser;
use App\Models\Shop;

/** Règles du CRM commercial, partagées par les écrans, les appels et l'inscription des pharmacies. */
class Crm
{
    use ShopDetails;

    /** Ajoute un échange à l'historique et met à jour les indicateurs de contact de la fiche. */
    public static function log(CrmAccount $account, string $type, ?string $body = null, ?string $outcome = null, array $extra = [], ?StaffUser $by = null): CrmActivity
    {
        $activity = $account->activities()->create([
            'staff_user_id' => $by?->id, 'staff_name' => $by?->name,
            'type' => $type, 'outcome' => $outcome, 'body' => $body, 'occurred_at' => now(), ...$extra,
        ]);
        if (isset(CrmActivity::TYPES[$type]) && $type !== 'note') {
            self::contacted($account, $outcome, $activity->occurred_at);
        }

        return $activity;
    }

    /** Dernier contact abouti, ou une tentative sans réponse de plus. */
    public static function contacted(CrmAccount $account, ?string $outcome, \DateTimeInterface $at): void
    {
        if ($outcome === 'sans_reponse') {
            $account->increment('unanswered_count');

            return;
        }
        $account->update(['unanswered_count' => 0, 'last_contact_at' => max($account->last_contact_at, \Illuminate\Support\Carbon::instance($at))]);
        if ($account->stage === 'nouveau') {
            self::moveTo($account, 'contacte', null, null);
        }
    }

    public static function moveTo(CrmAccount $account, string $stage, ?string $reason, ?StaffUser $by): void
    {
        $from = $account->stage;
        if ($from === $stage) {
            return;
        }
        $account->update([
            'stage' => $stage, 'stage_changed_at' => now(),
            'closed_reason' => $stage === 'arrete' ? $reason : null,
            'integrated_at' => $stage === 'actif' ? ($account->integrated_at ?? now()) : $account->integrated_at,
        ]);
        self::log($account, 'etape', $reason, null, ['meta' => ['from' => $from, 'to' => $stage]], $by);

        if ($stage === 'arrete') {
            $account->followups()->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
        }
        if ($stage === 'accepte' && !$account->shop_id) {
            StaffNotifier::toPlatform('pharmacies.validate', 'crm', 'Pharmacie à inscrire', "{$account->name} accepte le partenariat.", "/admin/crm/{$account->id}", $by?->id);
        }
    }

    /** Programme une relance ; une seule notification au destinataire s'il n'en est pas l'auteur. */
    public static function schedule(CrmAccount $account, array $data, ?StaffUser $by): CrmFollowup
    {
        $f = $account->followups()->create([
            'type' => $data['type'], 'due_at' => $data['due_at'], 'note' => $data['note'] ?? null,
            'assigned_to' => $account->owner_id ?? $by?->id, 'created_by' => $by?->id,
        ]);
        if ($f->assigned_to && $f->assigned_to !== $by?->id) {
            StaffNotifier::toStaff($f->assigned_to, 'crm', "Nouvelle relance · {$account->name}", CrmFollowup::TYPES[$f->type] . ' à faire' . ($f->note ? " : {$f->note}" : ''), "/admin/crm/{$account->id}");
        }

        return $f;
    }

    /** Rattache à la fiche les appels déjà reçus de ses numéros. */
    public static function claimCalls(CrmAccount $account): void
    {
        $numbers = array_filter([$account->phone_e164, $account->phone2_e164]);
        if ($numbers) {
            RingoverCall::whereIn('contact_number', $numbers)->whereNull('crm_account_id')
                ->update(['crm_account_id' => $account->id, 'shop_id' => $account->shop_id, 'contact_label' => $account->name]);
        }
    }

    /* ---------- Lien avec les pharmacies inscrites ---------- */

    /** Pharmacie inscrite : la fiche du prospect devient partenaire, ou une fiche partenaire est créée. */
    public static function linkShop(Shop $shop, ?int $accountId = null, ?StaffUser $by = null): CrmAccount
    {
        $account = CrmAccount::firstWhere('shop_id', $shop->id) ?? ($accountId ? CrmAccount::whereNull('shop_id')->find($accountId) : null);
        if (!$account) {
            $d = (new self)->details($shop->description);
            $account = CrmAccount::create([
                'shop_id' => $shop->id, 'name' => $shop->name, 'contact_name' => $shop->user?->name, 'contact_role' => 'Titulaire', 'email' => $shop->user?->email,
                'phone' => mb_substr((string) $d['phone'], 0, 30) ?: null, 'address' => mb_substr((string) $d['address'], 0, 200) ?: null,
                'neighborhood' => mb_substr((string) $d['neighborhood'], 0, 100) ?: null, 'city' => mb_substr((string) $d['city'], 0, 100) ?: null,
                'stage' => $shop->account_status === 'suspended' ? 'arrete' : 'actif',
                'closed_reason' => $shop->account_status === 'suspended' ? mb_substr((string) $shop->suspension_reason, 0, 500) : null,
                'stage_changed_at' => now(), 'integrated_at' => $shop->verified_at ?? $shop->created_at, 'created_by' => $by?->id,
            ]);
            self::log($account, 'creation', 'Fiche créée depuis la pharmacie inscrite.', null, [], $by);
        } elseif (!$account->shop_id) {
            $account->update(['shop_id' => $shop->id, 'integrated_at' => now()]);
            self::moveTo($account, 'actif', 'Pharmacie inscrite sur PharmaConnect.', $by);
        }
        self::claimCalls($account);

        return $account;
    }

    /** Fiches partenaires des pharmacies déjà inscrites qui n'en ont pas encore. */
    public static function importShops(?StaffUser $by = null): int
    {
        $known = CrmAccount::whereNotNull('shop_id')->pluck('shop_id')->flip();
        $n = 0;
        Shop::with('user')->where('verification_status', 'verified')->chunkById(200, function ($shops) use ($known, $by, &$n) {
            foreach ($shops as $shop) {
                if (!isset($known[$shop->id])) {
                    self::linkShop($shop, null, $by);
                    $n++;
                }
            }
        });

        return $n;
    }

    /** Suspension / réactivation d'une pharmacie : la fiche commerciale suit. */
    public static function shopStatusChanged(Shop $shop, string $reason, ?StaffUser $by): void
    {
        $account = CrmAccount::firstWhere('shop_id', $shop->id);
        if ($account) {
            self::moveTo($account, $shop->account_status === 'suspended' ? 'arrete' : 'actif', mb_substr($reason, 0, 500), $by);
        }
    }

    /** Le CRM ne doit jamais faire échouer l'inscription ou la suspension d'une pharmacie. */
    public static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
