<?php

use App\Support\Terbilang;

test('terbilang spells rupiah amounts in Indonesian', function (int $angka, string $kata) {
    expect(Terbilang::kata($angka))->toBe($kata);
})->with([
    [0, 'Nol'],
    [1, 'Satu'],
    [11, 'Sebelas'],
    [12, 'Dua Belas'],
    [19, 'Sembilan Belas'],
    [20, 'Dua Puluh'],
    [100, 'Seratus'],
    [111, 'Seratus Sebelas'],
    [1_000, 'Seribu'],
    [1_500, 'Seribu Lima Ratus'],
    [2_026, 'Dua Ribu Dua Puluh Enam'],
    [100_000, 'Seratus Ribu'],
    [1_000_000, 'Satu Juta'],
    [555_000, 'Lima Ratus Lima Puluh Lima Ribu'],
    [47_297_684, 'Empat Puluh Tujuh Juta Dua Ratus Sembilan Puluh Tujuh Ribu Enam Ratus Delapan Puluh Empat'],
    [1_250_000_000, 'Satu Miliar Dua Ratus Lima Puluh Juta'],
    [3_000_000_000_000, 'Tiga Triliun'],
    [-5_000, 'Minus Lima Ribu'],
]);

test('terbilang rupiah appends the currency', function () {
    expect(Terbilang::rupiah(147_352_500))
        ->toBe('Seratus Empat Puluh Tujuh Juta Tiga Ratus Lima Puluh Dua Ribu Lima Ratus Rupiah');
});
