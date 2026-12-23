<?php
/**
 * Webhooks: an welche Adressen eine gebuchte Spende gemeldet wird.
 *
 * Drei Teile: die Adressen (Einzelzeilen mit + und -), die Zustellungen,
 * die nicht angekommen sind, und darunter die Bedingungen fuer
 * Empfaenger - wer einen Webhook baut, soll nicht im Quelltext nach den
 * Kopfzeilen suchen muessen.
 *
 * Testen steht in eigenen Formularen unter dem Hauptformular und wird
 * per form="…" an seinen Knopf gehaengt: Formulare lassen sich nicht
 * ineinander stecken.
 *
 * @var callable $e
 * @var callable $url
 * @var callable $asset
 * @var list<array{id: int, url: string, active: bool, has_secret: bool}> $hooks
 * @var list<array<string, mixed>> $problems
 * @var int $delivered
 * @var string $example
 * @var bool $canEdit
 * @var string $csrf
 * @var string $notice
 * @var string $error
 */

use TwitchController\Plugin\TipGoals\Legal;
use TwitchController\Plugin\TipGoals\Webhooks;

$ziel = $url('/display/goals/tips/webhooks');
$einstellungen = $url('/display/goals/tips/settings');

// Mindestens eine Zeile, damit man nicht erst "+" suchen muss.
$zeilen = $hooks === [] ? [['id' => 0, 'url' => '', 'active' => true, 'has_secret' => false]] : $hooks;

