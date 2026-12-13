<?php
declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;

/** Cálculo de dias úteis (segunda a sexta, descontando feriados configurados). */
final class BusinessDays
{
    /** @param string $holidays datas AAAA-MM-DD separadas por vírgula, ponto e vírgula ou quebra de linha */
    public static function parseHolidays(string $holidays): array
    {
        $dates = [];
        foreach (preg_split('/[\s,;]+/', $holidays) ?: [] as $item) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $item, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) $dates[$item] = true;
        }
        return array_keys($dates);
    }

    public static function isBusinessDay(DateTimeImmutable $day, array $holidays = []): bool
    {
        return (int) $day->format('N') < 6 && !in_array($day->format('Y-m-d'), $holidays, true);
    }

    /** Soma N dias úteis a partir de $from (a data de partida não conta). */
    public static function add(DateTimeImmutable $from, int $days, array $holidays = []): DateTimeImmutable
    {
        $day = $from;
        while ($days > 0) {
            $day = $day->modify('+1 day');
            if (self::isBusinessDay($day, $holidays)) $days--;
        }
        return $day;
    }

    /** Primeiro dia útil igual ou posterior à data (usado ao validar a data pedida). */
    public static function nextOrSame(DateTimeImmutable $day, array $holidays = []): DateTimeImmutable
    {
        while (!self::isBusinessDay($day, $holidays)) $day = $day->modify('+1 day');
        return $day;
    }
}
