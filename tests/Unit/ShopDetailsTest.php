<?php

namespace Tests\Unit;

use App\Http\Controllers\Backoffice\Concerns\ShopDetails;
use PHPUnit\Framework\TestCase;

/** Lecture des coordonnées rangées dans la description d'une pharmacie (« Adresse : … »). */
class ShopDetailsTest extends TestCase
{
    private function details(?string $description): array
    {
        $parser = new class {
            use ShopDetails;

            public function parse(?string $d): array
            {
                return $this->details($d);
            }
        };

        return $parser->parse($description);
    }

    public function test_fiche_complete(): void
    {
        $d = $this->details("Officine familiale.\nAdresse : 12 rue Malonga, Bacongo, Brazzaville\nTéléphone : 06 600 00 00\nHoraires : Lun–Sam, 8h–20h");

        $this->assertSame('12 rue Malonga, Bacongo, Brazzaville', $d['address']);
        $this->assertSame('Brazzaville', $d['city']);
        $this->assertSame('Bacongo', $d['neighborhood']);
        $this->assertSame('06 600 00 00', $d['phone']);
        $this->assertSame('Lun–Sam, 8h–20h', $d['hours']);
        $this->assertSame('Officine familiale.', $d['about']);
    }

    public function test_adresse_sans_quartier_ni_ville(): void
    {
        $d = $this->details("Adresse : Avenue de la Paix, Pointe-Noire");
        $this->assertSame('Pointe-Noire', $d['city']);
        $this->assertNull($d['neighborhood']);

        $d = $this->details("Adresse : Marché Total");
        $this->assertNull($d['city']);
        $this->assertSame('Marché Total', $d['address']);
    }

    public function test_variantes_d_ecriture(): void
    {
        $d = $this->details("telephone: 05 555 55 55\r\nADRESSE :  1 rue X , Brazzaville ");
        $this->assertSame('05 555 55 55', $d['phone']);
        $this->assertSame('Brazzaville', $d['city']);
    }

    public function test_description_vide_ou_absente(): void
    {
        foreach ([null, '', "\n\n"] as $empty) {
            $d = $this->details($empty);
            $this->assertNull($d['address']);
            $this->assertNull($d['phone']);
            $this->assertNull($d['about']);
        }
    }

    public function test_une_heure_dans_le_texte_n_est_pas_prise_pour_un_champ(): void
    {
        $d = $this->details("Ouvert dès 8:30 le dimanche");
        $this->assertSame('Ouvert dès 8:30 le dimanche', $d['about']);
        $this->assertNull($d['hours']);
    }
}
