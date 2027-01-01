<?php
declare(strict_types=1);

/** Small shared helpers: ids, numbers, redaction, formula-injection safety. */
final class Util
{
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** NetSapiens session IDs: at least 32 chars of [A-Za-z0-9_]. */
    public static function newSessionId(int $len = 40): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_';
        $out = '';
        $bytes = random_bytes($len);
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[ord($bytes[$i]) % strlen($alphabet)];
        }
        return $out;
    }

    /** Argon2id when available, bcrypt otherwise (some PHP builds lack Argon2). */
    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Parse a NetSapiens timestamp ("2023-10-05 17:35:15" or RFC3339) to UTC 'Y-m-d H:i:s'. */
    public static function normalizeTimestamp(?string $ts): ?string
    {
        if ($ts === null || trim($ts) === '') return null;
        $ts = trim($ts);
        try {
            $dt = new DateTimeImmutable($ts, new DateTimeZone('UTC'));
            return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Normalise a phone number to E.164 ("+639171234567").
     * @param array $callingCodes map ISO country => calling code digits
     * @return string|null null when it cannot be a plausible E.164 number
     */
    public static function toE164(?string $raw, string $defaultCountry = 'PH', array $callingCodes = []): ?string
    {
        if ($raw === null) return null;
        $s = trim($raw);
        if ($s === '') return null;
        // Keep only digits and a leading +
        $hasPlus = str_starts_with($s, '+');
        $digits = preg_replace('/\D+/', '', $s) ?? '';
        if ($digits === '') return null;
        if (!$hasPlus && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }
        if (!$hasPlus) {
            $cc = $callingCodes[strtoupper($defaultCountry)] ?? null;
            if ($cc !== null) {
                if (str_starts_with($digits, '0')) {
                    $digits = $cc . substr($digits, 1); // trunk zero -> country code
                } elseif (!str_starts_with($digits, $cc) || strlen($digits) <= strlen($cc) + 6) {
                    // Bare national number without trunk zero: prefix calling code
                    // (unless it already looks international, handled by length check).
                    if (strlen($digits) < 11) $digits = $cc . $digits;
                }
            }
        }
        return self::validateE164('+' . $digits);
    }

    public static function validateE164(?string $e164): ?string
    {
        if ($e164 === null) return null;
        if (!preg_match('/^\+\d{7,15}$/', $e164)) return null;
        return $e164;
    }

    /** Digits-only form NetSapiens expects for destination / from-number. */
    /** Short form of an NS user id/dest ('1000@test.example' -> '1000'). NS reports user ids in both forms. */
    public static function nsUserKey(string $dest): string
    {
        $dest = trim($dest);
        $at = strpos($dest, '@');
        return $at === false ? $dest : substr($dest, 0, $at);
    }

    public static function nsNumber(?string $e164): ?string
    {
        if ($e164 === null) return null;
        $d = preg_replace('/\D+/', '', $e164);
        return ($d === '') ? null : $d;
    }

    /** Friendly display: +63 917 123 4567 (grouping only, no carrier logic). */
    public static function prettyPhone(?string $e164): string
    {
        if (!$e164) return '';
        $d = ltrim($e164, '+');
        if (strlen($d) <= 4) return '+' . $d;
        $parts = ['+' . substr($d, 0, strlen($d) - 10 > 0 ? strlen($d) - 10 : 1)];
        $rest = substr($d, strlen($parts[0]) - 1);
        while ($rest !== '') {
            $parts[] = substr($rest, 0, 3);
            $rest = substr($rest, 3);
        }
        return implode(' ', $parts);
    }

    /**
     * Spreadsheet formula-injection neutralisation for CSV/XLSX cells.
     * Cells starting with =, +, -, @, TAB or CR are prefixed with a single
     * quote — EXCEPT genuine E.164 numbers, which stay valid/corruption-free.
     */
    public static function neutralizeCell(mixed $cell): string
    {
        $s = (string)$cell;
        if ($s === '') return $s;
        if (self::validateE164($s) !== null) return $s;          // keep +63…
        $first = $s[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $s;
        }
        // Also neutralise whitespace-then-dangerous (some spreadsheet apps trim).
        if (preg_match('/^\s*[=+\-@]/', $s)) return "'" . $s;
        return $s;
    }

    /** Reverse neutralisation on import (undo our own leading quote). */
    public static function deneutralizeCell(mixed $cell): string
    {
        $s = (string)$cell;
        if (strlen($s) > 1 && $s[0] === "'" && in_array($s[1], ['=', '+', '-', '@', "\t", "\r"], true)) {
            if (self::validateE164(substr($s, 1)) !== null) return substr($s, 1);
            return substr($s, 1);
        }
        return $s;
    }

    /**
     * Redact secrets and message content before anything is logged.
     * Keys matching secret-ish names, auth headers, base64 blobs and free-text
     * message fields are masked/length-summarised.
     */
    public static function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) return '[truncated]';
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $key = strtolower((string)$k);
                if (preg_match('/(api[-_]?key|authorization|password|secret|token|data|base64)/', $key)) {
                    $out[$k] = '[redacted]';
                } elseif (in_array($key, ['message', 'text', 'body'], true) && is_string($v)) {
                    $out[$k] = '[message redacted, ' . strlen($v) . ' chars]';
                } else {
                    $out[$k] = self::redact($v, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($value)) {
            if (preg_match('/Bearer\s+[A-Za-z0-9._\-]+/', $value)) {
                $value = preg_replace('/Bearer\s+[A-Za-z0-9._\-]+/', 'Bearer [redacted]', $value) ?? $value;
            }
            if (strlen($value) > 2000) $value = substr($value, 0, 2000) . '…[truncated]';
            return $value;
        }
        return $value;
    }

    public static function redactText(string $text): string
    {
        $v = self::redact($text);
        return is_string($v) ? $v : (string)json_encode($v);
    }

    /** Cursor pagination token (base64 of json [sortValue, id]). */
    public static function cursorEncode(string $sort, int $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$sort, $id])), '+/', '-_'), '=');
    }

    /** @return array{0:string,1:int}|null */
    public static function cursorDecode(?string $c): ?array
    {
        if (!$c) return null;
        $pad = strlen($c) % 4;
        if ($pad) $c .= str_repeat('=', 4 - $pad);
        $raw = base64_decode(strtr($c, '-_', '+/'), true);
        if ($raw === false) return null;
        $d = json_decode($raw, true);
        if (!is_array($d) || count($d) !== 2) return null;
        return [(string)$d[0], (int)$d[1]];
    }

    /** Truncate a preview string safely for multibyte text. */
    public static function preview(string $text, int $len = 90): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        return mb_strlen($text) > $len ? mb_substr($text, 0, $len - 1) . '…' : $text;
    }

    /** Constant-time-ish prefix compare for webhook secret in URL path. */
    public static function secretEquals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }
}
