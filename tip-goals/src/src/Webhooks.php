<?php

declare(strict_types=1);

namespace TwitchController\Plugin\TipGoals;

use DateTimeImmutable;
use Throwable;
use TwitchController\Core\App;
use TwitchController\Core\Support\Http;

/**
 * Spenden an fremde Adressen melden.
 *
 * Ist eine Spende eingezogen (Donations::complete()), bekommt jede
 * eingetragene und eingeschaltete Adresse eine Zustellung. Verschickt
 * werden sie vom Worker - NICHT im Request des Spenders: der wartet
 * sonst auf seine Danke-Seite, bis ein fremder Server antwortet.
 *
 * Was in der Zustellung steht, wird beim Anlegen festgeschrieben (die
 * Spalte body). Bei jedem Versuch werden nur Zeitstempel und Signatur
 * neu berechnet - der Empfaenger erkennt so dieselbe Spende an
 * denselben Bytes, und eine doppelte Zustellung ist fuer ihn harmlos:
 * provider_tx ist eindeutig je Zahlung.
 *
 * Signiert wird HMAC-SHA256 ueber "<timestamp>.<body>". Die Kopfzeilen
 * gehen unter zwei Namen hinaus: X-Tips-* ist der allgemeine, X-Farm-*
 * der, mit dem die Farm als erster Empfaenger gebaut wurde. Gleicher
 * Wert, also kein Widerspruch.
 */
final class Webhooks
{
    public const TABLE = 'tip_webhooks';

    public const DELIVERIES = 'tip_webhook_deliveries';

    /** Mindestlaenge eines Geheimnisses. */
    public const MIN_SECRET = 32;

    /** Zeitlimit je Anfrage. */
    public const TIMEOUT = 10;

    /** Wie lange eine Zustellung versucht wird. */
    public const GIVE_UP_SECONDS = 3 * 86400;

    /**
     * Wartezeit nach dem n-ten gescheiterten Versuch, in Sekunden.
     * Danach alle 24 Stunden, bis GIVE_UP_SECONDS um sind.
     */
    public const BACKOFF = [60, 300, 900, 3600, 21600, 86400];

    /** Wie viele Zustellungen ein Takt des Workers hoechstens anfasst. */
    private const PER_TICK = 20;

    // -----------------------------------------------------------------
    //  Die Adressen
    // -----------------------------------------------------------------

    /**
     * @return list<array{id: int, url: string, active: bool, has_secret: bool}>
     */
    public static function all(App $app): array
    {
        $zeilen = $app->db->all('SELECT id, url, active FROM ' . self::TABLE . ' ORDER BY position, id');

        return array_map(static fn (array $zeile): array => [
            'id'         => (int) $zeile['id'],
            'url'        => (string) $zeile['url'],
            'active'     => (bool) $zeile['active'],
            'has_secret' => $app->settings->hasSecret(self::secretKey((int) $zeile['id']), TipGoals::scope()),
        ], $zeilen);
    }

    private static function secretKey(int $id): string
    {
        return 'webhook_secret_' . $id;
    }

    private static function secret(App $app, int $id): string
    {
        return $app->settings->secret(self::secretKey($id), '', TipGoals::scope());
    }

