<?php

declare(strict_types=1);

namespace TwitchController\Plugin\Music;

use TwitchController\Core\App;
use TwitchController\Core\Http\Response;

/**
 * Die Steuer-API.
 *
 * Aus dem alten System uebernommen (public/api.php), und zwar die
 * Haelfte, die nicht an einem Menschen haengt: Lautstaerke, Titel
 * vor und zurueck, "laeuft gerade etwas", den laufenden Titel in die
 * eigene Bibliothek legen.
 *
 * Sie haengt an einem GERAET, nicht an einer Sitzung - ein eigenes
 * Bediengeraet, eine Tastenkombination, ein Skript. Darum gibt es keinen
 * Login, sondern einen Token, und darum sind die Aufrufe 1:1 wie
 * frueher aufgebaut:
 *
 *   /music/api?a=currentVolume&token=...
 *
 * So muss an den Knoepfen nur der Rechnername getauscht werden.
 *
 * Anders als frueher braucht JEDE Aktion den Token - auch "running".
 * Ohne ihn verriete es Fremden, ob gerade Musik laeuft; Nutzen null,
 * Auskunft umsonst.
 *
 * Die Entscheidungen stehen hier als reine Funktionen (knows,
 * tokenOk, volumeTarget, volumeOf), damit sie sich ohne Spotify und
 * ohne Netz pruefen lassen. handle() ist die Klammer darum.
 */
final class Api
{
    /** Um so viel Prozent geht es je Schritt - wie im alten System. */
    public const STEP = 10;

    /** @var list<string> */
    public const ACTIONS = [
        'running',
        'currentVolume',
        'raiseVolume',
        'lowerVolume',
        'nextTrack',
        'previousTrack',
        'play',
        'pause',
        'addToFavorites',
    ];

    public static function knows(string $aktion): bool
    {
        return in_array($aktion, self::ACTIONS, true);
    }

    /**
     * Stimmt der Token?
     *
     * hash_equals vergleicht in gleichbleibender Zeit - ein
     * gewoehnlicher Vergleich bricht beim ersten falschen Zeichen ab
     * und verraet damit, wie weit man schon richtig lag.
     *
     * Ein leerer erwarteter Token heisst NEIN, nicht "egal". Sonst
     * stuende die Anlage nach einem misslungenen Einrichten offen.
     */
    public static function tokenOk(string $erwartet, string $gegeben): bool
    {
        if ($erwartet === '' || strlen($gegeben) !== strlen($erwartet)) {
            return false;
        }

        return hash_equals($erwartet, $gegeben);
    }

    /**
     * Die neue Lautstaerke - in Schritten von zehn, innerhalb von 0
     * bis 100.
     */
    public static function volumeTarget(string $aktion, int $aktuell): int
    {
        $aktuell = max(0, min(100, $aktuell));

        return $aktion === 'lowerVolume'
            ? max(0, $aktuell - self::STEP)
            : min(100, $aktuell + self::STEP);
    }

    /**
     * Die Lautstaerke aus dem Zustand des Abspielers.
     *
     * null heisst "kein aktives Geraet" - und das ist etwas anderes
     * als 0. Bei 0 laeuft Spotify und ist stumm; bei null laeuft
     * nichts, und ein Lauter waere ins Leere gesprochen.
     */
    public static function volumeOf(mixed $zustand): ?int
    {
        if (!is_array($zustand)) {
            return null;
        }

        $geraet = $zustand['device'] ?? null;

        if (!is_array($geraet) || !isset($geraet['volume_percent'])) {
            return null;
        }

        return max(0, min(100, (int) $geraet['volume_percent']));
    }

    /**
     * Spielt der Abspieler gerade?
     *
     * null heisst wieder "kein aktives Geraet" - dann gibt es weder
     * etwas fortzusetzen noch etwas anzuhalten.
     */
    public static function playingOf(mixed $zustand): ?bool
    {
        if (!is_array($zustand) || !is_array($zustand['device'] ?? null)) {
            return null;
        }

        return !empty($zustand['is_playing']);
    }

    /**
     * Welches Geraet soll aufwachen, wenn keines aktiv ist?
     *
     * Aus der Liste von /me/player/devices: gesperrte Geraete
     * (is_restricted) nehmen keine Befehle an und fallen weg. Ein
     * Computer geht vor - dort laeuft beim Streamen die Musik -,
     * sonst das erste, das uebrig bleibt.
     */
    public static function deviceToWake(mixed $liste): ?string
    {
        $geraete = is_array($liste) && is_array($liste['devices'] ?? null) ? $liste['devices'] : [];
        $erstes = null;

        foreach ($geraete as $geraet) {
            if (!is_array($geraet) || !empty($geraet['is_restricted'])) {
                continue;
            }

            $id = (string) ($geraet['id'] ?? '');

            if ($id === '') {
                continue;
            }

            if (($geraet['type'] ?? '') === 'Computer') {
                return $id;
            }

            $erstes ??= $id;
        }

        return $erstes;
    }

