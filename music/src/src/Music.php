<?php

declare(strict_types=1);

namespace TwitchController\Plugin\Music;

use TwitchController\Core\App;
use TwitchController\Core\Config\Settings;
use TwitchController\Core\Twitch\TokenStore;

/**
 * ===================================================================
 *  Songwuensche: was eingestellt ist
 * ===================================================================
 *
 * Im alten System stand das an drei Orten: die Zugangsdaten in einer
 * .env, der Schalter und die Abkuehlzeit in token.json (mitten unter
 * den Zugangstoken), und die Regeln als fuenf <li> im HTML.
 *
 * Hier liegt alles in den Einstellungen dieses Plugins. Die
 * Zugangsdaten verschluesselt - sie stehen sonst im Klartext in der
 * Datenbank, und ein Spotify-Konto ist ein Konto.
 */
final class Music
{
    public const SLUG = 'music';

    /**
     * Wie lange ein Zuschauer zwischen zwei Wuenschen warten muss.
     *
     * Vorgabe wie im alten System. Die Grenzen sind dieselben wie im
     * alten Formular: unter einer Minute ist keine Abkuehlzeit, ueber
     * einer Stunde keine Warteschlange mehr.
     */
    public const DEFAULT_COOLDOWN = 15;
    public const MIN_COOLDOWN = 1;
    public const MAX_COOLDOWN = 60;

    /**
     * Die Regeln, die der Zuschauer annehmen muss.
     *
     * Im alten System standen sie fest im HTML - wer sie aendern
     * wollte, aenderte eine PHP-Datei. Es sind die fuenf von dort, als
     * Vorgabe: wer nichts eintraegt, bekommt sie und muss sich nicht
     * erst welche ausdenken.
     *
     * @var list<string>
     */
    public const DEFAULT_RULES = [
        'Keine politische Musik - weder links, noch rechts, noch sonstwas.',
        'Keine deutsche Schlagermusik.',
        'Kein "boeser" Deutschrap.',
        'Keine Musik, die von Selbstschaedigung handelt.',
        'Parodie-/Comedysongs sind nur auf Nachfrage erlaubt.',
    ];

    /** Mehr Regeln liest niemand, und laenger auch nicht. */
    public const MAX_RULES = 20;
    public const MAX_RULE_LENGTH = 200;

    public static function scope(): string
    {
        return Settings::pluginScope(self::SLUG);
    }

    // -----------------------------------------------------------------
    //  Der Betrieb
    // -----------------------------------------------------------------

    /**
     * Nimmt die Seite ueberhaupt Wuensche an?
     *
     * Getrennt vom Plugin-Schalter: das Plugin kann laufen - Overlay,
     * Warteschlange, Bannliste - waehrend gerade niemand wuenschen
     * soll. Genau dafuer gab es im alten Admin das Auswahlfeld
     * "Songwuensche erlauben".
     */
    public static function enabled(App $app): bool
    {
        return $app->settings->bool('enabled', true, self::scope());
    }

    public static function setEnabled(App $app, bool $an): void
    {
        $app->settings->set('enabled', $an, self::scope());
    }

    /** Die Abkuehlzeit in Minuten. */
    public static function cooldown(App $app): int
    {
        return max(self::MIN_COOLDOWN, min(
            self::MAX_COOLDOWN,
            $app->settings->int('cooldown', self::DEFAULT_COOLDOWN, self::scope())
        ));
    }

    /**
     * Die Regeln, Zeile fuer Zeile.
     *
     * Gespeichert als ein Textfeld mit Zeilenumbruechen und nicht als
     * Liste von Feldern: es sind fuenf Saetze, und ein Textfeld ist
     * dafuer das einfachere Werkzeug - hinein, heraus, fertig.
     *
     * @return list<string>
     */
    public static function rules(App $app): array
    {
        $roh = trim($app->settings->string('rules', '', self::scope()));

        if ($roh === '') {
            return self::DEFAULT_RULES;
        }

        return self::parseRules($roh);
    }

    /**
     * Aus einem Textfeld eine Liste.
     *
     * Ohne App, damit sich genau das pruefen laesst: leere Zeilen,
     * Aufzaehlungszeichen, die jemand mitkopiert, und die Grenzen.
     *
     * @return list<string>
     */
    public static function parseRules(string $text): array
    {
        $zeilen = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            // Wer eine Liste aus einem Dokument kopiert, bringt die
            // Punkte und Striche mit. Die stehen auf der Seite ohnehin
            // schon davor - zweimal sieht nach Fehler aus.
            $zeile = trim((string) preg_replace('/^\s*[-*\x{2022}\x{2013}]\s*/u', '', $zeile));

            if ($zeile === '') {
                continue;
            }

            if (preg_match('/^.{0,' . self::MAX_RULE_LENGTH . '}/us', $zeile, $treffer) === 1) {
                $zeile = $treffer[0];
            }

            $zeilen[] = $zeile;

            if (count($zeilen) >= self::MAX_RULES) {
                break;
            }
        }