    /** Nur https, mit Rechnername - eine Spende geht nicht im Klartext hinaus. */
    public static function validUrl(string $url): bool
    {
        $teile = parse_url(trim($url));

        return is_array($teile)
            && strtolower((string) ($teile['scheme'] ?? '')) === 'https'
            && (string) ($teile['host'] ?? '') !== ''
            && filter_var(trim($url), FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Die ganze Liste speichern, wie sie im Formular steht.
     *
     * Eine Zeile mit id aendert die vorhandene, eine ohne legt eine neue
     * an, und was im Formular fehlt, wird geloescht. Ein leeres
     * Geheimnis behaelt das gespeicherte - es steht nie im Formular.
     *
     * @param list<array{id?: mixed, url?: mixed, secret?: mixed, active?: mixed}> $zeilen
     * @return string Fehlermeldung, leer bei Erfolg (dann ist alles gespeichert)
     */
    public static function save(App $app, array $zeilen): string
    {
        $vorhanden = array_column(self::all($app), null, 'id');
        $sauber = [];

        foreach ($zeilen as $nummer => $zeile) {
            $url = trim((string) ($zeile['url'] ?? ''));
            $geheim = trim((string) ($zeile['secret'] ?? ''));
            $id = (int) ($zeile['id'] ?? 0);

            // Ganz leere neue Zeile: vergessen, nicht anmeckern.
            if ($url === '' && $geheim === '' && $id === 0) {
                continue;
            }

            $stelle = (int) $nummer + 1;

            if (!self::validUrl($url)) {
                return translate('tips.webhooks.error.url', ['row' => (string) $stelle]);
            }

            if ($id !== 0 && !isset($vorhanden[$id])) {
                $id = 0;
            }

            $hatGeheimnis = $id !== 0 && $vorhanden[$id]['has_secret'];

            if ($geheim === '' && !$hatGeheimnis) {
                return translate('tips.webhooks.error.secret_missing', ['row' => (string) $stelle]);
            }

            if ($geheim !== '' && strlen($geheim) < self::MIN_SECRET) {
                return translate('tips.webhooks.error.secret_short', [
                    'row' => (string) $stelle,
                    'min' => (string) self::MIN_SECRET,
                ]);
            }

            $sauber[] = [
                'id'     => $id,
                'url'    => $url,
                'secret' => $geheim,
                'active' => !empty($zeile['active']),
            ];
        }

        $behalten = [];

        $app->db->transaction(static function () use ($app, $sauber, &$behalten): void {
            foreach ($sauber as $position => $zeile) {
                if ($zeile['id'] === 0) {
                    $zeile['id'] = (int) $app->db->value(
                        'INSERT INTO ' . self::TABLE . ' (url, active, position)
                         VALUES (:url, :active, :position) RETURNING id',
                        ['url' => $zeile['url'], 'active' => $zeile['active'] ? 't' : 'f', 'position' => $position]
                    );
                } else {
                    $app->db->run(
                        'UPDATE ' . self::TABLE . '
                            SET url = :url, active = :active, position = :position
                          WHERE id = :id',
                        [
                            'url'      => $zeile['url'],
                            'active'   => $zeile['active'] ? 't' : 'f',
                            'position' => $position,
                            'id'       => $zeile['id'],
                        ]
                    );
                }

                if ($zeile['secret'] !== '') {
                    $app->settings->setSecret(self::secretKey($zeile['id']), $zeile['secret'], TipGoals::scope());
                }

                $behalten[] = $zeile['id'];
            }
        });

        foreach (array_keys($vorhanden) as $id) {
            if (!in_array($id, $behalten, true)) {
                // Die Zustellungen gehen per ON DELETE CASCADE mit.
                $app->db->run('DELETE FROM ' . self::TABLE . ' WHERE id = :id', ['id' => $id]);
                $app->settings->forget(self::secretKey($id), TipGoals::scope());
            }
        }

        return '';
    }

    // -----------------------------------------------------------------
    //  Was hinausgeht
    // -----------------------------------------------------------------

    /**
     * Der Inhalt fuer eine gebuchte Spende - aus der Zeile in
     * tip_donations, nicht aus dem Hook: dem fehlen Twitch-ID und
     * Zahlungsnummer.
     *
     * Name und E-Mail des PayPal-Zahlers stehen gar nicht erst in der
     * Zeile und gehen deshalb auch nicht hinaus.
     *
     * @param array<string, mixed> $spende
     * @return array<string, mixed>
     */
    public static function payload(array $spende, string $ereignis = 'donation.captured'): array
    {
        $gebucht = (string) ($spende['captured_at'] ?? '');

        try {
            $gebucht = (new DateTimeImmutable($gebucht === '' ? 'now' : $gebucht))->format(DATE_ATOM);
        } catch (Throwable) {
            $gebucht = (new DateTimeImmutable())->format(DATE_ATOM);
        }

        $brutto = round((float) ($spende['amount_eur'] ?? 0), 2);
        $netto = $spende['net_eur'] ?? null;

        return [
            'event'               => $ereignis,
            'provider'            => (string) ($spende['provider'] ?? ''),
            'provider_tx'         => (string) ($spende['provider_tx'] ?? ''),
            'token'               => (string) ($spende['token'] ?? ''),
            'twitch_user_id'      => (string) ($spende['twitch_user_id'] ?? ''),
            'twitch_login'        => (string) ($spende['twitch_login'] ?? ''),
            'twitch_display_name' => (string) ($spende['twitch_display_name'] ?? ''),
            'anonymous'           => (bool) ($spende['anonymous'] ?? false),
            'amount_eur'          => $brutto,
            'net_eur'             => $netto === null ? $brutto : round((float) $netto, 2),
            'message'             => (string) ($spende['message'] ?? ''),
            'goal_id'             => ($spende['goal_id'] ?? null) === null ? null : (int) $spende['goal_id'],
            'captured_at'         => $gebucht,
        ];
    }

    /** @param array<string, mixed> $daten */
    public static function encode(array $daten): string
    {
        // Postgres liefert Werte, PHP rechnet in float. Mit -1 kommt
        // 4.48 als 4.48 hinaus und nicht als 4.4800000000000004.
        $vorher = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');

        try {
            return (string) json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } finally {
            ini_set('serialize_precision', $vorher === false ? '-1' : $vorher);
        }
    }

    /**
     * Die Kopfzeilen einer Anfrage. Die Signatur geht ueber genau die
     * Bytes, die gesendet werden - danach wird am Body nichts mehr
     * kodiert.
     *
     * @return array<string, string>
     */
    public static function headers(string $body, string $geheim, ?int $zeit = null): array
    {
        $ts = (string) ($zeit ?? time());
        $sig = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $geheim);

        return [
            'Content-Type'     => 'application/json',
            'User-Agent'       => 'Twitch-Controller Tip-Goals',
            'X-Tips-Timestamp' => $ts,
            'X-Tips-Signature' => $sig,
            'X-Farm-Timestamp' => $ts,
            'X-Farm-Signature' => $sig,
        ];
    }

    /**
     * Was eine Antwort fuer die Zustellung bedeutet.
     *
     * @return string delivered | retry | failed
     */
    public static function verdict(int $status): string
    {
        if ($status >= 200 && $status < 300) {
            return 'delivered';
        }

        // 0 heisst: keine Antwort (Netz, Zeitlimit).
        if ($status === 0 || $status >= 500 || in_array($status, [408, 412, 425, 429], true)) {
            return 'retry';
        }

        return 'failed';
    }

    /** Wann der naechste Versuch dran ist, nach $versuche gescheiterten. */
    public static function delay(int $versuche): int
    {
        $stelle = max(0, $versuche - 1);

        return self::BACKOFF[min($stelle, count(self::BACKOFF) - 1)];
    }

    /**
     * Eine Anfrage schicken.
     *
     * @return array{status: int, body: string, error: string}
     */
    private static function send(string $url, string $body, string $geheim): array
    {
        try {
            $antwort = Http::request('POST', $url, self::headers($body, $geheim), $body, self::TIMEOUT);
        } catch (Throwable $e) {
            return ['status' => 0, 'body' => '', 'error' => $e->getMessage()];
        }

        return ['status' => $antwort->status, 'body' => $antwort->body, 'error' => ''];
    }

    // -----------------------------------------------------------------
    //  Zustellen
    // -----------------------------------------------------------------

    /**
     * Fuer eine gebuchte Spende je aktiver Adresse eine Zustellung
     * anlegen, faellig sofort. Verschickt wird im naechsten Takt des
     * Workers.
     */
    public static function enqueue(App $app, string $merker): void
    {
        $spende = Donations::byToken($app, $merker);

        if ($spende === null || (string) $spende['status'] !== 'captured') {
            return;
        }

        $body = self::encode(self::payload($spende));

        foreach (self::all($app) as $hook) {
            if (!$hook['active']) {
                continue;
            }

            // ON CONFLICT: eine Spende wird je Adresse nur einmal
            // angelegt, auch wenn complete() zweimal hier vorbeikommt.
            $app->db->run(
                'INSERT INTO ' . self::DELIVERIES . '
                    (token, webhook_id, url, body, next_attempt_at, give_up_at)
                 VALUES (:token, :hook, :url, :body, now(), now() + (:frist || \' seconds\')::interval)
                 ON CONFLICT (token, webhook_id) DO NOTHING',
                [
                    'token' => $merker,
                    'hook'  => $hook['id'],
                    'url'   => $hook['url'],
                    'body'  => $body,
                    'frist' => (string) self::GIVE_UP_SECONDS,
                ]
            );
        }
    }

    /** Was faellig ist, verschicken - aus cron.tick. */
    public static function deliverDue(App $app): void
    {
        $ids = $app->db->all(
            'SELECT id FROM ' . self::DELIVERIES . '
              WHERE status = \'pending\' AND next_attempt_at <= now()
              ORDER BY next_attempt_at
              LIMIT ' . self::PER_TICK
        );

        foreach ($ids as $zeile) {
            self::attempt($app, (int) $zeile['id']);
        }
    }

    /**
     * Einen Versuch fuer eine Zustellung.
     *
     * Erst wird sie fuer zwei Minuten beansprucht - so faengt sie kein
     * zweiter Aufrufer (Knopf "erneut senden" und Worker zugleich), und
     * bleibt der Prozess haengen, ist sie danach wieder dran.
     */
    public static function attempt(App $app, int $id): void
    {
        $zeile = $app->db->first(
            'UPDATE ' . self::DELIVERIES . ' d
                SET next_attempt_at = now() + interval \'2 minutes\'
               FROM ' . self::TABLE . ' w
              WHERE d.id = :id AND d.webhook_id = w.id
                AND d.status = \'pending\' AND d.next_attempt_at <= now()
          RETURNING d.id, d.url, d.body, d.attempts, d.webhook_id,
                    CASE WHEN d.give_up_at <= now() THEN 1 ELSE 0 END AS ueberfaellig',
            ['id' => $id]
        );

        if ($zeile === null) {
            return;
        }

        $geheim = self::secret($app, (int) $zeile['webhook_id']);
        $versuche = (int) $zeile['attempts'] + 1;

        if ($geheim === '') {
            $ergebnis = ['status' => 0, 'body' => '', 'error' => translate('tips.webhooks.error.no_secret')];
            $urteil = 'failed';
        } else {
            $ergebnis = self::send((string) $zeile['url'], (string) $zeile['body'], $geheim);
            $urteil = self::verdict($ergebnis['status']);
        }

        if ($urteil === 'retry' && (int) $zeile['ueberfaellig'] === 1) {
            $urteil = 'failed';
        }

        $fehler = $urteil === 'delivered' ? '' : self::describe($ergebnis);

        $app->db->run(
            'UPDATE ' . self::DELIVERIES . '
                SET status = :status, attempts = :versuche, last_status = :code,
                    last_error = :fehler,
                    next_attempt_at = now() + (:warten || \' seconds\')::interval,
                    delivered_at = CASE WHEN :status2 = \'delivered\' THEN now() ELSE delivered_at END
              WHERE id = :id',
            [
                'status'   => $urteil === 'retry' ? 'pending' : $urteil,
                'status2'  => $urteil,
                'versuche' => $versuche,
                'code'     => $ergebnis['status'],
                'fehler'   => $fehler,
                'warten'   => (string) self::delay($versuche),
                'id'       => (int) $zeile['id'],
            ]
        );

        if ($urteil !== 'delivered') {
            // Adresse ja, Geheimnis nie: es steht weder im Fehler noch hier.
            $app->log(TipGoals::SLUG . ': Webhook an ' . $zeile['url'] . ' ' . ($urteil === 'retry'
                ? 'wird wiederholt'
                : 'gescheitert') . ': ' . $fehler);
        }
    }

    /**
     * Eine Antwort als kurze Zeile fuer die Verwaltung.
     *
     * @param array{status: int, body: string, error: string} $ergebnis
     */
    private static function describe(array $ergebnis): string
    {
        if ($ergebnis['status'] === 0) {
            return $ergebnis['error'] !== '' ? $ergebnis['error'] : translate('tips.webhooks.no_answer');
        }

        $text = trim(preg_replace('/\s+/', ' ', strip_tags($ergebnis['body'])) ?? '');

        return 'HTTP ' . $ergebnis['status'] . ($text === '' ? '' : ': ' . mb_substr($text, 0, 300));
    }

    /**
     * "Erneut senden": wieder faellig, mit frischer Frist, und gleich
     * ein Versuch.
     */
    public static function resend(App $app, int $id): void
    {
        $app->db->run(
            'UPDATE ' . self::DELIVERIES . '
                SET status = \'pending\', next_attempt_at = now(),
                    give_up_at = now() + (:frist || \' seconds\')::interval
              WHERE id = :id AND status <> \'delivered\'',
            ['id' => $id, 'frist' => (string) self::GIVE_UP_SECONDS]
        );

        self::attempt($app, $id);
    }

    /**
     * Die Testspende: sofort, ohne Zustellung, und die Antwort fuer die
     * Seite.
     *
     * @return array{ok: bool, text: string}
     */
    public static function test(App $app, int $id): array
    {
        $hook = null;
        foreach (self::all($app) as $kandidat) {
            if ($kandidat['id'] === $id) {
                $hook = $kandidat;
            }
        }

        if ($hook === null) {
            return ['ok' => false, 'text' => translate('tips.webhooks.error.unknown')];
        }

        $geheim = self::secret($app, $id);
        if ($geheim === '') {
            return ['ok' => false, 'text' => translate('tips.webhooks.error.no_secret')];
        }

        $body = self::encode(self::testPayload());
        $ergebnis = self::send($hook['url'], $body, $geheim);

        return [
            'ok'   => self::verdict($ergebnis['status']) === 'delivered',
            'text' => self::describe($ergebnis),
        ];
    }

    /** @return array<string, mixed> */
    public static function testPayload(): array
    {
        return self::payload([
            'provider'            => 'test',
            'provider_tx'         => 'TEST-' . bin2hex(random_bytes(6)),
            'token'               => 'test-' . bin2hex(random_bytes(8)),
            'twitch_user_id'      => '',
            'twitch_login'        => '',
            'twitch_display_name' => '',
            'anonymous'           => false,
            'amount_eur'          => 0.01,
            'net_eur'             => 0.01,
            'message'             => '',
            'goal_id'             => null,
            'captured_at'         => 'now',
        ], 'donation.test');
    }

    /**
     * Die letzten Zustellungen, die nicht angekommen sind - fuer die
     * Verwaltung. Angekommene stehen nur als Zahl da.
     *
     * @return list<array<string, mixed>>
     */
    public static function problems(App $app, int $anzahl = 25): array
    {
        return $app->db->all(
            'SELECT d.id, d.url, d.status, d.attempts, d.last_status, d.last_error,
                    d.next_attempt_at, d.created_at, t.twitch_display_name, t.amount_eur
               FROM ' . self::DELIVERIES . ' d
               LEFT JOIN ' . Donations::TABLE . ' t ON t.token = d.token
              WHERE d.status <> \'delivered\'
              ORDER BY d.created_at DESC
              LIMIT ' . max(1, $anzahl)
        );
    }

    public static function deliveredCount(App $app): int
    {
        return (int) $app->db->value(
            'SELECT COUNT(*) FROM ' . self::DELIVERIES . ' WHERE status = \'delivered\''
        );
    }

    /** Angekommene nach 90 Tagen wegraeumen - wie die Spenden selbst. */
    public static function cleanup(App $app): void
    {
        $app->db->run(
            'DELETE FROM ' . self::DELIVERIES . '
              WHERE created_at < now() - (:tage || \' days\')::interval',
            ['tage' => (string) Donations::KEEP_DAYS]
        );
    }
}
