<?php

namespace App\Services;

use App\Models\Backoffice\CrmAccount;
use App\Models\Backoffice\StaffUser;
use App\Support\PhoneNumber;
use Illuminate\Support\Str;

/**
 * Import d'une liste de pharmacies (Excel ou CSV) dans le CRM. Les colonnes sont reconnues par leur titre ;
 * une pharmacie déjà suivie (même numéro, ou même nom dans la même ville) n'est pas recréée.
 */
class CrmImport
{
    public const MAX_ROWS = 2000;

    /** Titres de colonnes acceptés (sans accents, en minuscules). */
    private const HEADERS = [
        'name' => ['nom', 'pharmacie', 'nom de la pharmacie', 'nom pharmacie', 'raison sociale', 'etablissement', 'name'],
        'contact_name' => ['contact', 'responsable', 'titulaire', 'pharmacien', 'gerant', 'interlocuteur', 'nom du contact'],
        'contact_role' => ['fonction', 'poste', 'role'],
        'phone' => ['telephone', 'tel', 'tel.', 'phone', 'mobile', 'portable', 'numero', 'telephone 1', 'tel 1', 'contact telephone'],
        'phone2' => ['telephone 2', 'tel 2', 'autre telephone', 'second telephone', 'whatsapp', 'phone 2'],
        'email' => ['email', 'e-mail', 'mail', 'courriel', 'adresse e-mail', 'adresse email'],
        'address' => ['adresse', 'address', 'rue', 'localisation'],
        'neighborhood' => ['quartier', 'arrondissement', 'zone', 'secteur'],
        'city' => ['ville', 'city', 'commune', 'localite', 'departement'],
        'observations' => ['observations', 'observation', 'notes', 'note', 'commentaire', 'commentaires', 'remarques'],
        'owner' => ['commercial', 'responsable commercial', 'suivi par', 'attribue a'],
    ];

    /**
     * Analyse le fichier : colonnes reconnues, lignes à créer, doublons, erreurs.
     *
     * @param  array<array<string>>  $rows  première ligne = titres
     */
    public static function analyse(array $rows, bool $withOwners): array
    {
        $head = array_shift($rows) ?? [];
        $map = self::mapColumns($head, $withOwners);
        abort_unless(isset($map['name']), 422, 'Colonne du nom introuvable. Le fichier doit avoir une colonne « Nom » ou « Pharmacie ».');
        abort_if(count($rows) > self::MAX_ROWS, 422, 'Fichier trop long : ' . self::MAX_ROWS . ' lignes au maximum.');

        $owners = $withOwners && isset($map['owner']) ? self::owners() : collect();
        $seenPhones = [];
        $seenNames = [];
        $result = [];
        foreach ($rows as $i => $raw) {
            $get = fn (string $f) => isset($map[$f]) ? trim((string) ($raw[$map[$f]] ?? '')) : '';
            $data = array_filter([
                'name' => Str::limit($get('name'), 255, ''),
                'contact_name' => Str::limit($get('contact_name'), 150, ''),
                'contact_role' => Str::limit($get('contact_role'), 100, ''),
                'phone' => self::phone($get('phone')),
                'phone2' => self::phone($get('phone2')),
                'email' => filter_var($get('email'), FILTER_VALIDATE_EMAIL) ? mb_strtolower($get('email')) : '',
                'address' => Str::limit($get('address'), 200, ''),
                'neighborhood' => Str::limit($get('neighborhood'), 100, ''),
                'city' => Str::limit($get('city'), 100, ''),
                'observations' => Str::limit($get('observations'), 5000, ''),
            ], fn ($v) => $v !== '' && $v !== null);
            $line = ['line' => $i + 2, 'data' => $data, 'status' => 'new', 'reason' => null, 'owner_id' => null];

            $e164 = array_values(array_filter([PhoneNumber::normalize($data['phone'] ?? null), PhoneNumber::normalize($data['phone2'] ?? null)]));
            $key = self::key($data['name'] ?? '', $data['city'] ?? '');
            if (empty($data['name'])) {
                [$line['status'], $line['reason']] = ['error', 'Nom manquant'];
            } elseif (($get('phone') !== '' && !PhoneNumber::normalize($data['phone'] ?? null))) {
                [$line['status'], $line['reason']] = ['error', 'Téléphone invalide : ' . $get('phone')];
            } elseif (array_intersect($e164, $seenPhones) || isset($seenNames[$key])) {
                [$line['status'], $line['reason']] = ['duplicate', 'En double dans le fichier'];
            } elseif ($other = self::existing($e164, $data['name'], $data['city'] ?? null)) {
                [$line['status'], $line['reason']] = ['duplicate', "Déjà suivie : {$other->name}" . ($other->owner ? " ({$other->owner->name})" : '')];
            }
            if ($line['status'] === 'new' && $owners->isNotEmpty() && ($who = mb_strtolower($get('owner'))) !== '') {
                $owner = $owners->first(fn ($s) => mb_strtolower($s->email) === $who || mb_strtolower($s->name) === $who);
                if ($owner) {
                    $line['owner_id'] = $owner->id;
                } else {
                    $line['reason'] = "Commercial inconnu : {$get('owner')}";
                }
            }
            $seenPhones = [...$seenPhones, ...$e164];
            $seenNames[$key] = true;
            $result[] = $line;
        }

        return [
            'columns' => collect($map)->map(fn ($i) => $head[$i] ?? '')->all(),
            'rows' => $result,
            'counts' => ['new' => count(array_filter($result, fn ($r) => $r['status'] === 'new')), 'duplicate' => count(array_filter($result, fn ($r) => $r['status'] === 'duplicate')), 'error' => count(array_filter($result, fn ($r) => $r['status'] === 'error'))],
        ];
    }

