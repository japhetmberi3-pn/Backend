<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * « Vouliez-vous dire… ? » : mots du catalogue proches de ce que le client a tapé
 * (faute de frappe, orthographe approchée : « paracetamole », « amoxiciline », « dolipran »).
 * Compare la saisie aux noms et molécules (DCI) des médicaments visibles, sans accents ni casse,
 * avec une distance d'édition et une comparaison « à l'oreille » (ph = f, y = i, lettres doublées…).
 */
class SpellingSuggestions
{
    /** @return list<array{text: string, kind: string}> */
    public static function for(string $query, int $limit = 6): array
    {
        $q = self::normalize($query);
        if (mb_strlen($q) < 3) {
            return [];
        }
        $qSound = self::sound($q);
        $scored = [];

        foreach (self::vocabulary() as [$text, $kind]) {
            $cand = self::normalize($text);
            if ($cand === $q) {
                continue; // déjà exact : pas une suggestion
            }
            $best = PHP_INT_MAX;
            // Le terme entier, puis chacun de ses mots (« Doliprane 500 » → « doliprane »).
            foreach (array_unique([$cand, ...preg_split('/[\s\-\/]+/', $cand)]) as $part) {
                if (mb_strlen($part) < 3) {
                    continue;
                }
                $d = levenshtein($q, $part);
                // Début du mot tapé (« amoxi » → « amoxicilline ») : très proche.
                if (str_starts_with($part, $q) && mb_strlen($q) >= 4) {
                    $d = min($d, 0.5);
                }
                // Même prononciation (« parasetamol » / « paracetamol »).
                if (self::sound($part) === $qSound) {
                    $d = min($d, 0.8);
                }
                $best = min($best, $d);
            }
            $max = max(1, intdiv(mb_strlen($q), 4)); // 1 faute pour 4 lettres
            if ($best <= $max) {
                $key = Str::lower($text);
                if (!isset($scored[$key]) || $scored[$key][0] > $best) {
                    $scored[$key] = [$best, $text, $kind];
                }
            }
        }

        uasort($scored, fn ($a, $b) => $a[0] <=> $b[0] ?: mb_strlen($a[1]) <=> mb_strlen($b[1]));

        return array_values(array_map(fn ($s) => ['text' => $s[1], 'kind' => $s[2]], array_slice($scored, 0, $limit)));
    }

    /** Noms et DCI distincts des médicaments visibles (mis en cache 10 minutes). */
    private static function vocabulary(): array
    {
        $conn = (new Product)->getConnectionName() ?? config('database.default');

        return Cache::remember("spelling-vocab:{$conn}", 600, function () use ($conn) {
            $hasDci = Schema::connection($conn)->hasColumn('products', 'dci');
            $rows = Product::publiclyVisible()->limit(20000)->get($hasDci ? ['name', 'dci', 'shop_id'] : ['name', 'shop_id']);
            $words = [];
            foreach ($rows as $p) {
                if (filled($p->name)) {
                    $words[Str::lower($p->name)] = [trim($p->name), 'name'];
                }
                if ($hasDci && filled($p->dci)) {
                    $words[Str::lower($p->dci)] ??= [trim($p->dci), 'dci'];
                }
            }

            return array_values($words);
        });
    }

    public static function normalize(string $s): string
    {
        $s = Str::lower(Str::ascii(trim($s)));

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s\-\/]/', ' ', $s)));
    }

    /** Clé « à l'oreille » pour le français : ph→f, y→i, qu/c dur→k, lettres doublées, e et s muets finaux. */
    public static function sound(string $s): string
    {
        $s = str_replace(['ph', 'qu', 'ck', 'th', 'y', 'z', 'w'], ['f', 'k', 'k', 't', 'i', 's', 'v'], $s);
        $s = preg_replace('/c(?=[eiy])/', 's', $s);
        $s = str_replace('c', 'k', $s);
        $s = preg_replace('/h/', '', $s);
        $s = preg_replace('/(.)\1+/', '$1', $s);

        return preg_replace('/[es]+$/', '', $s);
    }
}
