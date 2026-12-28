<?php

declare(strict_types=1);

namespace TwitchController\Plugin\Music;

use RuntimeException;
use TwitchController\Core\App;
use TwitchController\Core\Support\Http;
use TwitchController\Core\Support\HttpResult;

/**
 * ===================================================================
 *  Der Draht zu Spotify
 * ===================================================================
 *
 * Aus dem alten System uebernommen: Warteschlange, laufender Titel,
 * Suche, in die Warteschlange legen, Lautstaerke, weiter und zurueck.
 *
 * -------------------------------------------------------------------
 *  Die Sache mit dem Refresh-Token
 * -------------------------------------------------------------------
 *
 * Spotify dreht den Refresh-Token bei jeder Erneuerung weiter und
 * macht den alten dabei ungueltig. Zwei Erneuerungen gleichzeitig
 * heissen also: eine gewinnt, die andere bekommt "invalid_grant" - und
 * danach ist die Verbindung WEG, nicht nur dieser eine Aufruf. Der
 * Betreiber muss sich neu anmelden und merkt es mitten im Stream.
 *
 * Gleichzeitig passiert hier oft: der Worker fragt im Takt die
 * Warteschlange ab, waehrend jemand auf /music eine Suche tippt.
 *
 * Das alte System nahm dafuer eine Dateisperre (flock auf
 * token.json.lock). Hier ist es eine Sperre der Datenbank
 * (pg_advisory_lock): Webserver und Worker sind verschiedene
 * Container, teilen sich also kein Dateisystem mit funktionierendem
 * flock - aber dieselbe Datenbank.
 *
 * -------------------------------------------------------------------
 *  Die Sache mit dem 429
 * -------------------------------------------------------------------
 *
 * Antwortet Spotify mit 429, sagt es in "Retry-After", wie lange es
 * Ruhe haben will. Bis dahin geht KEIN Aufruf mehr hinaus - weder vom
 * Worker noch von einer offenen Seite. Wer trotzdem weiterfragt,
 * bekommt nicht nur weiter 429: das Kontingent erholt sich nie. So
 * lief es vom 5. November an drei Wochen lang, alle fuenfzehn Sekunden
 * ein abgewiesener Aufruf, und die Seite blieb leer, obwohl die
 * Verbindung stand.
 */
final class Spotify
{
    private const API = 'https://api.spotify.com/v1';
    private const ACCOUNTS = 'https://accounts.spotify.com';

    /**
     * Die Nummer der Sperre.
     *
     * pg_advisory_lock nimmt eine Zahl, keinen Namen. Sie muss ueber
     * alle Prozesse dieselbe sein und darf mit keiner anderen Sperre
     * dieser Anwendung zusammenfallen - deshalb aus dem Namen
     * gerechnet und hier festgeschrieben, statt sie irgendwo zu
     * erraten.
     */
    private const LOCK_ID = 872341601;

    /**
     * Wie lange vor Ablauf schon erneuert wird.
     *
     * Ein Token, das in zehn Sekunden ablaeuft, ist fuer einen Aufruf
     * zu wenig - er waere unterwegs abgelaufen und kaeme als 401
     * zurueck. Also eine Minute Luft.
     */
    private const REFRESH_MARGIN = 60;

    /**
     * Wie lange nach einem 429 Ruhe ist, wenn Spotify es nicht sagt.
     */
    private const BLOCK_DEFAULT = 60;

    /**
     * Laenger wird nicht gesperrt, egal was im Kopf steht.
     *
     * Ein verstuemmelter Wert soll das Plugin nicht fuer Wochen
     * stilllegen. Frueher war hier eine Stunde - aber verlangt Spotify
     * mehr, haelt eine Nachfrage je Stunde die Sperre nur offen (so am
     * 4. Dezember: zwoelf Stunden lang jede Stunde ein neues 429).
     */
    private const BLOCK_MAX = 86400;

    public function __construct(private readonly App $app)
    {
    }

