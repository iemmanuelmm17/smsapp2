<?php
declare(strict_types=1);

/**
 * SMS segment counting per GSM 03.38 / 23.038 rules.
 * Mirrored exactly in frontend/src/util.ts — keep both in sync (tests cover both).
 *
 * GSM-7: 160 chars single segment, 153 per concatenated part.
 * UCS-2 (any non-GSM char incl. emoji): 70 single, 67 per part.
 * GSM extended chars (^ { } \ [ ] ~ | €) count as 2 units.
 */
final class Segments
{
    // GSM 03.38 basic character set (excluding the 0x1B escape itself).
    private const GSM_BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";
    private const GSM_EXTENDED = "^{}\\[]~|€";

    /** @return array{encoding:string, units:int, segments:int, per_segment:int} */
    public static function count(string $text): array
    {
        if ($text === '') {
            return ['encoding' => 'GSM-7', 'units' => 0, 'segments' => 0, 'per_segment' => 160];
        }
        $chars = mb_str_split($text);
        $units = 0;
        $isGsm = true;
        foreach ($chars as $ch) {
            if (str_contains(self::GSM_EXTENDED, $ch)) {
                $units += 2;
            } elseif (str_contains(self::GSM_BASIC, $ch)) {
                $units += 1;
            } else {
                $isGsm = false;
                break;
            }
        }
        if ($isGsm) {
            $segments = $units <= 160 ? 1 : (int)ceil($units / 153);
            return ['encoding' => 'GSM-7', 'units' => $units, 'segments' => $segments, 'per_segment' => $units <= 160 ? 160 : 153];
        }
        // UCS-2 units = UTF-16 code units (astral chars incl. most emoji = 2).
        $utf16 = 0;
        foreach ($chars as $ch) {
            $utf16 += (mb_ord($ch) > 0xFFFF) ? 2 : 1;
        }
        $segments = $utf16 <= 70 ? 1 : (int)ceil($utf16 / 67);
        return ['encoding' => 'UCS-2', 'units' => $utf16, 'segments' => $segments, 'per_segment' => $utf16 <= 70 ? 70 : 67];
    }
}
