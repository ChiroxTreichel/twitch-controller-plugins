<?php

declare(strict_types=1);

namespace TwitchController\Plugin\ChannelPoints;

use DateTimeImmutable;

/**
 * Die Zeitbedingung einer Belohnung oder Gruppe.
 *
 * Eine Auswahl und bis zu drei Felder:
 *
 *   time_mode   ''         keine Zeitbedingung
 *               'from'     "Zeige erst ab":  vorher aus, ab dann an
 *               'until'    "Entferne ab":    ab dann aus, vorher keine Meinung
 *               'between'  "Zeige zwischen": im Fenster an, sonst aus
 *   time_at     Datum und Uhrzeit fuer from/until  (2026-12-24T18:00)
 *   time_start  Uhrzeit fuer between               (18:00)
 *   time_end    Uhrzeit fuer between               (02:00)
 *
 * Absolut: sie gilt auch ohne Stream - anders als Titel und Kategorie,
 * die nur waehrend eines Streams etwas sagen. Und wie jede Meinung hier:
 * AUS schlaegt AN. Eine Zeitbedingung, die "aus" sagt, setzt sich gegen
 * jede Titel- und Kategorie-Regel durch; eine, die "an" sagt, verliert
 * gegen jede Aus-Regel.
 *
 * Geleert wird nichts. "Zeige erst ab" bleibt stehen und sagt danach
 * eben "an"; "Entferne ab" sagt danach "aus", bis jemand das Feld
 * aendert.
 *
 * Das Fenster darf ueber Mitternacht gehen: 18:00 bis 02:00 heisst
 * abends ab sechs bis nachts um zwei.
 */
final class Schedule
{
    public const MODES = ['from', 'until', 'between'];

    /** Die Felder, wie sie in Belohnung und Gruppe stehen. */
    public const FIELDS = ['time_mode', 'time_at', 'time_start', 'time_end'];

    /**
     * Aus dem Formular: nur was zur Auswahl passt, und nur gueltige
     * Werte. Ein halb ausgefuelltes Feld ist keine Bedingung.
     *
     * @param array<string, mixed> $eingabe
     * @return array{time_mode: string, time_at: string, time_start: string, time_end: string}
     */
    public static function normalize(array $eingabe): array
    {
        $art = (string) ($eingabe['time_mode'] ?? '');
        $leer = ['time_mode' => '', 'time_at' => '', 'time_start' => '', 'time_end' => ''];

        if (!in_array($art, self::MODES, true)) {
            return $leer;
        }

        if ($art === 'between') {
            $von = self::clock((string) ($eingabe['time_start'] ?? ''));
            $bis = self::clock((string) ($eingabe['time_end'] ?? ''));

            // Gleiche Zeiten waeren ein Fenster der Laenge null - oder
            // eines ueber den ganzen Tag. Beides ist keine Bedingung.
            if ($von === null || $bis === null || $von === $bis) {
                return $leer;
            }

            return ['time_mode' => $art, 'time_at' => '', 'time_start' => $von, 'time_end' => $bis];
        }

        $zeitpunkt = self::moment((string) ($eingabe['time_at'] ?? ''));

        if ($zeitpunkt === null) {
            return $leer;
        }

        return ['time_mode' => $art, 'time_at' => $zeitpunkt, 'time_start' => '', 'time_end' => ''];
    }

    /**
     * Ist eine Zeitbedingung eingetragen?
     *
     * @param array<string, mixed> $felder
     */
    public static function active(array $felder): bool
    {
        return self::normalize($felder)['time_mode'] !== '';
    }

    /**
     * Was die Zeitbedingung jetzt sagt: an, aus oder nichts.
     *
     * @param array<string, mixed> $felder
     */
    public static function opinion(array $felder, ?int $jetzt = null): ?bool
    {
        $zeit = self::normalize($felder);
        $jetzt ??= time();

        switch ($zeit['time_mode']) {
            case 'from':
                return $jetzt >= self::timestamp($zeit['time_at']);

            case 'until':
                return $jetzt >= self::timestamp($zeit['time_at']) ? false : null;

            case 'between':
                $minute = (int) date('G', $jetzt) * 60 + (int) date('i', $jetzt);
                $von = self::minutes($zeit['time_start']);
                $bis = self::minutes($zeit['time_end']);

                $drin = $von < $bis
                    ? $minute >= $von && $minute < $bis
                    // Ueber Mitternacht: ab "von" bis Tagesende, und ab
                    // Tagesanfang bis vor "bis".
                    : $minute >= $von || $minute < $bis;

                return $drin;
        }

        return null;
    }

    /**
     * Die Bedingung in Worten, fuer die Begruendung in der Liste.
     *
     * @param array<string, mixed> $felder
     */
    public static function describe(array $felder): string
    {
        $zeit = self::normalize($felder);

        return match ($zeit['time_mode']) {
            'from'    => translate('channel_points.time.desc_from', ['time' => self::human($zeit['time_at'])]),
            'until'   => translate('channel_points.time.desc_until', ['time' => self::human($zeit['time_at'])]),
            'between' => translate('channel_points.time.desc_between', [
                'from' => $zeit['time_start'],
                'to'   => $zeit['time_end'],
            ]),
            default   => '',
        };
    }

    private static function clock(string $wert): ?string
    {
        $wert = trim($wert);

        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(:\d\d)?$/', $wert, $teile) !== 1) {
            return null;
        }

        return sprintf('%02d:%s', (int) $teile[1], $teile[2]);
    }

    /**
     * Datum und Uhrzeit, wie ein datetime-local-Feld sie schickt.
     * Gerechnet wird in der Zeitzone der Installation - der Worker und
     * die Seite setzen beide dieselbe.
     */
    private static function moment(string $wert): ?string
    {
        $wert = str_replace(' ', 'T', trim($wert));
        $wert = substr($wert, 0, 16);

        $datum = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $wert);

        if ($datum === false || $datum->format('Y-m-d\TH:i') !== $wert) {
            return null;
        }

        return $wert;
    }

    private static function timestamp(string $wert): int
    {
        $datum = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $wert);

        return $datum === false ? PHP_INT_MAX : $datum->getTimestamp();
    }

    private static function minutes(string $uhrzeit): int
    {
        [$stunde, $minute] = array_map('intval', explode(':', $uhrzeit));

        return $stunde * 60 + $minute;
    }

    private static function human(string $wert): string
    {
        $datum = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $wert);

        return $datum === false ? $wert : $datum->format('d.m.Y H:i');
    }
}