    /** Crée les fiches nouvelles de l'analyse. */
    public static function apply(array $analysis, ?int $ownerId, ?string $source, StaffUser $by): int
    {
        $n = 0;
        foreach ($analysis['rows'] as $line) {
            if ($line['status'] !== 'new') {
                continue;
            }
            $a = CrmAccount::create($line['data'] + [
                'stage' => 'nouveau', 'stage_changed_at' => now(), 'created_by' => $by->id, 'source' => $source,
                'owner_id' => $line['owner_id'] ?? $ownerId,
            ]);
            Crm::log($a, 'creation', 'Fiche importée depuis un fichier.', null, [], $by);
            Crm::claimCalls($a);
            $n++;
        }

        return $n;
    }

    private static function mapColumns(array $head, bool $withOwners): array
    {
        $map = [];
        foreach ($head as $i => $title) {
            $t = trim(preg_replace('/\s+/', ' ', Str::lower(Str::ascii((string) $title))), " :*");
            foreach (self::HEADERS as $field => $names) {
                if (!isset($map[$field]) && in_array($t, $names, true) && ($field !== 'owner' || $withOwners)) {
                    $map[$field] = $i;
                    break;
                }
            }
        }
        return $map;
    }

    /** Numéro congolais tapé comme un nombre dans Excel : le zéro initial a disparu (61234567 → 061234567). */
    private static function phone(string $raw): string
    {
        $digits = preg_replace('/\D/', '', $raw);
        if ($raw !== '' && !str_starts_with(trim($raw), '+') && strlen($digits) === 8 && preg_match('/^[2-6]/', $digits)) {
            return '0' . $digits;
        }

        return Str::limit($raw, 30, '');
    }

    private static function key(string $name, string $city): string
    {
        $clean = fn ($s) => trim(preg_replace('/\s+/', ' ', preg_replace('/\bpharmacie\b/', '', Str::lower(Str::ascii($s)))));

        return $clean($name) . '|' . $clean($city);
    }

    private static function existing(array $e164, string $name, ?string $city): ?CrmAccount
    {
        foreach ($e164 as $n) {
            if ($a = CrmAccount::withPhone($n)->whereNull('archived_at')->with('owner:id,name')->first()) {
                return $a;
            }
        }
        $key = self::key($name, $city ?? '');
        $words = array_filter(explode(' ', explode('|', $key)[0]), fn ($w) => mb_strlen($w) > 2);
        $like = $words ? '%' . addcslashes(reset($words), '%_\\') . '%' : null;

        return $like ? CrmAccount::whereNull('archived_at')->where('name', 'like', $like)->with('owner:id,name')->get()
            ->first(fn ($a) => self::key($a->name, $a->city ?? '') === $key) : null;
    }

    private static function owners()
    {
        return StaffUser::where('active', true)->whereNotNull('role_id')->with('role')->get()->filter(fn ($s) => $s->hasPermission('crm.manage'));
    }
}