$beispiel = json_encode(json_decode($example, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
<div class="row">
    <a class="btn btn-ghost" href="<?= $e($url('/account/plugins')) ?>">
        <?= $e(translate('common.back')) ?>
    </a>
    <a class="btn btn-ghost" href="<?= $e($url('/display/goals/tips')) ?>">
        <?= $e(translate('tips.to_goals')) ?>
    </a>
</div>

<h1><?= $e(translate('tips.webhooks')) ?></h1>
<p class="lead"><?= $e(translate('tips.webhooks.lead')) ?></p>

<?php if ($notice !== ''): ?>
    <div class="note note-ok" style="word-break:break-word;"><?= $e($notice) ?></div>
<?php endif ?>
<?php if ($error !== ''): ?>
    <div class="note note-error" style="word-break:break-word;"><?= $e($error) ?></div>
<?php endif ?>

<div class="tabs">
    <a class="tab" href="<?= $e($einstellungen . '/page') ?>"><?= $e(translate('tips.tab.page')) ?></a>

    <?php foreach (Legal::PAGES as $schluessel => $titel): ?>
        <a class="tab" href="<?= $e($einstellungen . '/' . rawurlencode($schluessel)) ?>"><?= $e(Legal::title($schluessel)) ?></a>
    <?php endforeach ?>

    <a class="tab" href="<?= $e($url('/display/goals/tips/appearance')) ?>"><?= $e(translate('tips.appearance')) ?></a>
    <a class="tab is-active" href="<?= $e($ziel) ?>"><?= $e(translate('tips.webhooks')) ?></a>
</div>

<div class="card">
    <div class="card-head">
        <h2><?= $e(translate('tips.webhooks.addresses')) ?></h2>
    </div>

    <p class="hint"><?= $e(translate('tips.webhooks.addresses_hint', ['min' => (string) Webhooks::MIN_SECRET])) ?></p>

    <form method="post" action="<?= $e($ziel) ?>" id="tip-hooks-form">
        <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save">

        <div data-tip-hooks
             data-secret-placeholder="<?= $e(translate('tips.webhooks.secret_new', ['min' => (string) Webhooks::MIN_SECRET])) ?>">
            <?php foreach ($zeilen as $nummer => $hook): ?>
                <div class="tip-hook" data-tip-hook style="border:1px solid var(--line); border-radius:10px; padding:12px; margin-bottom:10px;">
                    <input type="hidden" name="hooks[<?= (int) $nummer ?>][id]" value="<?= (int) $hook['id'] ?>">

                    <label style="display:block;">
                        <span class="hint"><?= $e(translate('tips.webhooks.url')) ?></span><br>
                        <input class="input" type="url" name="hooks[<?= (int) $nummer ?>][url]" style="width:100%;"
                               placeholder="https://…" value="<?= $e($hook['url']) ?>" <?= $canEdit ? '' : 'disabled' ?>>
                    </label>

                    <label style="display:block; margin-top:8px;">
                        <span class="hint"><?= $e(translate('tips.webhooks.secret')) ?>
                            <?php if ($hook['has_secret']): ?>
                                <span data-secret-set>– <strong><?= $e(translate('tips.webhooks.secret_set')) ?></strong></span>
                            <?php endif ?>
                        </span><br>
                        <span class="row" style="gap:6px; flex-wrap:nowrap;">
                            <?php /*
                                Nie vorausgefuellt: das Geheimnis verlaesst
                                den Server nicht. Leer lassen heisst behalten.
                            */ ?>
                            <input class="input mono" type="text" name="hooks[<?= (int) $nummer ?>][secret]" style="flex:1;"
                                   autocomplete="off" spellcheck="false"
                                   placeholder="<?= $e($hook['has_secret']
                                       ? translate('tips.webhooks.secret_keep')
                                       : translate('tips.webhooks.secret_new', ['min' => (string) Webhooks::MIN_SECRET])) ?>"
                                   <?= $canEdit ? '' : 'disabled' ?>>
                            <?php if ($canEdit): ?>
                                <button class="btn btn-ghost btn-small" type="button" data-tip-hook-generate
                                        title="<?= $e(translate('tips.webhooks.generate_hint')) ?>">
                                    <?= $e(translate('tips.webhooks.generate')) ?>
                                </button>
                            <?php endif ?>
                        </span>
                    </label>

                    <div class="row" style="margin-top:8px; justify-content:space-between;">
                        <label class="switch-field">
                            <input type="checkbox" name="hooks[<?= (int) $nummer ?>][active]" value="1"
                                   <?= $hook['active'] ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>>
                            <span class="switch-track"><span class="switch-knob"></span></span>
                            <span><?= $e(translate('tips.webhooks.active')) ?></span>
                        </label>

                        <?php if ($canEdit): ?>
                            <span class="row" style="gap:6px;">
                                <?php if ($hook['id'] > 0): ?>
                                    <button class="btn btn-ghost btn-small" type="submit" form="tip-hook-test-<?= (int) $hook['id'] ?>"
                                            title="<?= $e(translate('tips.webhooks.test_hint')) ?>">
                                        <?= $e(translate('tips.webhooks.test')) ?>
                                    </button>
                                <?php endif ?>
                                <button class="btn btn-ghost btn-small" type="button" data-tip-hook-remove
                                        title="<?= $e(translate('tips.webhooks.remove')) ?>">–</button>
                            </span>
                        <?php endif ?>
                    </div>
                </div>
            <?php endforeach ?>
        </div>

        <?php if ($canEdit): ?>
            <div class="row" style="margin-top:6px;">
                <button class="btn btn-ghost btn-small" type="button" data-tip-hook-add>+ <?= $e(translate('tips.webhooks.add')) ?></button>
                <button class="btn btn-small" type="submit"><?= $e(translate('common.save')) ?></button>
            </div>
        <?php endif ?>
    </form>

    <?php if ($canEdit): ?>
        <?php foreach ($hooks as $hook): ?>
            <form method="post" action="<?= $e($ziel) ?>" id="tip-hook-test-<?= (int) $hook['id'] ?>" hidden>
                <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="action" value="test">
                <input type="hidden" name="id" value="<?= (int) $hook['id'] ?>">
            </form>
        <?php endforeach ?>
    <?php endif ?>
</div>

<div class="card">
    <div class="card-head">
        <h2><?= $e(translate('tips.webhooks.deliveries')) ?></h2>
    </div>

    <p class="hint"><?= $e(translate('tips.webhooks.delivered_count', ['count' => (string) $delivered])) ?></p>

    <?php if ($problems === []): ?>
        <p><?= $e(translate('tips.webhooks.no_problems')) ?></p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th><?= $e(translate('tips.webhooks.col_donation')) ?></th>
                    <th><?= $e(translate('tips.webhooks.col_state')) ?></th>
                    <th><?= $e(translate('tips.webhooks.col_error')) ?></th>
                    <?php if ($canEdit): ?><th></th><?php endif ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($problems as $zeile): ?>
                    <tr>
                        <td>
                            <?= $e((string) ($zeile['twitch_display_name'] ?? '') ?: '–') ?>
                            <?php if (($zeile['amount_eur'] ?? null) !== null): ?>
                                · <?= $e(number_format((float) $zeile['amount_eur'], 2, ',', '.')) ?> €
                            <?php endif ?>
                            <br><span class="hint mono" style="word-break:break-all;"><?= $e((string) $zeile['url']) ?></span>
                        </td>
                        <td>
                            <?= $e(translate('tips.webhooks.state_' . (string) $zeile['status'])) ?><br>
                            <span class="hint"><?= $e(translate('tips.webhooks.attempts', ['count' => (string) $zeile['attempts']])) ?></span>
                        </td>
                        <td style="word-break:break-word;"><span class="hint"><?= $e((string) $zeile['last_error']) ?></span></td>
                        <?php if ($canEdit): ?>
                            <td>
                                <form method="post" action="<?= $e($ziel) ?>">
                                    <input type="hidden" name="csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="action" value="resend">
                                    <input type="hidden" name="id" value="<?= (int) $zeile['id'] ?>">
                                    <button class="btn btn-ghost btn-small" type="submit"><?= $e(translate('tips.webhooks.resend')) ?></button>
                                </form>
                            </td>
                        <?php endif ?>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
</div>

<?php /*
    Die Bedingungen fuer Empfaenger. Feste Werte (Kopfzeilen, Felder,
    Codes) stehen hier im Markup, die Erklaerungen in den Sprachdateien.
*/ ?>
<div class="card">
    <div class="card-head">
        <h2><?= $e(translate('tips.webhooks.docs')) ?></h2>
    </div>

    <p><?= $e(translate('tips.webhooks.docs_lead', ['timeout' => (string) Webhooks::TIMEOUT])) ?></p>

    <h3><?= $e(translate('tips.webhooks.docs_headers')) ?></h3>
    <table>
        <tbody>
            <tr><td class="mono">Content-Type</td><td class="mono">application/json</td></tr>
            <tr><td class="mono">X-Tips-Timestamp</td><td><?= $e(translate('tips.webhooks.docs_h_ts')) ?></td></tr>
            <tr><td class="mono">X-Tips-Signature</td><td><?= $e(translate('tips.webhooks.docs_h_sig')) ?></td></tr>
            <tr><td class="mono">X-Farm-Timestamp<br>X-Farm-Signature</td><td><?= $e(translate('tips.webhooks.docs_h_farm')) ?></td></tr>
        </tbody>
    </table>

    <h3><?= $e(translate('tips.webhooks.docs_body')) ?></h3>
    <pre class="mono" style="white-space:pre-wrap; word-break:break-all;"><?= $e((string) $beispiel) ?></pre>
    <table>
        <tbody>
            <tr><td class="mono">event</td><td><?= $e(translate('tips.webhooks.docs_f_event')) ?></td></tr>
            <tr><td class="mono">provider_tx</td><td><?= $e(translate('tips.webhooks.docs_f_tx')) ?></td></tr>
            <tr><td class="mono">amount_eur / net_eur</td><td><?= $e(translate('tips.webhooks.docs_f_amount')) ?></td></tr>
            <tr><td class="mono">twitch_user_id / twitch_login</td><td><?= $e(translate('tips.webhooks.docs_f_twitch')) ?></td></tr>
            <tr><td class="mono">anonymous</td><td><?= $e(translate('tips.webhooks.docs_f_anon')) ?></td></tr>
            <tr><td class="mono">token</td><td><?= $e(translate('tips.webhooks.docs_f_token')) ?></td></tr>
            <tr><td class="mono">goal_id</td><td><?= $e(translate('tips.webhooks.docs_f_goal')) ?></td></tr>
        </tbody>
    </table>
    <p class="hint"><?= $e(translate('tips.webhooks.docs_privacy')) ?></p>

    <h3><?= $e(translate('tips.webhooks.docs_signature')) ?></h3>
    <p><?= $e(translate('tips.webhooks.docs_signature_text')) ?></p>
    <pre class="mono" style="white-space:pre-wrap;">$ts   = $_SERVER['HTTP_X_TIPS_TIMESTAMP'] ?? '';
$sig  = $_SERVER['HTTP_X_TIPS_SIGNATURE'] ?? '';
$body = file_get_contents('php://input');   // roh, NICHT neu kodieren

$soll = 'sha256=' . hash_hmac('sha256', $ts . '.' . $body, $geheimnis);

if (!hash_equals($soll, $sig) || abs(time() - (int) $ts) > 600) {
    http_response_code(403);
    exit;
}</pre>

    <h3><?= $e(translate('tips.webhooks.docs_answers')) ?></h3>
    <table>
        <tbody>
            <tr><td class="mono">2xx</td><td><?= $e(translate('tips.webhooks.docs_a_ok')) ?></td></tr>
            <tr><td class="mono">408, 412, 425, 429, 5xx</td><td><?= $e(translate('tips.webhooks.docs_a_retry')) ?></td></tr>
            <tr><td class="mono"><?= $e(translate('tips.webhooks.docs_a_timeout_code')) ?></td><td><?= $e(translate('tips.webhooks.docs_a_retry')) ?></td></tr>
            <tr><td class="mono"><?= $e(translate('tips.webhooks.docs_a_other_code')) ?></td><td><?= $e(translate('tips.webhooks.docs_a_failed')) ?></td></tr>
        </tbody>
    </table>
    <p class="hint"><?= $e(translate('tips.webhooks.docs_retry')) ?></p>
    <p class="hint"><?= $e(translate('tips.webhooks.docs_test')) ?></p>
</div>
