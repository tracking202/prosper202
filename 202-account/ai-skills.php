<?php

declare(strict_types=1);

include_once(str_repeat("../", 1) . '202-config/connect.php');
require_once __DIR__ . '/../202-config/functions-account-ui.php';

use Prosper202\Database\Connection;
use Prosper202\Skills\InvalidSkillSettings;
use Prosper202\Skills\SkillAccount;
use Prosper202\Skills\SkillArchive;
use Prosper202\Skills\SkillFormat;
use Prosper202\Skills\SkillSettings;
use Prosper202\Skills\SkillUpdates;

/*
 * My Account › AI Skills: the media buyer skills (Prosper202\Skills) written
 * for the settings in the form, to preview, download as ZIPs for claude.ai or
 * install with `p202 skill install`, and a check for a SKILL.md someone
 * changed. A skill holds the settings and the account's currency, never a
 * figure from the account: the assistant reads those with the report tools,
 * through its own connection's access. GET /api/v3/reports/skills serves the
 * same text, a signed update in use included (SkillUpdates).
 */

AUTH::require_user();

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$bundle = SkillUpdates::forInstall(new Connection($db))->bundle();
$accountCurrency = SkillAccount::currency(new Connection($db), (int) $_SESSION['user_own_id']);

$settingErrors = [];
$settings = null;
try {
    $settings = SkillSettings::read($_GET, $accountCurrency, ['download']);
} catch (InvalidSkillSettings $ex) {
    $settingErrors = $ex->errors;
}

if ($settings !== null && array_key_exists('download', $_GET)) {
    $download = $_GET['download'];
    $ids = null;
    $name = '';
    if ($download === 'all') {
        $ids = $bundle->ids();
        $name = 'prosper202-skills.zip';
    } elseif (is_string($download) && $bundle->has($download)) {
        $ids = [$download];
        $name = $download . '.zip';
    }
    if ($ids === null) {
        $settingErrors['download'] = 'Not a skill. The skills are ' . implode(', ', $bundle->ids()) . ', or all.';
    } else {
        $zip = SkillArchive::zip($bundle->files($ids, $settings));
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($zip));
        header('Cache-Control: no-store');
        echo $zip;
        exit;
    }
}

// Checking a SKILL.md stores nothing; the token keeps another site from
// posting text here in the person's name all the same.
$checked = null;
$checkError = '';
$checkText = '';
$checkFolder = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!AUTH::check_csrf_token()) {
        $checkError = 'This form expired or did not come from this page, so nothing was checked. Reload the page and try again.';
    } else {
        $postedText = $_POST['skill_md'] ?? null;
        $postedFolder = $_POST['folder'] ?? null;
        if (!is_string($postedText) || trim($postedText) === '') {
            $checkError = 'Paste the text of the SKILL.md to check.';
        } elseif ($postedFolder !== null && !is_string($postedFolder)) {
            $checkError = 'The folder must be text.';
        } else {
            $checkText = $postedText;
            $checkFolder = trim((string) $postedFolder);
            if (strlen($checkFolder) > 255) {
                $checkError = 'The folder name is longer than 255 characters.';
            } else {
                $checked = SkillFormat::problems($checkText, $checkFolder === '' ? null : $checkFolder);
            }
        }
    }
}

/** The page's own address with these settings and more query values. */
$link = static function (array $more) use ($settings, $accountCurrency): string {
    $query = ($settings !== null ? $settings->asQuery($accountCurrency) : []) + $more;

    return 'ai-skills.php' . ($query === [] ? '' : '?' . http_build_query($query));
};

/** One flag value for a shell: words of the settings' own characters need no quotes. */
$shellWord = static fn (string $v): string => preg_match('/^[A-Za-z0-9._-]+$/D', $v) === 1 ? $v : '"' . $v . '"';
$installCommand = 'p202 skill install';
if ($settings !== null) {
    foreach ($settings->asQuery($accountCurrency) as $key => $value) {
        $installCommand .= ' --' . str_replace('_', '-', $key) . ' ' . $shellWord((string) $value);
    }
}

$field = static fn (string $key): string => isset($_GET[$key]) && is_string($_GET[$key]) ? $_GET[$key] : '';
$businessValue = $settings !== null ? $settings->business : $field('business');
$weekValue = $settings !== null ? $settings->weekStart : $field('week_start');
$fieldError = static function (string $key) use ($settingErrors, $e): string {
    return isset($settingErrors[$key]) ? '<div class="invalid-feedback d-block">' . $e($settingErrors[$key]) . '</div>' : '';
};
$invalid = static fn (string $key): string => isset($settingErrors[$key]) ? ' is-invalid' : '';
$advancedOpen = isset($settingErrors['currency']) || isset($settingErrors['conversion'])
    || isset($settingErrors['late_days']) || isset($settingErrors['week_start']);

