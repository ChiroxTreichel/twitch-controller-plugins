/*
 * ===================================================================
 *  Tip-Goals: die Webhook-Zeilen
 * ===================================================================
 *
 * Zeilen dazu und weg, Geheimnis erzeugen. Ohne JavaScript bleibt eine
 * Zeile, und Speichern geht trotzdem.
 *
 * Laeuft auf jeder Verwaltungsseite mit (admin.assets) und tut nichts,
 * wo es [data-tip-hooks] nicht gibt.
 */
(function () {
    'use strict';

    function start() {
        var liste = document.querySelector('[data-tip-hooks]');
        var hinzu = document.querySelector('[data-tip-hook-add]');

        if (!liste) {
            return;
        }

        // Die Feldnamen neu durchzaehlen: hooks[0], hooks[1], ...
        function nummerieren() {
            Array.prototype.forEach.call(liste.querySelectorAll('[data-tip-hook]'), function (zeile, nummer) {
                Array.prototype.forEach.call(zeile.querySelectorAll('[name^="hooks["]'), function (feld) {
                    feld.name = feld.name.replace(/^hooks\[\d+\]/, 'hooks[' + nummer + ']');
                });
            });
        }

        // Eine Zeile leeren: keine id, nichts eingetragen, an, kein Test.
        function leeren(zeile) {
            Array.prototype.forEach.call(zeile.querySelectorAll('input'), function (feld) {
                if (feld.type === 'checkbox') {
                    feld.checked = true;
                } else if (/\[id\]$/.test(feld.name)) {
                    feld.value = '0';
                } else {
                    feld.value = '';
                }
            });

            Array.prototype.forEach.call(zeile.querySelectorAll('[form^="tip-hook-test-"]'), function (knopf) {
                knopf.remove();
            });

            var gesetzt = zeile.querySelector('[data-secret-set]');
            if (gesetzt) {
                gesetzt.remove();
            }

            var geheim = zeile.querySelector('[name$="[secret]"]');
            if (geheim) {
                geheim.placeholder = liste.getAttribute('data-secret-placeholder') || '';
            }
        }

        liste.addEventListener('click', function (ereignis) {
            var weg = ereignis.target.closest('[data-tip-hook-remove]');
            if (weg) {
                var zeile = weg.closest('[data-tip-hook]');

                // Die letzte Zeile bleibt als leere stehen - sonst fehlte
                // die Vorlage fuer "+".
                if (liste.querySelectorAll('[data-tip-hook]').length > 1) {
                    zeile.remove();
                } else {
                    leeren(zeile);
                }

                nummerieren();

                return;
            }

            var erzeugen = ereignis.target.closest('[data-tip-hook-generate]');
            if (erzeugen && window.crypto && window.crypto.getRandomValues) {
                var bytes = new Uint8Array(32);
                window.crypto.getRandomValues(bytes);

                var feld = erzeugen.closest('[data-tip-hook]').querySelector('[name$="[secret]"]');
                feld.value = Array.prototype.map.call(bytes, function (b) {
                    return ('0' + b.toString(16)).slice(-2);
                }).join('');
                feld.select();
            }
        });

        if (hinzu) {
            hinzu.addEventListener('click', function () {
                var vorlage = liste.querySelector('[data-tip-hook]');
                if (!vorlage) {
                    return;
                }

                var neu = vorlage.cloneNode(true);
                leeren(neu);
                liste.appendChild(neu);
                nummerieren();
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
