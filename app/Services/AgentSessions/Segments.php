<?php

namespace App\Services\AgentSessions;

/**
 * Zaman aralığı hesapları (docs/IS-SURESI.md bölüm 7). Aralık [başlangıç, bitiş) UNIX saniyesidir. Saf fonksiyonlar;
 * veritabanına dokunmaz.
 */
final class Segments
{
    /**
     * Olay damgalarından çalışılan aralıklar. Ardışık iki olay arası `$gapLimit` saniyeyi aşmıyorsa çalışma sayılır;
     * aşan ara boşluktur (izin bekleme, kullanıcıyı bekleme, kapatılmadan bırakılan oturum).
     *
     * @param  list<int>  $stamps
     * @return array{segments: list<array{0: int, 1: int}>, idle: int}
     */
    public static function fromStamps(array $stamps, int $gapLimit): array
    {
        $stamps = array_values(array_unique(array_map('intval', $stamps)));
        sort($stamps);
        $segments = [];
        $idle = 0;
        $from = null;
        $prev = null;
        foreach ($stamps as $t) {
            if ($prev === null) {
                $from = $prev = $t;

                continue;
            }
            if ($t - $prev > $gapLimit) {
                if ($prev > $from) {
                    $segments[] = [$from, $prev];
                }
                $idle += $t - $prev;
                $from = $t;
            }
            $prev = $t;
        }
        if ($prev !== null && $prev > $from) {
            $segments[] = [$from, $prev];
        }

        return ['segments' => $segments, 'idle' => $idle];
    }

    /**
     * Çakışan ve bitişik aralıkları birleştirir; sıralı döner.
     *
     * @param  list<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    public static function union(array $segments): array
    {
        $segments = array_values(array_filter(
            array_map(fn ($s) => [(int) $s[0], (int) $s[1]], $segments),
            fn ($s) => $s[1] > $s[0]
        ));
        usort($segments, fn ($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $out = [];
        foreach ($segments as $s) {
            $last = count($out) - 1;
            if ($last >= 0 && $s[0] <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $s[1]);
            } else {
                $out[] = $s;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{0: int, 1: int}>  $segments
     * @return list<array{0: int, 1: int}>
     */
    public static function clip(array $segments, int $from, int $to): array
    {
        $out = [];
        foreach (self::union($segments) as [$a, $b]) {
            $a = max($a, $from);
            $b = min($b, $to);
            if ($b > $a) {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    /**
     * `$segments` içinden `$covered`'ın örtmediği kısım.
     *
     * @param  list<array{0: int, 1: int}>  $segments
     * @param  list<array{0: int, 1: int}>  $covered
     * @return list<array{0: int, 1: int}>
     */
    public static function subtract(array $segments, array $covered): array
    {
        $covered = self::union($covered);
        $out = [];
        foreach (self::union($segments) as [$a, $b]) {
            $cursor = $a;
            foreach ($covered as [$c, $d]) {
                if ($d <= $cursor) {
                    continue;
                }
                if ($c >= $b) {
                    break;
                }
                if ($c > $cursor) {
                    $out[] = [$cursor, $c];
                }
                $cursor = max($cursor, $d);
                if ($cursor >= $b) {
                    break;
                }
            }
            if ($cursor < $b) {
                $out[] = [$cursor, $b];
            }
        }

        return $out;
    }

    /** @param  list<array{0: int, 1: int}>  $segments */
    public static function measure(array $segments): int
    {
        return array_sum(array_map(fn ($s) => max(0, (int) $s[1] - (int) $s[0]), self::union($segments)));
    }
}