    /**
     * Die Lautstaerke aus der Geraeteliste, wenn keines aktiv ist.
     *
     * Genommen wird das Geraet, das "play" aufwecken wuerde - also
     * das, auf dem die Musik weiterginge. Kennt Spotify keines oder
     * meldet es keine Lautstaerke (supports_volume false), null.
     */
    public static function volumeOfDevices(mixed $liste): ?int
    {
        $id = self::deviceToWake($liste);

        if ($id === null) {
            return null;
        }

        foreach ($liste['devices'] as $geraet) {
            if (is_array($geraet) && (string) ($geraet['id'] ?? '') === $id) {
                if (($geraet['supports_volume'] ?? true) === false || !isset($geraet['volume_percent'])) {
                    return null;
                }

                return max(0, min(100, (int) $geraet['volume_percent']));
            }
        }

        return null;
    }

    /**
     * Laeuft gerade etwas?
     *
     * Gemeint ist: spielt es WIRKLICH. Im alten System reichte eine
     * nicht leere Antwort von "currently playing" - die kommt aber
     * auch in der Pause, nur mit is_playing false. Ein Knopf, der
     * damit zwischen play und pause umschaltet, schickte nach einer
     * Pause deshalb noch einmal pause statt play.
     */
    public static function runningFrom(mixed $laeuft): bool
    {
        return is_array($laeuft) && !empty($laeuft['is_playing']);
    }

    // -----------------------------------------------------------------
    //  Ausfuehren
    // -----------------------------------------------------------------