    // -----------------------------------------------------------------
    //  Anmelden
    // -----------------------------------------------------------------

    /**
     * Die Adresse, an die der Betreiber geschickt wird.
     *
     * "show_dialog" ist absichtlich nicht gesetzt: wer schon
     * angemeldet ist, soll durchgereicht werden.
     */
    public function authorizeUrl(string $state): string
    {
        return self::ACCOUNTS . '/authorize?' . http_build_query([
            'client_id'     => Music::clientId($this->app),
            'response_type' => 'code',
            'redirect_uri'  => Music::redirectUri($this->app),
            'scope'         => implode(' ', Music::SCOPES),
            'state'         => $state,
        ]);
    }

    /**
     * Den Code von der Rueckkehr gegen Token tauschen.
     *
     * @return array{ok: bool, error: string}
     */
    public function exchangeCode(string $code): array
    {
        $antwort = $this->token([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => Music::redirectUri($this->app),
        ]);

        if (!$antwort['ok']) {
            return $antwort;
        }

        // Wessen Konto ist das? Der Name ist fuer die Anzeige - damit
        // auf der Einstellungsseite steht, WOMIT man verbunden ist.
        $ich = $this->get('/me');

        if (is_array($ich) && isset($ich['display_name'])) {
            $this->app->settings->set(
                'account_name',
                (string) $ich['display_name'],
                Music::scope()
            );
        }

        /*
         * Das Land wird gebraucht und nicht nur angezeigt: Spotify
         * verlangt bei der Suche einen Markt. Es steht im Konto, also
         * wird es hier mitgenommen - eine Frage weniger an Spotify bei
         * jeder Suche.
         */
        if (is_array($ich) && isset($ich['country'])) {
            $this->app->settings->set(
                'account_country',
                Music::normalizeMarket((string) $ich['country']),
                Music::scope()
            );
        }

        return ['ok' => true, 'error' => ''];
    }

    /**
     * Ein gueltiges Zugangstoken - notfalls ein frisches.
     *
     * Gibt eine leere Zeichenkette zurueck, wenn die Verbindung fehlt
     * oder nicht mehr gilt. Aufrufer pruefen das; ein Aufruf ohne
     * Token waere sonst ein 401, den niemand deuten kann.
     */
    public function accessToken(): string
    {
        $jetzt = time();
        $laeuft = $this->app->settings->int('token_expires', 0, Music::scope());
        $token = $this->app->settings->secret('access_token', '', Music::scope());

        if ($token !== '' && $laeuft > $jetzt + self::REFRESH_MARGIN) {
            return $token;
        }

        if (!Music::isConnected($this->app)) {
            return '';
        }

        return $this->refresh();
    }

    /**
     * Erneuern - unter der Sperre.
     *
     * Nach dem Erhalt der Sperre wird NOCH EINMAL nachgesehen: ein
     * anderer Prozess hat das Token womoeglich schon erneuert, waehrend
     * wir gewartet haben. Ohne diese zweite Pruefung erneuerten beide
     * nacheinander, und der zweite verbraucht den Refresh-Token, den
     * der erste gerade bekommen hat.
     */
    private function refresh(): string
    {
        $this->app->db->value('SELECT pg_advisory_lock(' . self::LOCK_ID . ')');

        try {
            $this->app->settings->flush();

            $jetzt = time();
            $laeuft = $this->app->settings->int('token_expires', 0, Music::scope());
            $token = $this->app->settings->secret('access_token', '', Music::scope());

            if ($token !== '' && $laeuft > $jetzt + self::REFRESH_MARGIN) {
                return $token;
            }

            $ergebnis = $this->token([
                'grant_type'    => 'refresh_token',
                'refresh_token' => $this->app->settings->secret('refresh_token', '', Music::scope()),
            ]);

            if (!$ergebnis['ok']) {
                return '';
            }

            return $this->app->settings->secret('access_token', '', Music::scope());
        } finally {
            $this->app->db->value('SELECT pg_advisory_unlock(' . self::LOCK_ID . ')');
        }
    }

