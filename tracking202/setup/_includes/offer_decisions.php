<?php

declare(strict_types=1);

/** Shared by the saved customer profile and the read-only Setup preview. */
function p202_offer_decisions(array $decisions): void
{
    $escape = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if (!$decisions) {
        echo '<p class="text-secondary mb-0">No matching pool. Check the customer’s plan, products and recent visits.</p>';
        return;
    }
    foreach ($decisions as $decision) {
        $winner = $decision['offer'];
        ?>
        <section class="py-2 border-bottom text-break">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <strong><?= $escape($decision['name']) ?></strong>
                <span class="badge text-bg-secondary"><?= $escape(ucfirst($decision['mode'])) ?></span>
            </div>
            <?php if (!$winner) { ?>
                <p class="mb-1"><?= $decision['paused'] ? 'Pool paused' : 'No eligible next offer' ?></p>
            <?php } else {
                $why = $winner['why'];
                ?>
                <div class="fw-semibold"><?= $escape($winner['name']) ?>
                    <span class="text-secondary">#<?= (int) $winner['campaign_id'] ?></span>
                    <?php if ($why['destination'] !== $decision['pool']) { ?>
                        &rarr; <?= $escape($why['destination_name']) ?>
                    <?php } ?>
                </div>
                <div><?= $escape($why['reason']) ?></div>
                <p class="form-text mb-2">
                    <?= $escape(ucfirst($why['kind'])) ?> &middot;
                    <?= $why['confidence'] === 'curated' ? 'Curated' : $escape(ucfirst($why['confidence'])) . ' confidence' ?>
                    &middot; Score <?= number_format($why['score'], 3) ?>
                    &middot; Shown <?= (int) $why['shown'] ?> times in <?= (int) $why['days'] ?> days
                </p>
            <?php } ?>
            <?php foreach (['alternatives' => 'Other eligible offers', 'excluded' => 'Excluded offers'] as $key => $label) {
                if (!$decision[$key]) {
                    continue;
                }
                $shown = count($decision[$key]);
                $total = $decision[$key . '_total'] ?? $shown;
                ?>
                <details class="mb-1">
                    <summary><?= $label ?> (<?= $shown ?><?= $total > $shown ? ' of ' . (int) $total : '' ?>)</summary>
                    <?php if ($total > $shown) { ?>
                        <p>Preview this pool on its own in Setup &rarr; Offer Pools to see all entries.</p>
                    <?php } ?>
                    <ul class="mt-1 mb-2 ps-3">
                    <?php foreach ($decision[$key] as $row) { ?>
                        <li><?= $escape($row['name']) ?> #<?= (int) $row['campaign_id'] ?> &middot;
                            <?= $escape($row['reason'] ?? $row['why']['reason']) ?>
                            <?= isset($row['why']) ? ' · ' . number_format($row['why']['score'], 3) : '' ?>
                        </li>
                    <?php } ?>
                    </ul>
                </details>
            <?php } ?>
        </section>
        <?php
    }
}