    /**
     * Eine Aktion ausfuehren - der Token ist an dieser Stelle schon
     * geprueft.
     *
     * Zu den Statuscodes: ein Fehler ist nur, was WIRKLICH einer
     * ist. Dass gerade nichts laeuft, gehoert nicht dazu - der
     * Aufruf ist dann durchgegangen, die Verbindung stand, es gab
     * nur nichts zu holen oder zu aendern. Das antwortet mit 200 und
     * einem leeren Wert.
     *
     * 502 bleibt fuer "Spotify lehnt ab", 503 fuer "gar nicht
     * verbunden", 404 fuer addToFavorites ohne laufenden Titel - da
     * gibt es wirklich nichts zu speichern.
     */
    public static function handle(App $app, string $aktion): Response
    {
        if (!Music::isConnected($app)) {
            return Response::json(['error' => 'Spotify not connected'], 503);
        }

        $spotify = new Spotify($app);

        switch ($aktion) {
            /*
             * Die beiden fragt ein Bediengeraet im Takt (Stream Deck:
             * alle drei Sekunden). Sie antworten aus dem gemerkten
             * Stand und nie direkt von Spotify - siehe
             * Music::PLAYER_CACHE_TTL.
             */
            case 'running':
                return Response::json(['running' => (bool) (Music::playerNow($app)['playing'] ?? false)]);

            case 'currentVolume':
                /*
                 * Steht die Musik schon laenger, fuehrt Spotify kein
                 * Geraet mehr als aktiv - die Lautstaerke kommt dann
                 * aus der Geraeteliste (Music::rememberPlayer). Ein
                 * Bediengeraet soll sie auch in der Pause anzeigen
                 * koennen.
                 */
                $laut = Music::playerNow($app)['volume'] ?? null;

                /*
                 * Reiner Text und nicht JSON - so war es frueher, und
                 * ein Geraet, das die Zahl in eine Beschriftung
                 * schreibt, will genau das.
                 *
                 * Ohne aktives Geraet kommt ein Leerstring - und
                 * zwar mit 200, nicht mit 404.
                 *
                 * Das alte System schickte dort einen leeren 404
                 * ("http_response_code(404); exit"). Hinter nginx kam
                 * damit wirklich nichts an; hinter Apache nicht. Der
                 * ersetzt einen leeren Koerper bei einem FEHLERstatus
                 * durch seine eigene Seite "404 Not Found - The
                 * requested URL was not found on this server", und
                 * die ist von "diese Route gibt es nicht" nicht zu
                 * unterscheiden. Genau danach haben wir eine halbe
                 * Stunde gesucht.
                 *
                 * Bei 200 fasst er nichts an. Das Geraet am anderen
                 * Ende liest dann wirklich nichts - und "nichts"
                 * heisst hier "gerade keine Lautstaerke", was kein
                 * Fehler ist, sondern ein Zustand.
                 */
                return $laut === null
                    ? Response::text('')
                    : Response::text((string) $laut);

            case 'raiseVolume':
            case 'lowerVolume':
                $zustand = $spotify->playerState();
                $laut = self::volumeOf($zustand);

                /*
                 * Kein aktives Geraet ist auch hier kein Fehler: der
                 * Aufruf ist durchgegangen, die Verbindung stand, es
                 * gab nur gerade nichts zu aendern.
                 *
                 * "volume": null statt eines leeren Koerpers, damit
                 * die Antwort lesbares JSON bleibt - wer sie sonst
                 * auspackt, faellt bei einer leeren Zeichenkette auf
                 * die Nase.
                 */
                if ($laut === null) {
                    return Response::json(['volume' => null]);
                }

                $ziel = self::volumeTarget($aktion, $laut);

                if (!$spotify->setVolume($ziel)) {
                    return Response::json(['error' => 'Spotify error'], 502);
                }

                Music::storePlayer($app, (bool) self::playingOf($zustand), $ziel);

                return Response::json(['volume' => $ziel]);

            case 'nextTrack':
                return $spotify->next()
                    ? Response::json(['ok' => true])
                    : Response::json(['error' => 'Spotify error'], 502);

            case 'previousTrack':
                return $spotify->previous()
                    ? Response::json(['ok' => true])
                    : Response::json(['error' => 'Spotify error'], 502);

            case 'play':
            case 'pause':
                $zustand = $spotify->playerState();

                if ($zustand === false) {
                    return Response::json(['error' => 'Spotify error'], 502);
                }

                $spielt = self::playingOf($zustand);
                $soll = $aktion === 'play';

                /*
                 * Kein aktives Geraet. Fuer "pause" heisst das: es
                 * laeuft ohnehin nichts - kein Fehler, nichts zu tun.
                 *
                 * Fuer "play" nicht: Spotify fuehrt ein Geraet schon
                 * nach einigen Minuten Pause nicht mehr als aktiv,
                 * und genau dann drueckt man auf Play. Also ein
                 * bekanntes Geraet aufwecken und dort weiterspielen.
                 * Kennt Spotify gar keines (App zu), bleibt es bei
                 * "playing": null.
                 */
                if ($spielt === null) {
                    if (!$soll) {
                        Music::storePlayer($app, false, Music::playerCache($app)['volume'] ?? null);

                        return Response::json(['playing' => null]);
                    }

                    $liste = $spotify->devices();

                    if ($liste === false) {
                        return Response::json(['error' => 'Spotify error'], 502);
                    }

                    $geraet = self::deviceToWake($liste);

                    if ($geraet === null) {
                        return Response::json(['playing' => null]);
                    }

                    if (!$spotify->transferAndPlay($geraet)) {
                        return Response::json(['error' => 'Spotify error'], 502);
                    }

                    Music::storePlayer($app, true, Music::playerCache($app)['volume'] ?? null);

                    return Response::json(['ok' => true, 'playing' => true]);
                }

                /*
                 * Steht es schon so, wird Spotify gar nicht gefragt.
                 * Ein "pause" auf Pause beantwortet es mit 403
                 * ("Restriction violated") - fuer den Knopf ist das
                 * aber genau das gewuenschte Ergebnis.
                 */
                $geklappt = $spielt === $soll || ($soll ? $spotify->play() : $spotify->pause());

                if (!$geklappt) {
                    return Response::json(['error' => 'Spotify error'], 502);
                }

                Music::storePlayer($app, $soll, self::volumeOf($zustand));

                return Response::json(['ok' => true, 'playing' => $soll]);

            case 'addToFavorites':
                $laeuft = $spotify->currentlyPlaying();
                $titel = is_array($laeuft) ? ($laeuft['item'] ?? null) : null;
                $id = is_array($titel) ? (string) ($titel['id'] ?? '') : '';

                if ($id === '') {
                    return Response::json(['error' => 'Nothing playing'], 404);
                }

                /*
                 * In die SPOTIFY-Bibliothek, nicht in die Merkliste
                 * eines Zuschauers. Die gehoert dort einer
                 * Twitch-Kennung, und ein Token ist niemand.
                 */
                return $spotify->saveTrack($id)
                    ? Response::json(['ok' => true, 'id' => $id])
                    : Response::json(['error' => 'Spotify error'], 502);
        }

        return Response::json(['error' => 'Unknown action'], 400);
    }
}