template_top('AI Skills');  ?>

<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-stars"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">AI Skills</h1>
        <p class="p202-page-header__desc">Four media buying jobs written as skills an AI assistant follows with your Prosper202 reports. They hold your settings, never your figures.</p>
    </div>
    <?php if ($settings !== null) { ?>
    <div class="p202-page-header__actions">
        <a class="btn btn-primary" href="<?php echo $e($link(['download' => 'all'])); ?>"><i class="bi bi-download"></i> Download all four</a>
    </div>
    <?php } ?>
</div>

<?php if ($settingErrors !== []) { ?>
<div class="alert alert-danger p202-flash" role="alert">
    <i class="bi bi-x-circle"></i><div class="p202-flash__body">Some settings could not be read, so no skill was written. Fix the fields marked below.<?php
    if (isset($settingErrors['download'])) {
        echo ' ' . $e($settingErrors['download']);
    }
    foreach (array_diff_key($settingErrors, array_flip(SkillSettings::KEYS), ['download' => true]) as $key => $message) {
        echo ' ' . $e((string) $key) . ': ' . $e($message);
    } ?></div>
</div>
<?php } ?>

<div class="row g-4">
    <div class="col-12 col-lg-5">
        <section class="p202-panel mb-4" id="settings">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Your account</h2><span class="p202-panel__sub">written into every skill</span></div>
            <div class="p202-panel__body">
                <form method="get" action="ai-skills.php">
                    <div class="mb-3">
                        <label class="form-label" for="skill-business">What you sell</label>
                        <select class="form-select<?php echo $invalid('business'); ?>" id="skill-business" name="business">
                            <?php foreach (SkillSettings::BUSINESSES as $key => $business) { ?>
                            <option value="<?php echo $e($key); ?>"<?php echo $businessValue === $key ? ' selected' : ''; ?>><?php echo $e($business['label']); ?></option>
                            <?php } ?>
                        </select>
                        <?php echo $fieldError('business'); ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="skill-target">Target</label>
                        <input class="form-control<?php echo $invalid('target'); ?>" id="skill-target" name="target" inputmode="decimal"
                            value="<?php echo $e($settings !== null ? (string) $settings->target : $field('target')); ?>" placeholder="Optional">
                        <div class="form-text">The cost per conversion to stay under, in <?php echo $e($settings !== null ? $settings->currency : $accountCurrency); ?>; for an online store, the return on ad spend to reach (2.5 for 2.5x). Left empty, the assistant asks once and otherwise compares with the account's own average.</div>
                        <?php echo $fieldError('target'); ?>
                    </div>
                    <details class="p202-disclosure mb-3"<?php echo $advancedOpen ? ' open' : ''; ?>>
                        <summary>Advanced <span class="p202-disclosure__hint">currency, conversion name, late sales, week start</span></summary>
                        <div class="p202-disclosure__body">
                            <div class="mb-3">
                                <label class="form-label" for="skill-currency">Currency</label>
                                <input class="form-control<?php echo $invalid('currency'); ?>" id="skill-currency" name="currency" maxlength="3"
                                    value="<?php echo $e($settings !== null ? $settings->currency : $field('currency')); ?>">
                                <div class="form-text">Your account's currency unless you change it.</div>
                                <?php echo $fieldError('currency'); ?>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="skill-conversion">What a conversion is called</label>
                                <input class="form-control<?php echo $invalid('conversion'); ?>" id="skill-conversion" name="conversion" maxlength="40"
                                    value="<?php echo $e($settings !== null ? $settings->conversion : $field('conversion')); ?>">
                                <?php echo $fieldError('conversion'); ?>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="skill-late">Days a sale can arrive after its click</label>
                                <input class="form-control<?php echo $invalid('late_days'); ?>" id="skill-late" name="late_days" inputmode="numeric"
                                    value="<?php echo $e($settings !== null ? (string) $settings->lateDays : $field('late_days')); ?>">
                                <div class="form-text">The latest days are read as incomplete, so nothing is cut because of them.</div>
                                <?php echo $fieldError('late_days'); ?>
                            </div>
                            <div class="mb-1">
                                <label class="form-label" for="skill-week">Weeks start on</label>
                                <select class="form-select<?php echo $invalid('week_start'); ?>" id="skill-week" name="week_start">
                                    <option value="mon"<?php echo $weekValue !== 'sun' ? ' selected' : ''; ?>>Monday</option>
                                    <option value="sun"<?php echo $weekValue === 'sun' ? ' selected' : ''; ?>>Sunday</option>
                                </select>
                                <?php echo $fieldError('week_start'); ?>
                            </div>
                        </div>
                    </details>
                    <button class="btn btn-primary" type="submit">Update the skills</button>
                </form>
            </div>
        </section>

        <section class="p202-panel mb-4" id="install">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Install</h2></div>
            <div class="p202-panel__body">
                <p><strong>claude.ai:</strong> upload each skill's ZIP in the skills section of claude.ai's settings. Each ZIP holds one skill's folder.</p>
                <p class="mb-2"><strong>Claude Code:</strong> run this with the p202 command line, or unzip &ldquo;all four&rdquo; into <code>~/.claude/skills</code>.</p>
                <?php if ($settings !== null) { ?>
                <div class="p202-code mb-3">
                    <pre class="p202-code__value"><?php echo $e($installCommand); ?></pre>
                    <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="<?php echo $e($installCommand); ?>"><i class="bi bi-clipboard"></i> Copy</button>
                </div>
                <?php } ?>
                <p class="small text-secondary mb-0">The skills read your data with the Prosper202 connector's report tools, so they work wherever it is connected, with the access you gave it. They ask for no customer records. Without the connector, a skill works from the exports you paste.</p>
            </div>
        </section>
    </div>

    <div class="col-12 col-lg-7">
        <?php if ($settings !== null) {
            foreach ($bundle->ids() as $id) {
                $skill = $bundle->summary($id); ?>
        <section class="p202-panel mb-4" id="skill-<?php echo $e($id); ?>">
            <div class="p202-panel__head">
                <h2 class="p202-panel__title"><?php echo $e($skill['title']); ?></h2>
                <span class="p202-panel__sub"><?php echo $e($skill['folder']); ?></span>
            </div>
            <div class="p202-panel__body">
                <p><?php echo $e($skill['summary']); ?></p>
                <p class="small text-secondary mb-1">Ask it, for example:</p>
                <ul class="small">
                    <?php foreach ($skill['asks'] as $ask) { ?>
                    <li>&ldquo;<?php echo $e($ask); ?>&rdquo;</li>
                    <?php } ?>
                </ul>
                <p class="small text-secondary">Reports it reads: <?php echo $e(implode(', ', $skill['tools'])); ?>.</p>
                <details class="p202-disclosure mb-3">
                    <summary>SKILL.md</summary>
                    <div class="p202-disclosure__body">
                        <div class="p202-code">
                            <pre class="p202-code__value p202-code__value--long"><?php echo $e($bundle->render($id, $settings)); ?></pre>
                        </div>
                    </div>
                </details>
                <a class="btn btn-secondary btn-sm" href="<?php echo $e($link(['download' => $id])); ?>"><i class="bi bi-download"></i> Download ZIP</a>
            </div>
        </section>
            <?php }
        } ?>

        <section class="p202-panel mb-4" id="check">
            <div class="p202-panel__head"><h2 class="p202-panel__title">Check a SKILL.md</h2><span class="p202-panel__sub">after you change one</span></div>
            <div class="p202-panel__body">
                <?php if ($checkError !== '') { ?>
                <div class="alert alert-danger p202-flash" role="alert"><i class="bi bi-x-circle"></i><div class="p202-flash__body"><?php echo $e($checkError); ?></div></div>
                <?php } elseif ($checked === []) { ?>
                <div class="alert alert-success p202-flash" role="status"><i class="bi bi-check-circle"></i><div class="p202-flash__body">It follows the skill format.</div></div>
                <?php } elseif (is_array($checked)) { ?>
                <div class="alert alert-warning p202-flash" role="status"><i class="bi bi-exclamation-triangle"></i><div class="p202-flash__body">
                    <?php echo count($checked) === 1 ? 'One problem:' : count($checked) . ' problems:'; ?>
                    <ul class="mb-0"><?php foreach ($checked as $problem) {
                        ?><li><?php echo $e($problem); ?></li><?php
                                     } ?></ul>
                </div></div>
                <?php } ?>
                <details class="p202-disclosure"<?php echo ($checked !== null || $checkError !== '') ? ' open' : ''; ?>>
                    <summary>Paste a SKILL.md <span class="p202-disclosure__hint">name, description, fields and length</span></summary>
                    <div class="p202-disclosure__body">
                        <form method="post" action="<?php echo $e($link([])); ?>#check">
                            <?php echo p202_account_token_field(); ?>
                            <div class="mb-3">
                                <label class="form-label" for="check-text">SKILL.md</label>
                                <textarea class="form-control font-monospace" id="check-text" name="skill_md" rows="8"><?php echo $e($checkText); ?></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="check-folder">Folder it sits in</label>
                                <input class="form-control" id="check-folder" name="folder" value="<?php echo $e($checkFolder); ?>" placeholder="Optional, such as ad-account-audit">
                                <div class="form-text">The skill's name must match its folder.</div>
                            </div>
                            <button class="btn btn-secondary" type="submit">Check</button>
                        </form>
                    </div>
                </details>
            </div>
        </section>
    </div>
</div>
<?php template_bottom();
