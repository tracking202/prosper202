<?php

declare(strict_types=1);

use Prosper202\Database\Connection;
use Prosper202\Ltv\MysqlOfferPoolRepository;
use Prosper202\Ltv\OfferPoolPolicy;

require_once dirname(__DIR__, 2) . '/202-config/connect.php';
require_once __DIR__ . '/_includes/setup_ui.php';
require_once __DIR__ . '/_includes/offer_decisions.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');
AUTH::require_permissions('access_to_setup_section');

$userId = (int) $_SESSION['user_id'];
$repo = new MysqlOfferPoolRepository(new Connection($db));
$settings = $repo->current($userId);
$draft = $settings['policy'] ?? OfferPoolPolicy::EMPTY;
$revision = $settings['revision'] ?? 0;
$catalog = $repo->catalog($userId);
$customer = (int) filter_var($_GET['customer'] ?? 0, FILTER_VALIDATE_INT);
$source = '';
$preview = null;
$error = '';
$saved = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AUTH::check_csrf_token()) {
        http_response_code(403);
        exit('Session expired. Reload Offer Pools to continue.');
    }
    $action = $_POST['action'] ?? '';
    try {
        $json = $_POST['policy'] ?? null;
        $version = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($json) || strlen($json) > OfferPoolPolicy::MAX_BYTES || $version === false || $version < 0) {
            throw new InvalidArgumentException('Invalid draft. Reload Offer Pools to continue.');
        }
        $input = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new InvalidArgumentException('Invalid offer pool settings.');
        }
        $revision = $version;
        $draft = OfferPoolPolicy::validate($input, $catalog);
        if ($action === 'preview') {
            $customer = (int) filter_var($_POST['customer'] ?? 0, FILTER_VALIDATE_INT);
            $source = is_string($_POST['pool'] ?? null) ? $_POST['pool'] : '';
            if ($customer <= 0 || ($source !== '' && !in_array($source, array_column($draft['pools'], 'id'), true))) {
                throw new InvalidArgumentException('Choose a valid customer and pool for this preview.');
            }
            $preview = $repo->decisions($userId, $customer, $draft, time(), $source === '' ? null : $source);
        } elseif ($action === 'save') {
            $revision = $repo->save($userId, $revision, $draft)['revision'];
            $saved = true;
        } else {
            throw new InvalidArgumentException('Choose Preview or Save.');
        }
    } catch (InvalidArgumentException | \Prosper202\Ltv\LtvConflictException | \Prosper202\Ltv\RecordNotFoundException $e) {
        $error = $e->getMessage();
    } catch (JsonException) {
        $error = 'The draft could not be read. Reload Offer Pools to continue.';
    }
}
template_top('Offer Pools');
?>
<div class="p202-page-header">
    <div class="p202-page-header__icon"><i class="bi bi-collection"></i></div>
    <div class="p202-page-header__text">
        <h1 class="p202-page-header__title">Offer Pools</h1>
        <p class="p202-page-header__desc">Choose which campaigns each business can recommend. Customer history and lifetime value stay together.</p>
    </div>
</div>
<form id="offer-pools" method="post" autocomplete="off">
    <?= p202_setup_token_field((string) ($_SESSION['token'] ?? '')) ?>
    <input type="hidden" name="revision" value="<?= $revision ?>">
    <input type="hidden" name="policy" value="<?= p202_setup_e(json_encode($draft, JSON_THROW_ON_ERROR)) ?>">
    <script type="application/json" id="pool-catalog"><?= json_encode($catalog, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) ?></script>
    <noscript>Enable JavaScript to edit offer pools.</noscript>
    <?php if ($error !== '') { ?>
        <div role="alert" class="alert alert-danger"><?= p202_setup_e($error) ?></div>
    <?php } elseif ($saved) { ?>
        <div role="status" class="alert alert-success">Offer pools saved. The new rules apply to the next recommendation.</div>
    <?php } ?>
    <?php if ($preview !== null) { ?>
        <section id="draft-result" class="p202-panel mb-3" aria-live="polite">
            <div class="p202-panel__body">
                <h2 class="h5">Draft preview for customer #<?= $customer ?></h2>
                <p class="text-secondary">No settings were saved and no impressions were recorded.</p>
                <?php p202_offer_decisions($preview); ?>
            </div>
        </section>
    <?php } ?>
    <div class="p202-panel mb-3"><div class="p202-panel__body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h2 class="h5 flex-grow-1 mb-0">Business pools</h2>
            <button type="button" class="btn btn-secondary btn-sm" id="add-pool">Add pool</button>
        </div>
        <p class="text-secondary">Each pool starts isolated. Allow a destination only when this business should recommend its offers. A reverse connection needs its own permission.</p>
        <div id="pool-list"></div>
    </div></div>
    <div class="p202-panel mb-3"><div class="p202-panel__body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h2 class="h5 flex-grow-1 mb-0">Campaign rules</h2>
            <button type="button" class="btn btn-secondary btn-sm" id="add-rule">Add rule</button>
        </div>
        <p class="text-secondary">Link a campaign to what it sells. Rules follow the campaign across pools. Use “Context only” for a signup page or other entry point that should never be promoted.</p>
        <div id="rule-list"></div>
    </div></div>
    <div class="p202-panel"><div class="p202-panel__body">
            <h2 class="h5">Test a customer</h2>
            <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
                <label>Customer ID<input type="number" class="form-control" min="1" name="customer" value="<?= $customer > 0 ? $customer : '' ?>"></label>
                <label>Source pool<select class="form-select" name="pool" data-selected="<?= p202_setup_e($source) ?>"></select></label>
                <button class="btn btn-secondary" name="action" value="preview" disabled>Preview draft</button>
            </div>
        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
            <span class="form-text" id="pool-status" aria-live="polite">
            <?= !$revision ? 'Saving turns on pool-only recommendations. Unassigned campaigns will be left out.' : 'Only eligible offers from saved pools can appear.' ?>
            </span>
            <button class="btn btn-primary" name="action" value="save" disabled>Save offer pools</button>
        </div>
    </div></div>
</form>
<script src="offer_pools.js?v=<?= filemtime(__DIR__ . '/offer_pools.js') ?>"></script>
<?php template_bottom(); ?>