    /**
     * Der Aufruf an /api/token - fuer beide Faelle derselbe.
     *
     * @param array<string, string> $felder
     * @return array{ok: bool, error: string}
     */
    private function token(array $felder): array
    {
        $antwort = Http::form(self::ACCOUNTS . '/api/token', $felder, [
            'Authorization' => 'Basic ' . base64_encode(
                Music::clientId($this->app) . ':' . Music::clientSecret($this->app)
            ),
        ]);

        $daten = $antwort->json;

        if (!$antwort->ok() || !isset($daten['access_token'])) {
            $grund = (string) ($daten['error_description'] ?? $daten['error'] ?? '');

            /*
             * invalid_grant heisst: der Refresh-Token gilt nicht mehr.
             * Dann ist auch jeder weitere Versuch vergeblich, und die
             * gespeicherten Token sind nur noch Ballast, der so
             * aussieht, als waere man verbunden.
             */
            if (str_contains($grund, 'invalid_grant')) {
                Music::disconnect($this->app);
            }

            $this->app->log('Musik: Spotify-Token nicht bekommen - ' . ($grund !== '' ? $grund : 'unbekannt'));

            return ['ok' => false, 'error' => $grund !== '' ? $grund : translate('music.error.token')];
        }

        $this->app->settings->setSecret('access_token', (string) $daten['access_token'], Music::scope());
        $this->app->settings->set(
            'token_expires',
            time() + max(60, (int) ($daten['expires_in'] ?? 3600)),
            Music::scope()
        );

        /*
         * Der neue Refresh-Token kommt nicht immer mit. Kommt er, MUSS
         * er den alten ersetzen - der ist ab jetzt ungueltig. Kommt er
         * nicht, gilt der alte weiter, und ihn zu leeren waere das Ende
         * der Verbindung.
         */
        if (!empty($daten['refresh_token'])) {
            $this->app->settings->setSecret('refresh_token', (string) $daten['refresh_token'], Music::scope());
        }

        return ['ok' => true, 'error' => ''];
    }

    // -----------------------------------------------------------------
    //  Die Aufrufe
    // -----------------------------------------------------------------

