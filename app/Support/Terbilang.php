<?php

namespace App\Support;

/**
 * Angka ke kata-kata bahasa Indonesia untuk baris "Terbilang" di dokumen,
 * mis. 47.297.684 -> "Empat Puluh Tujuh Juta Dua Ratus Sembilan Puluh Tujuh
 * Ribu Enam Ratus Delapan Puluh Empat". Ejaan mengikuti KBBI (miliar, triliun).
 */
final class Terbilang
{
    private const SATUAN = ['', 'Satu', 'Dua', 'Tiga', 'Empat', 'Lima', 'Enam', 'Tujuh', 'Delapan', 'Sembilan', 'Sepuluh', 'Sebelas'];

    public static function kata(int $nilai): string
    {
        if ($nilai === 0) {
            return 'Nol';
        }

        if ($nilai < 0) {
            return 'Minus ' . self::kata(-$nilai);
        }

        return trim(preg_replace('/\s+/', ' ', self::susun($nilai)));
    }

    public static function rupiah(int $nilai): string
    {
        return self::kata($nilai) . ' Rupiah';
    }

    private static function susun(int $n): string
    {
        return match (true) {
            $n < 12 => ' ' . self::SATUAN[$n],
            $n < 20 => self::susun($n - 10) . ' Belas',
            $n < 100 => self::susun(intdiv($n, 10)) . ' Puluh' . self::susun($n % 10),
            $n < 200 => ' Seratus' . self::susun($n - 100),
            $n < 1_000 => self::susun(intdiv($n, 100)) . ' Ratus' . self::susun($n % 100),
            $n < 2_000 => ' Seribu' . self::susun($n - 1_000),
            $n < 1_000_000 => self::susun(intdiv($n, 1_000)) . ' Ribu' . self::susun($n % 1_000),
            $n < 1_000_000_000 => self::susun(intdiv($n, 1_000_000)) . ' Juta' . self::susun($n % 1_000_000),
            $n < 1_000_000_000_000 => self::susun(intdiv($n, 1_000_000_000)) . ' Miliar' . self::susun($n % 1_000_000_000),
            default => self::susun(intdiv($n, 1_000_000_000_000)) . ' Triliun' . self::susun($n % 1_000_000_000_000),
        };
    }
}
