<?php

namespace Tests\Unit;

use App\Models\Content;
use Tests\TestCase;

/** Images du carrousel de l'accueil : lien autorisé et adresse publique de la photo. */
class ContentSlideTest extends TestCase
{
    public function test_liens_acceptes(): void
    {
        foreach (['/produits?q=coartem', '/pharmacies', '/', '/pages/cgu#contact', 'https://muzaya.cg/offre', 'HTTPS://muzaya.cg'] as $link) {
            $this->assertSame(1, preg_match(Content::LINK_PATTERN, $link), $link);
        }
    }

    public function test_liens_pieges_refuses(): void
    {
        foreach (['//pirate.com', '/\\pirate.com', 'javascript:alert(1)', 'data:text/html,x', 'http://x.cg', 'https://', 'https:///x', 'https://\\pirate', '/pro duits', "/a\nb", 'mailto:a@b.cg', 'produits', ''] as $link) {
            $this->assertSame(0, preg_match(Content::LINK_PATTERN, $link), json_encode($link));
        }
    }

    public function test_adresse_publique_de_la_photo(): void
    {
        $slide = new Content(['type' => 'slide', 'title' => 'Paludisme', 'image' => 'pharmaconnect/site-slides/a.jpg']);
        $this->assertStringEndsWith('/storage/pharmaconnect/site-slides/a.jpg', $slide->image_url);
        $this->assertArrayHasKey('image_url', $slide->toArray());

        $this->assertNull((new Content(['type' => 'slide', 'title' => 'Sans photo']))->image_url);
    }

    public function test_type_image_de_l_accueil_declare(): void
    {
        $this->assertArrayHasKey('slide', Content::TYPES);
        $this->assertContains('link', (new Content())->getFillable());
        $this->assertContains('image', (new Content())->getFillable());
    }
}