    /**
     * Ein Aufruf an die Spotify-API.
     *
     * Gibt das gelesene JSON zurueck, null bei 204 (Spotify antwortet
     * so, wenn gerade nichts laeuft) und false, wenn es schiefging.
     * Drei Faelle, drei Rueckgaben - "nichts laeuft" ist kein Fehler
     * und darf nicht wie einer aussehen.
     *
     * @return array<string, mixed>|null|false
     */
    public function request(string $methode, string $pfad, ?string $rumpf = null): array|null|false
    {
        /*
         * Erst die Sperre, dann das Token: auch eine Erneuerung waere
         * ein Aufruf bei Spotify. Kein Eintrag im Log - die Sperre
         * steht dort schon einmal, als sie begann, und eine Zeile je
         * abgewiesenem Takt waere wieder das Rauschen, in dem man sie
         * nicht findet.
         */
        if (Music::blockedUntil($this->app) > time()) {
            return false;
        }

        $token = $this->accessToken();

        if ($token === '') {
            /*
             * Das gehoert ins Log wie jede andere Absage. Ohne diese
             * Zeile war es der einzige Weg, auf dem ein Aufruf
             * scheitern konnte, ohne eine Spur zu hinterlassen - und
             * dann sucht man den Fehler bei Spotify, obwohl hier
             * schlicht kein Zugang hinterlegt ist.
             */
            $this->app->log('Musik: Spotify ' . $methode . ' ' . $pfad . ' - kein Zugangstoken');

            return false;
        }

        $warten = 0;
        $antwort = self::call($methode, self::API . $pfad, [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ], $rumpf, $warten);

        $code = $antwort->status;

        if ($code === 429) {
            $sekunden = self::blockFor($warten);
            $bis = time() + $sekunden;

            $this->app->settings->set('blocked_until', $bis, Music::scope());

            $grund = (string) ($antwort->json['error']['reason'] ?? $antwort->json['error']['message'] ?? '');

            $this->app->log(
                'Musik: Spotify ' . $methode . ' ' . $pfad . ' -> 429'
                . ($grund === '' ? '' : ' (' . $grund . ')')
                . ' - Retry-After: ' . ($warten > 0 ? $warten . ' s' : 'keine Angabe')
                . ' - Pause fuer ' . $sekunden . ' s, bis ' . date('d.m. H:i:s', $bis)
            );

            return false;
        }

        // 204 und 202 sind Spotifys "hab ich, sag aber nichts dazu" -
        // so antwortet es, wenn gerade nichts laeuft und auf jeden
        // Steuerbefehl. Das ist kein Fehler und darf nicht wie einer
        // aussehen.
        if ($code === 204 || $code === 202) {
            return null;
        }

        if (!$antwort->ok()) {
            /*
             * Mit der Antwort von Spotify im Klartext, gekuerzt.
             * Spotify schreibt dort hin, woran es lag ("Invalid access
             * token", "API rate limit exceeded", "Bad request") - und
             * eine nackte Zahl im Log heisst sonst: ausprobieren, bis
             * man es errraet.
             */
            $grund = trim(preg_replace('/\s+/', ' ', substr($antwort->body, 0, 200)) ?? '');

            $this->app->log(
                'Musik: Spotify ' . $methode . ' ' . $pfad . ' -> ' . $code
                . ($grund === '' ? '' : ' | ' . $grund)
            );

            return false;
        }

        return $antwort->json !== [] ? $antwort->json : null;
    }

    /**
     * Wie lange nach einem 429 Ruhe ist.
     *
     * Fuer sich, damit es sich ohne Spotify pruefen laesst: fehlt die
     * Angabe oder ist sie Unsinn, eine Minute; mehr als einen Tag
     * nie.
     */
    public static function blockFor(int $retryAfter): int
    {
        if ($retryAfter <= 0) {
            return self::BLOCK_DEFAULT;
        }

        return min(self::BLOCK_MAX, $retryAfter);
    }

    /**
     * Der Aufruf selbst - mit dem Kopf "Retry-After".
     *
     * Eigenes curl statt Http::request(): der Kern gibt die Koepfe der
     * Antwort nicht heraus, und ohne "Retry-After" bliebe nur raten,
     * wie lange Spotify Ruhe will. Ein Netzfehler wird wie bei
     * Http::request() geworfen.
     *
     * @param list<string> $koepfe
     */
    private static function call(string $methode, string $url, array $koepfe, ?string $rumpf, int &$warten): HttpResult
    {
        $griff = curl_init($url);

        if ($griff === false) {
            throw new RuntimeException(translate('http.curl_failed'));
        }

        $warten = 0;

        curl_setopt_array($griff, [
            CURLOPT_CUSTOMREQUEST  => strtoupper($methode),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $koepfe,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($griff, string $zeile) use (&$warten): int {
                if (preg_match('/^retry-after:\s*(\d+)/i', $zeile, $treffer) === 1) {
                    $warten = (int) $treffer[1];
                }

                return strlen($zeile);
            },
        ]);

        if ($rumpf !== null) {
            curl_setopt($griff, CURLOPT_POSTFIELDS, $rumpf);
        }

        $roh = curl_exec($griff);

        if ($roh === false) {
            $fehler = curl_error($griff);
            curl_close($griff);

            throw new RuntimeException(translate('http.request_failed', [
                'method' => strtoupper($methode),
                'url'    => $url,
                'error'  => $fehler,
            ]));
        }

        $status = (int) curl_getinfo($griff, CURLINFO_HTTP_CODE);
        curl_close($griff);

        $gelesen = json_decode((string) $roh, true);

        return new HttpResult($status, (string) $roh, is_array($gelesen) ? $gelesen : []);
    }