        return $zeilen;
    }

    public static function setRules(App $app, string $text): void
    {
        $app->settings->set('rules', implode("\n", self::parseRules($text)), self::scope());
    }

    // -----------------------------------------------------------------
    //  Wie gross der Platz im Overlay ist
    // -----------------------------------------------------------------

    /**
     * Vorgabe: so breit, dass ein langer Titel neben das Bild passt,
     * und so hoch wie Bild plus Fortschrittsbalken.
     *
     * Im alten System gab es das nicht - die Seite fuellte die
     * Browserquelle, und die Groesse stellte man in OBS ein. Hier
     * gehoert der Platz in eine Flaeche mit anderen, und dafuer muss
     * seine Groesse bekannt sein.
     */
    public const DEFAULT_WIDTH = 560;
    public const DEFAULT_HEIGHT = 120;

    /**
     * Die Grenzen sind weit: eine Buehne kann 3840 breit sein, und wer
     * nur das Bild will, nimmt 80. Zu klein waere trotzdem keine
     * Anzeige mehr, sondern ein Fleck.
     */
    public const MIN_SIZE = 80;
    public const MAX_SIZE = 3840;

    public static function width(App $app): int
    {
        return self::size($app->settings->int('width', self::DEFAULT_WIDTH, self::scope()), self::DEFAULT_WIDTH);
    }

    public static function height(App $app): int
    {
        return self::size($app->settings->int('height', self::DEFAULT_HEIGHT, self::scope()), self::DEFAULT_HEIGHT);
    }

    // -----------------------------------------------------------------
    //  Wo der Platz im Overlay steht
    // -----------------------------------------------------------------

    /**
     * Der groesste sinnvolle Abstand: eine Buehne ist 3840 breit, und
     * weiter weg als ihr Rand faengt niemand etwas an.
     */
    public const MAX_OFFSET = 3840;

    /** Abstand von links. */
    public static function offsetX(App $app): int
    {
        return self::offset($app->settings->int('offset_x', 0, self::scope()));
    }

    /** Abstand von oben. */
    public static function offsetY(App $app): int
    {
        return self::offset($app->settings->int('offset_y', 0, self::scope()));
    }

    /**
     * Ein Abstand liegt zwischen 0 und dem Rand der Buehne.
     *
     * Die 0 ist hier - anders als bei der Groesse - kein Platzhalter
     * fuer eine Vorgabe, sondern die Antwort: kein Abstand. Der Kasten
     * haengt dann in der oberen linken Ecke, denn von dort wird
     * gemessen.
     */
    public static function offset(int $wert): int
    {
        return max(0, min(self::MAX_OFFSET, $wert));
    }

    // -----------------------------------------------------------------
    //  Wie der Platz im Overlay aussieht
    // -----------------------------------------------------------------

    /**
     * Dunkel wie der Rest dieses Systems, oder hell wie das alte
     * obs.php (weisser Grund, schwarze Schrift).
     *
     * Eine Entscheidung ueber den Stream und nicht ueber den
     * Geschmack: auf einem hellen Spiel verschwindet ein dunkler
     * Kasten, auf einem dunklen ein heller.
     */
    public const THEMES = ['dark', 'light'];

    public static function theme(App $app): string
    {
        return self::normalizeTheme($app->settings->string('theme', 'dark', self::scope()));
    }

    public static function normalizeTheme(string $wert): string
    {
        $wert = strtolower(trim($wert));

        return in_array($wert, self::THEMES, true) ? $wert : 'dark';
    }

    /**
     * Eine Groesse auf den erlaubten Bereich bringen.
     *
     * Die 0 ist ausdruecklich die Vorgabe und nicht das Kleinstmass:
     * ein leeres Feld heisst "wie vorgesehen", und das ist die
     * haeufigste Eingabe.
     */
    public static function size(int $wert, int $vorgabe): int
    {
        if ($wert <= 0) {
            return $vorgabe;
        }

        return max(self::MIN_SIZE, min(self::MAX_SIZE, $wert));
    }

    // -----------------------------------------------------------------
    //  Der Hinweis im Chat
    // -----------------------------------------------------------------

    /**
     * Grenzen wie beim Timer-Plugin - dort laeuft er ja.
     *
     * Nachgebaut und nicht von dort geholt: das Timer-Plugin kann
     * fehlen, und eine Klasse, die es dann nicht gibt, waere hier ein
     * Fehler beim Laden statt einer Karte, die nicht erscheint.
     */
    public const TIMER_INTERVAL_MIN = 5;
    public const TIMER_INTERVAL_MAX = 120;
    public const TIMER_DEFAULT_INTERVAL = 30;
    public const TIMER_MAX_MESSAGE = 400;

    /** Die Kennung, unter der der Timer beim Timer-Plugin steht. */
    public const TIMER_ID = 'music';

    /**
     * Einen Text auf seine Laenge bringen.
     *
     * Mit mb_substr, wo es das gibt: sonst faellt der Schnitt mitten
     * in einen Umlaut, und im Chat steht ein Fragezeichen. Ohne
     * mbstring ist substr die zweitbeste Antwort - dieselbe Stelle,
     * nur zeichenweise unsauber.
     */
    public static function cut(string $text, int $laenge): string
    {
        return function_exists('mb_substr')
            ? mb_substr($text, 0, $laenge)
            : substr($text, 0, $laenge);
    }

    /**
     * Gibt es ueberhaupt etwas zu posten?
     *
     * Kein eigener Schalter: die beiden Textfelder SIND der Schalter.
     * Wer nichts geschrieben hat, will nichts posten - und ein Haken
     * daneben, den man auch noch setzen muss, ist eine zweite Stelle
     * fuer dieselbe Entscheidung.
     */
    public static function timerEnabled(App $app): bool
    {
        return trim(self::timerMessageOn($app)) !== '' || trim(self::timerMessageOff($app)) !== '';
    }

    public static function timerInterval(App $app): int
    {
        return self::timerIntervalOf($app->settings->int('timer_interval', self::TIMER_DEFAULT_INTERVAL, self::scope()));
    }

    public static function timerIntervalOf(int $wert): int
    {
        if ($wert <= 0) {
            return self::TIMER_DEFAULT_INTERVAL;
        }

        return max(self::TIMER_INTERVAL_MIN, min(self::TIMER_INTERVAL_MAX, $wert));
    }

    public static function timerLines(App $app): int
    {
        return max(0, $app->settings->int('timer_lines', 0, self::scope()));
    }

    /** Was im Chat steht, solange gewuenscht werden darf. */
    public static function timerMessageOn(App $app): string
    {
        return $app->settings->string('timer_message_on', '', self::scope());
    }

    /** Und was, solange nicht. */
    public static function timerMessageOff(App $app): string
    {
        return $app->settings->string('timer_message_off', '', self::scope());
    }

    /**
     * Der Text, der jetzt dran waere - oder nichts.
     *
     * Drei Gruende fuer "nichts", und alle drei sind dasselbe: es gibt
     * gerade nichts zu sagen.
     *
     *   - Es laeuft keine Musik. Dann ist ein Hinweis auf die Seite
     *     eine Einladung zu einer leeren Warteschlange.
     *   - Der Text fuer diesen Fall ist leer. Wer ihn nicht schreibt,
     *     will ihn nicht posten.
     *   - Spotify ist nicht verbunden.
     */
    public static function timerMessage(App $app): string
    {
        if (!self::isConnected($app) || !self::timerEnabled($app)) {
            return '';
        }

        /*
         * Hier wird bei Spotify nachgefragt und nicht im eigenen
         * Zustand nachgesehen: der Takt schreibt ihn nur bei
         * Aenderung, und "seit zwoelf Minuten unveraendert" heisst
         * weder laeuft noch laeuft nicht.
         */
        return self::timerTextFor(
            (new Spotify($app))->isPlaying(),
            self::enabled($app),
            self::timerMessageOn($app),
            self::timerMessageOff($app)
        );
    }

    /**
     * Welcher der beiden Texte jetzt gilt - und ob ueberhaupt einer.
     *
     * Die Entscheidung steht fuer sich und nicht zwischen den
     * Abfragen: so laesst sie sich pruefen, ohne Spotify und ohne
     * Datenbank. Sie ist der Kern der ganzen Karte, und ein Kern, den
     * man nur im laufenden Betrieb sehen kann, ist einer, den niemand
     * ansieht.
     *
     * Gefragt wird im Moment des Postens. Wer die Wuensche mitten im
     * Stream abschaltet, bekommt beim naechsten Mal den anderen Text -
     * und nicht den, der beim Einstellen galt.
     *
     * @param bool   $laeuft   spielt Spotify gerade etwas?
     * @param bool   $offen    duerfen Zuschauer sich etwas wuenschen?
     * @param string $wennAuf  Text fuer "Songwuensche erlaubt"
     * @param string $wennZu   Text fuer "Songwuensche nicht erlaubt"
     */
    public static function timerTextFor(bool $laeuft, bool $offen, string $wennAuf, string $wennZu): string
    {
        /*
         * Laeuft nichts, gibt es nichts zu sagen - auch dann nicht,
         * wenn gewuenscht werden darf. Ein Hinweis auf die Seite waere
         * eine Einladung zu einer leeren Warteschlange.
         */
        if (!$laeuft) {
            return '';
        }

        /*
         * Ein leeres Feld ist eine Antwort und kein Versehen: wer den
         * Text fuer diesen Zustand nicht schreibt, will ihn nicht
         * posten. Dann bleibt es still, und der andere Zustand postet
         * trotzdem.
         */
        return trim($offen ? $wennAuf : $wennZu);
    }

    // -----------------------------------------------------------------
    //  Der Zugang zu Spotify
    // -----------------------------------------------------------------

    /**
     * Die Anwendungsdaten aus dem Spotify-Entwicklerkonto.
     *
     * Die Kennung ist oeffentlich - sie steht in jeder Adresse, die zu
     * Spotify fuehrt. Das Geheimnis nicht, darum verschluesselt.
     */
    public static function clientId(App $app): string
    {
        return trim($app->settings->string('client_id', '', self::scope()));
    }

    public static function clientSecret(App $app): string
    {
        return $app->settings->secret('client_secret', '', self::scope());
    }

    public static function hasCredentials(App $app): bool
    {
        return self::clientId($app) !== ''
            && $app->settings->hasSecret('client_secret', self::scope());
    }

    /**
     * Wohin Spotify nach der Anmeldung zurueckschickt.
     *
     * Muss im Entwicklerkonto Zeichen fuer Zeichen genauso eingetragen
     * sein - Spotify vergleicht stur. Darum wird sie hier gebaut und
     * nicht eingetippt: eine abgetippte Adresse ist eine Fehlerquelle,
     * die man erst beim Anmelden bemerkt.
     */
    public static function redirectUri(App $app): string
    {
        return $app->url('/account/music/callback');
    }

    /**
     * Die Freigaben, die wir brauchen.
     *
     * Genau die des alten Systems, und keine mehr:
     *
     *   user-modify-playback-state   Titel in die Warteschlange
     *   user-read-playback-state     was laeuft, Lautstaerke, Geraet
     *   user-read-currently-playing  der laufende Titel
     *   user-read-recently-played    der Titel davor
     *   user-library-modify          "in die Bibliothek" im Panel
     */
    public const SCOPES = [
        'user-modify-playback-state',
        'user-read-playback-state',
        'user-read-currently-playing',
        'user-read-recently-played',
        'user-library-modify',
    ];

    /**
     * Was das Overlay anzeigt.
     *
     * An EINER Stelle, weil es von zweien gebraucht wird: der Takt
     * schickt es bei Aenderung, und die frisch geladene Seite bekommt
     * es gleich mit. Zwei Fassungen desselben Zustands liefen
     * auseinander, sobald eine davon ein Feld dazubekommt.
     *
     * @return array<string, mixed>
     */
    public static function overlayState(App $app): array
    {
        $leer = [
            'playing'  => false,
            'uri'      => '',
            'name'     => '',
            'artists'  => '',
            'image'    => '',
            'duration' => 0,
            'progress' => 0,
            'wishedBy' => '',
        ];

        if (!self::isConnected($app)) {
            return $leer;
        }

        $laeuft = (new Spotify($app))->currentlyPlaying();

        return self::overlayStateFrom($app, is_array($laeuft) ? $laeuft : null);
    }

    /**
     * Der Zustand fuers Overlay aus einer Antwort von
     * /me/player/currently-playing, die schon da ist - der Worker holt
     * sie einmal und braucht sie auch fuer die Warteschlange.
     *
     * @param array<string, mixed>|null $laeuft
     * @return array{playing: bool, uri: string, name: string, artists: string, image: string, duration: int, progress: int, wishedBy: string}
     */
    public static function overlayStateFrom(App $app, ?array $laeuft): array
    {
        $leer = [
            'playing'  => false,
            'uri'      => '',
            'name'     => '',
            'artists'  => '',
            'image'    => '',
            'duration' => 0,
            'progress' => 0,
            'wishedBy' => '',
        ];

        $titel = is_array($laeuft) ? ($laeuft['item'] ?? null) : null;

        if (!is_array($titel)) {
            return $leer;
        }

        $uri = (string) ($titel['uri'] ?? '');

        return [
            'playing'  => (bool) ($laeuft['is_playing'] ?? false),
            'uri'      => $uri,
            'name'     => (string) ($titel['name'] ?? ''),
            'artists'  => implode(', ', array_filter(array_map(
                static fn (array $a): string => (string) ($a['name'] ?? ''),
                (array) ($titel['artists'] ?? [])
            ))),
            'image'    => (string) ($titel['album']['images'][0]['url'] ?? ''),
            'duration' => (int) ($titel['duration_ms'] ?? 0),
            'progress' => (int) ($laeuft['progress_ms'] ?? 0),
            'wishedBy' => $uri !== '' ? Wishes::wishedBy($app, $uri) : '',
        ];
    }

    public static function isConnected(App $app): bool
    {
        return $app->settings->hasSecret('refresh_token', self::scope());
    }

    /**
     * Wie oft der Worker nachsieht, solange nichts laeuft - in Sekunden.
     *
     * Laeuft etwas, fragt er in jedem Takt (15 s); der Titel im
     * Overlay soll nicht hinterherhinken. Laeuft nichts, ist eine
     * Minute bis zum ersten Titel verschmerzbar.
     */
    public const IDLE_POLL = 60;

    /**
     * Wie alt die Warteschlange hoechstens wird, solange Musik laeuft -
     * in Sekunden.
     *
     * Neu geholt wird sie sonst nur, wenn sich etwas aendert, das wir
     * mitbekommen: ein neuer Titel (sieht der Worker) oder ein Wunsch
     * (geht durch dieses Plugin). Was jemand direkt in Spotify
     * einreiht, sieht nur diese Frist.
     */
    public const QUEUE_REFRESH = 60;

    /**
     * Wie alt der Stand des Abspielers fuer die Steuer-API hoechstens
     * sein darf, bevor sie selbst bei Spotify nachfragt - in Sekunden.
     *
     * Ein Stream Deck fragt "running" und "currentVolume" alle drei
     * Sekunden, rund um die Uhr. Ging das jedes Mal zu Spotify, waren
     * es 40 Aufrufe je Minute - und Spotify sperrte mit
     * QUOTA_EXCEEDED fuer fast sechzehn Stunden. Jetzt antworten beide
     * aus diesem Stand: im Stream fuellt ihn der Worker in jedem Takt,
     * sonst fragt die API hoechstens einmal je Minute selbst. Was
     * ein Knopf selbst aendert (Play, Pause, Lautstaerke), steht
     * sofort darin.
     */
    public const PLAYER_CACHE_TTL = 60;

    /**
     * Der gemerkte Stand des Abspielers.
     *
     * @return array{at: int, playing: bool, volume: ?int}|null
     */
    public static function playerCache(App $app): ?array
    {
        $roh = json_decode($app->settings->string('player_cache', '', self::scope()), true);

        if (!is_array($roh) || !isset($roh['at'])) {
            return null;
        }

        return [
            'at'      => (int) $roh['at'],
            'playing' => !empty($roh['playing']),
            'volume'  => isset($roh['volume']) ? max(0, min(100, (int) $roh['volume'])) : null,
        ];
    }

    public static function storePlayer(App $app, bool $spielt, ?int $lautstaerke): void
    {
        $app->settings->set('player_cache', (string) json_encode([
            'at'      => time(),
            'playing' => $spielt,
            'volume'  => $lautstaerke,
        ]), self::scope());
    }

    /**
     * Den Stand des Abspielers fuer die Steuer-API: aus dem Merker,
     * solange er frisch ist, sonst EIN Aufruf bei Spotify.
     *
     * Sperrt Spotify oder geht der Aufruf schief, bleibt es beim
     * letzten Stand - lieber eine alte Zahl auf dem Knopf als ein
     * Aufruf, der die Sperre nur verlaengert.
     *
     * @return array{at: int, playing: bool, volume: ?int}|null
     */
    public static function playerNow(App $app): ?array
    {
        $gemerkt = self::playerCache($app);

        if ($gemerkt !== null && $gemerkt['at'] > time() - self::PLAYER_CACHE_TTL) {
            return $gemerkt;
        }

        if (self::blockedUntil($app) > time()) {
            return $gemerkt;
        }

        /*
         * Erst den Zeitstempel weiterschieben, dann fragen: kommen
         * gleichzeitig mehrere Abrufe an, geht nur der erste zu
         * Spotify, die anderen nehmen den alten Stand.
         */
        if ($gemerkt !== null) {
            self::storePlayer($app, $gemerkt['playing'], $gemerkt['volume']);
        }

        $spotify = new Spotify($app);
        $zustand = $spotify->playerState();

        if ($zustand === false) {
            return $gemerkt;
        }

        self::rememberPlayer($app, $zustand, $spotify);

        return self::playerCache($app);
    }

    /**
     * Den Stand aus einer Antwort von /me/player merken.
     *
     * Ohne aktives Geraet kommt keine Lautstaerke mit - dann steht sie
     * in der Geraeteliste. Die wird nur dann gefragt, also nicht, wenn
     * Musik laeuft.
     *
     * @param array<string, mixed>|null $zustand
     */
    public static function rememberPlayer(App $app, ?array $zustand, ?Spotify $spotify = null): void
    {
        $laut = Api::volumeOf($zustand);

        if ($laut === null) {
            $liste = ($spotify ?? new Spotify($app))->devices();
            $laut = is_array($liste) ? Api::volumeOfDevices($liste) : null;
        }

        self::storePlayer($app, Api::runningFrom($zustand), $laut);
    }

    /**
     * Was Seite und Panel aus der Zwischenablage bekommen.
     *
     * Sie fragen Spotify nie selbst: die Zwischenablage fuellt der
     * Worker (refreshQueue()), und ein Wunsch frischt sie gleich mit
     * auf. Vorher holte jeder Abruf nach, sobald sie aelter als
     * fuenfzehn Sekunden war - und das Steam Deck fragt alle drei
     * Sekunden, rund um die Uhr.
     *
     * @return array{current: ?array<string, mixed>, recent: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public static function queueData(App $app): array
    {
        $gespeichert = self::storedQueue($app);

        return [
            'current' => is_array($gespeichert['data']['current'] ?? null) ? $gespeichert['data']['current'] : null,
            'recent'  => array_values((array) ($gespeichert['data']['recent'] ?? [])),
            'items'   => array_values((array) ($gespeichert['data']['items'] ?? [])),
        ];
    }

    /**
     * Muss der Worker die Warteschlange jetzt neu holen?
     *
     * Ja, wenn es noch keine gibt, wenn ein anderer Titel laeuft als
     * darin steht, oder wenn Musik laeuft und sie aelter ist als
     * QUEUE_REFRESH. Laeuft nichts, aendert sich an ihr auch nichts,
     * was jemand sehen muesste.
     */
    public static function queueDue(App $app, string $laufendeUri, bool $spielt): bool
    {
        $gespeichert = self::storedQueue($app);

        if ($gespeichert === null) {
            return true;
        }

        $drin = (string) ($gespeichert['data']['current']['uri'] ?? '');

        if ($drin !== $laufendeUri) {
            return true;
        }

        return $spielt && $gespeichert['at'] <= time() - self::QUEUE_REFRESH;
    }

    /**
     * Holt die Warteschlange bei Spotify und legt sie in die
     * Zwischenablage.
     *
     * Ein Aufruf: /me/player/queue bringt den laufenden Titel als
     * "currently_playing" gleich mit. "Zuletzt gespielt" kommt nur dazu,
     * wenn ein anderer Titel laeuft als beim letzten Mal.
     *
     * Geht der Aufruf schief (Fehler, Sperre), bleibt die alte
     * Zwischenablage stehen - eine leere Liste hiesse "nichts in der
     * Warteschlange", und das stimmt dann nicht.
     */
    public static function refreshQueue(App $app, ?Spotify $spotify = null): bool
    {
        $spotify ??= new Spotify($app);
        $roh = $spotify->queue();

        if ($roh === false) {
            return false;
        }

        $vorige = self::storedQueue($app)['data'] ?? null;

        $aktuell = is_array($roh) && is_array($roh['currently_playing'] ?? null) ? $roh['currently_playing'] : null;

        $eintraege = array_values(array_filter(
            (array) (is_array($roh) ? ($roh['queue'] ?? []) : []),
            'is_array'
        ));

        $uris = array_map(static fn (array $e): string => (string) ($e['uri'] ?? ''), $eintraege);

        if ($aktuell !== null) {
            $uris[] = (string) ($aktuell['uri'] ?? '');
        }

        $wer = Wishes::wishedByMany($app, $uris);

        /*
         * Nur was die Seite anzeigt. Spotify schickt zu jedem Titel
         * eine Liste aller Laender, in denen er verfuegbar ist - das
         * sind mehrere Kilobyte je Eintrag, und die Warteschlange hat
         * zwanzig.
         */
        $schlank = static function (array $titel) use ($wer): array {
            $uri = (string) ($titel['uri'] ?? '');

            return [
                'uri'      => $uri,
                'id'       => (string) ($titel['id'] ?? ''),
                'name'     => (string) ($titel['name'] ?? ''),
                'artists'  => implode(', ', array_filter(array_map(
                    static fn (array $a): string => (string) ($a['name'] ?? ''),
                    (array) ($titel['artists'] ?? [])
                ))),
                'image'    => (string) ($titel['album']['images'][0]['url'] ?? ''),
                'url'      => (string) ($titel['external_urls']['spotify'] ?? ''),
                'wishedBy' => $wer[$uri] ?? '',
            ];
        };

        $laufendeUri = $aktuell !== null ? (string) ($aktuell['uri'] ?? '') : '';

        if (
            $laufendeUri !== ''
            && is_array($vorige)
            && (string) ($vorige['current']['uri'] ?? '') === $laufendeUri
            && is_array($vorige['recent'] ?? null)
        ) {
            $vorher = $vorige['recent'];
        } elseif ($laufendeUri === '') {
            // Laeuft nichts, gibt es auch kein "eben lief" zu holen.
            $vorher = is_array($vorige['recent'] ?? null) ? $vorige['recent'] : [];
        } else {
            /*
             * Spotify liefert hier Eintraege mit einem "track" darin,
             * nicht den Titel selbst. Der laufende Titel steht dort
             * auch schon, sobald er ein paar Sekunden laeuft - zweimal
             * untereinander saehe nach Fehler aus.
             */
            $roh = [];
            $zuletzt = $spotify->recent(4);

            foreach ((array) (is_array($zuletzt) ? ($zuletzt['items'] ?? []) : []) as $eintrag) {
                if (is_array($eintrag) && is_array($eintrag['track'] ?? null)
                    && (string) ($eintrag['track']['uri'] ?? '') !== $laufendeUri) {
                    $roh[] = $eintrag['track'];
                }
            }

            $vorher = array_map($schlank, array_slice($roh, 0, 3));
        }

        $app->settings->set('queue_cache', (string) json_encode([
            'at'   => time(),
            'data' => [
                'current' => $aktuell !== null ? $schlank($aktuell) : null,
                'recent'  => array_values($vorher),
                'items'   => array_map($schlank, $eintraege),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::scope());

        return true;
    }

    /** @return array{at: int, data: array<string, mixed>}|null */
    private static function storedQueue(App $app): ?array
    {
        $roh = json_decode($app->settings->string('queue_cache', '', self::scope()), true);

        if (!is_array($roh) || !is_array($roh['data'] ?? null)) {
            return null;
        }

        return ['at' => (int) ($roh['at'] ?? 0), 'data' => $roh['data']];
    }

    /**
     * Bis wann Spotify Ruhe will - 0, wenn es nichts gesagt hat.
     *
     * Geschrieben wird es in Spotify::request() beim ersten 429, und
     * alle lesen es von hier: der Worker, die oeffentliche Seite, die
     * Einstellungen. Es steht in der Datenbank, weil Webserver und
     * Worker getrennte Container sind und dieselbe Sperre achten
     * muessen.
     */
    public static function blockedUntil(App $app): int
    {
        return $app->settings->int('blocked_until', 0, self::scope());
    }

    // -----------------------------------------------------------------
    //  Live oder nicht - und der Test-Modus
    // -----------------------------------------------------------------

    /**
     * Wie lange der Test-Modus an bleibt, in Sekunden. Danach geht er
     * von selbst aus: vergessen bleibt er sonst die Nacht ueber an, und
     * das Plugin fragt Spotify wieder rund um die Uhr.
     */
    public const TEST_MODE_SECONDS = 300;

    /**
     * Wie lange ein ueber Helix geholter Live-Stand gilt. Den Wechsel
     * melden ohnehin stream.online / .offline sofort; Helix ist nur der
     * Rueckfall, etwa nach einem Update mitten im Stream.
     */
    private const LIVE_REFRESH_SECONDS = 300;

    /**
     * Darf der Worker Spotify gerade fragen?
     *
     * Nur waehrend des Streams oder im Test-Modus. Ausserhalb hoert
     * niemand zu, und jeder Aufruf zaehlt gegen das Kontingent, das
     * Spotify im November und Dezember mehrmals dichtgemacht hat.
     */
    public static function shouldPoll(App $app): bool
    {
        return self::testModeActive($app) || self::live($app);
    }

    /** Bis wann der Test-Modus laeuft (Unix-Zeit), 0 wenn aus. */
    public static function testModeUntil(App $app): int
    {
        $bis = $app->settings->int('test_mode_until', 0, self::scope());

        return $bis > time() ? $bis : 0;
    }

    public static function testModeActive(App $app): bool
    {
        return self::testModeUntil($app) > 0;
    }

    public static function setTestMode(App $app, bool $an): void
    {
        $app->settings->set('test_mode_until', $an ? time() + self::TEST_MODE_SECONDS : 0, self::scope());

        if ($an) {
            // Gleich beim naechsten Takt fragen, nicht erst nach der
            // Minute Leerlauf.
            $app->settings->set('next_poll', 0, self::scope());
        }
    }

    /**
     * Ist der eigene Kanal live?
     *
     * Aus den Events stream.online / .offline (siehe setLive()), mit
     * Helix als Rueckfall hoechstens alle fuenf Minuten - so wie beim
     * Auto-Shoutout.
     */
    public static function live(App $app): bool
    {
        $stand = $app->settings->bool('live', false, self::scope());
        $geprueft = $app->settings->int('live_checked_at', 0, self::scope());

        if (time() - $geprueft < self::LIVE_REFRESH_SECONDS) {
            return $stand;
        }

        $kanalId = $app->settings->string('twitch_broadcaster_id');
        if ($kanalId === '') {
            return false;
        }

        try {
            $antwort = $app->twitch->api()
                ->as(TokenStore::BROADCASTER)
                ->get('streams', ['user_id' => $kanalId]);
        } catch (\Throwable) {
            return $stand;
        }

        if (!$antwort->ok()) {
            return $stand;
        }

        $laeuft = is_array($antwort->json['data'][0] ?? null);
        self::setLive($app, $laeuft);

        return $laeuft;
    }

    public static function setLive(App $app, bool $an): void
    {
        $vorher = $app->settings->bool('live', false, self::scope());

        $app->settings->set('live', $an, self::scope());
        $app->settings->set('live_checked_at', time(), self::scope());

        if ($an && !$vorher) {
            // Stream faengt an: sofort fragen.
            $app->settings->set('next_poll', 0, self::scope());
        }
    }

    // -----------------------------------------------------------------
    //  Der Token der Steuer-API
    // -----------------------------------------------------------------

    /**
     * Wie lang der Token ist.
     *
     * 32 Bytes, als Hex also 64 Zeichen - dieselbe Laenge wie im
     * alten System. Er steht in Adressen, die auf einem Bediengeraet
     * hinterlegt sind; kuerzer waere bequemer und ratbar, laenger
     * brauchte niemand.
     */
    public const API_TOKEN_BYTES = 32;

    public static function apiToken(App $app): string
    {
        return $app->settings->secret('api_token', '', self::scope());
    }

    public static function setApiToken(App $app, string $token): void
    {
        $app->settings->setSecret('api_token', $token, self::scope());
    }

    /** Ein neuer Token - aus dem Zufall des Betriebssystems. */
    public static function newApiToken(): string
    {
        return bin2hex(random_bytes(self::API_TOKEN_BYTES));
    }

    /**
     * Einen Token anlegen, falls noch keiner da ist.
     *
     * Laeuft bei der Installation und bei jeder Aktualisierung. Beide
     * Male darf ein vorhandener NICHT ersetzt werden - sonst waeren
     * nach einem Update alle hinterlegten Knoepfe tot, und niemand
     * wuesste, warum.
     */
    public static function ensureApiToken(Settings $settings): bool
    {
        if ($settings->hasSecret('api_token', self::scope())) {
            return false;
        }

        $settings->setSecret('api_token', self::newApiToken(), self::scope());

        return true;
    }

    /** Der Name des verbundenen Spotify-Kontos, fuer die Anzeige. */
    public static function accountName(App $app): string
    {
        return $app->settings->string('account_name', '', self::scope());
    }

    /**
     * Das Land, in dem gesucht wird.
     *
     * Spotify braucht es: ohne Markt weist es die Suche ab. Das alte
     * System hatte dafuer ein festes "DE" im Code - hier kommt es aus
     * dem verbundenen Konto, denn wer aus Oesterreich streamt, bekommt
     * sonst Titel angeboten, die er nicht abspielen kann.
     *
     * DE ist der Rueckfall, nicht die Regel: eine Verbindung, die vor
     * dieser Aenderung entstanden ist, hat das Land noch nicht
     * gespeichert.
     */
    public const DEFAULT_MARKET = 'DE';

    public static function market(App $app): string
    {
        return self::normalizeMarket($app->settings->string('account_country', '', self::scope()));
    }

    /**
     * Ein Laenderkennzeichen nach ISO 3166-1 alpha-2 - oder der
     * Rueckfall.
     *
     * Zwei Buchstaben, sonst nichts: was Spotify nicht kennt, macht
     * aus einer Suche eine Fehlermeldung, und dann lieber DE als gar
     * keine Treffer.
     */
    public static function normalizeMarket(string $wert): string
    {
        $wert = strtoupper(trim($wert));

        return preg_match('/^[A-Z]{2}$/', $wert) === 1 ? $wert : self::DEFAULT_MARKET;
    }

    public static function disconnect(App $app): void
    {
        $app->settings->set('refresh_token', null, self::scope());
        $app->settings->set('access_token', null, self::scope());
        $app->settings->set('token_expires', 0, self::scope());
        $app->settings->set('account_name', '', self::scope());
        $app->settings->set('account_country', '', self::scope());

        // Die Warteschlange eines anderen Kontos gehoert nicht auf die
        // Seite. Die Sperre bleibt: Spotify zaehlt je App, nicht je Konto.
        $app->settings->set('queue_cache', '', self::scope());
    }
}
