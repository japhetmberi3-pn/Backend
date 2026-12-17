<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            ['06 123 45 67', '242061234567'], ['+242 06 123 45 67', '242061234567'], ['00242061234567', '242061234567'],
            ['242061234567', '242061234567'], ['+242 6 123 45 67', '242061234567'], ['05.555.12.34', '242055551234'],
            ['22 281 00 00', '242222810000'], ['+33 6 01 02 03 04', '33601020304'],
            ['06 12 34 56 78', null], ['1234', null], ['', null], [null, null], ['+', null], ['anonymous', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_normalisation(?string $raw, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::normalize($raw));
    }

    public function test_affichage(): void
    {
        $this->assertSame('+242 06 123 45 67', PhoneNumber::display('242061234567'));
        $this->assertSame('+33601020304', PhoneNumber::display('33601020304'));
        $this->assertSame('242061234567', PhoneNumber::normalize(PhoneNumber::display('242061234567')));
    }
}