    /** @return array<string, mixed>|null|false */
    public function get(string $pfad): array|null|false
    {
        return $this->request('GET', $pfad);
    }

    // -----------------------------------------------------------------
    //  Was die Oberflaeche braucht
    // -----------------------------------------------------------------

    /** @return array<string, mixed>|null|false */
    public function queue(): array|null|false
    {
        return $this->get('/me/player/queue');
    }

    /** @return array<string, mixed>|null|false */
    public function currentlyPlaying(): array|null|false
    {
        return $this->get('/me/player/currently-playing');
    }

    /**
     * Laeuft gerade wirklich etwas?
     *
     * Drei Dinge muessen stimmen, und jedes davon kommt vor:
     *
     *   - Spotify antwortet ueberhaupt mit etwas. Ist der Player zu,
     *     kommt 204 ohne Inhalt.
     *   - Es haengt ein Titel dran. Bei einer Werbung oder einem
     *     Podcast-Kapitel kann das Feld leer sein.
     *   - is_playing ist wahr. Pausiert ist nicht "laeuft" - auf einen
     *     Hinweis hin landet man sonst auf einer Seite, auf der nichts
     *     passiert.
     *
     * Das alte System hatte dafuer isSpotifyRunning() und fragte nur,
     * ob ueberhaupt etwas kam - ein pausierter Player galt dort als
     * laufend.
     *
     * Schlank mit Absicht: die Ueberlegung "ist gerade etwas zu
     * sagen?" soll nicht die halbe Warteschlange und einen
     * Datenbankzugriff kosten.
     */
    public function isPlaying(): bool
    {
        $laeuft = $this->currentlyPlaying();

        return is_array($laeuft)
            && !empty($laeuft['is_playing'])
            && is_array($laeuft['item'] ?? null);
    }

    /** @return array<string, mixed>|null|false */
    public function playerState(): array|null|false
    {
        return $this->get('/me/player');
    }

    /**
     * Die zuletzt gespielten Titel, neuester zuerst.
     *
     * Die ganz alte Fassung des alten Systems zeigte drei davon
     * zwischen "Laeuft gerade" und "Als Naechstes" - und das ist die
     * Antwort auf "wie hiess das eben nochmal?", die sonst im Chat
     * landet.
     *
     * @return array<string, mixed>|null|false
     */
    public function recent(int $limit = 3): array|null|false
    {
        return $this->get('/me/player/recently-played?limit=' . max(1, min(50, $limit)));
    }

    /**
     * Titel suchen.
     *
     * @return list<array<string, mixed>>
     */
    /**
     * Die Adresse einer Suche.
     *
     * OHNE "limit". Spotify weist jede Suche mit 400 "Invalid limit"
     * ab, auch bei einem Wert im erlaubten Bereich - was es dort nicht
     * mag, sagt es nicht. Also nehmen wir seine Vorgabe (20) und
     * kuerzen selbst; zwanzig Treffer sieht sich ohnehin niemand ganz
     * an.
     *
     * Der Markt bleibt drin: er sorgt dafuer, dass nur vorgeschlagen
     * wird, was sich hier auch abspielen laesst - und das alte System
     * schickte ihn ebenfalls mit.
     */
    public static function searchPath(string $art, string $begriff, string $markt): string
    {
        return '/search?' . http_build_query([
            'type'   => $art,
            'market' => $markt,
            'q'      => $begriff,
        ]);
    }

    /** Der Markt dieser Installation - eine Stelle, nicht drei. */
    public function market(): string
    {
        return Music::market($this->app);
    }

    public function searchTracks(string $begriff, int $limit = 25): array|false
    {
        $begriff = trim($begriff);

        if ($begriff === '') {
            return [];
        }

        $daten = $this->get(self::searchPath('track', $begriff, $this->market()));

        /*
         * false heisst "Spotify hat abgewiesen" - das steht im Log und
         * darf oben nicht wie "nichts gefunden" aussehen. Wer nichts
         * findet, tippt anders; wer abgewiesen wird, sieht nach.
         */
        if ($daten === false) {
            return false;
        }

        return is_array($daten)
            ? array_slice(array_values((array) ($daten['tracks']['items'] ?? [])), 0, max(1, $limit))
            : [];
    }

    /**
     * Interpreten suchen.
     *
     * @return list<array<string, mixed>>
     */
    public function searchArtists(string $begriff, int $limit = 25): array|false
    {
        $begriff = trim($begriff);

        if ($begriff === '') {
            return [];
        }

        $daten = $this->get(self::searchPath('artist', $begriff, $this->market()));

        if ($daten === false) {
            return false;
        }

        return is_array($daten)
            ? array_slice(array_values((array) ($daten['artists']['items'] ?? [])), 0, max(1, $limit))
            : [];
    }

    /** @return array<string, mixed>|null */
    public function track(string $id): ?array
    {
        $daten = $this->get('/tracks/' . rawurlencode($id));

        return is_array($daten) ? $daten : null;
    }

    /**
     * Mehrere Interpreten auf einmal - fuer die Genres eines Titels.
     *
     * Ein Titel hat bei Spotify keine Genres, seine Interpreten schon.
     * Genau so prueft das alte System den Genre-Bann.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>>
     */
    public function artists(array $ids): array
    {
        $ids = array_values(array_filter(array_map('strval', $ids)));

        if ($ids === []) {
            return [];
        }

        $daten = $this->get('/artists?ids=' . rawurlencode(implode(',', array_slice($ids, 0, 50))));

        return is_array($daten) ? array_values((array) ($daten['artists'] ?? [])) : [];
    }

    /** In die Warteschlange legen. */
    public function enqueue(string $uri): bool
    {
        return $this->request('POST', '/me/player/queue?uri=' . rawurlencode($uri)) !== false;
    }

    public function next(): bool
    {
        return $this->request('POST', '/me/player/next') !== false;
    }

    public function previous(): bool
    {
        return $this->request('POST', '/me/player/previous') !== false;
    }

    /**
     * Weiterspielen auf dem aktiven Geraet.
     *
     * Mit '{}' als Rumpf: ohne Rumpf schickt curl bei PUT keine
     * Laenge mit, und ein leeres Objekt heisst fuer Spotify "da
     * weitermachen, wo es stand".
     */
    public function play(): bool
    {
        return $this->request('PUT', '/me/player/play', '{}') !== false;
    }

    /**
     * Die Wiedergabe auf ein Geraet holen und dort weiterspielen.
     *
     * Noetig, wenn Spotify kein Geraet mehr als aktiv fuehrt - das
     * passiert schon nach einigen Minuten Pause. Ein schlichtes
     * "play" laeuft dann ins Leere (404 NO_ACTIVE_DEVICE); das
     * Uebergeben mit play=true setzt dort fort, wo es stand.
     */
    public function transferAndPlay(string $geraet): bool
    {
        $rumpf = json_encode(['device_ids' => [$geraet], 'play' => true]);

        return $this->request('PUT', '/me/player', (string) $rumpf) !== false;
    }

    /** @return array<string, mixed>|null|false */
    public function devices(): array|null|false
    {
        return $this->get('/me/player/devices');
    }

    public function pause(): bool
    {
        return $this->request('PUT', '/me/player/pause', '{}') !== false;
    }

    public function setVolume(int $prozent): bool
    {
        $prozent = max(0, min(100, $prozent));

        return $this->request('PUT', '/me/player/volume?volume_percent=' . $prozent) !== false;
    }

    /** Den laufenden Titel in die eigene Bibliothek legen. */
    public function saveTrack(string $id): bool
    {
        return $this->request('PUT', '/me/tracks?ids=' . rawurlencode($id)) !== false;
    }
}
