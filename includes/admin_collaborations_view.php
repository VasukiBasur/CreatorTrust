<?php
/**
 * CreatorTrust — Admin Collaboration Lifecycle Monitor (?tab=collaborations)
 * Displays the full Brand-Creator collaboration lifecycle, escrow references, and transaction inspection.
 */

$collabSearch = trim((string)($_GET['collab_search'] ?? ''));
$collabStage = strtoupper(trim((string)($_GET['collab_stage'] ?? '')));
$allCollabsPipeline = DemoDataService::getAdminCollaborationsPipeline([
    'search' => $collabSearch,
    'stage' => $collabStage,
]);
$allPipelineUnfiltered = ($collabSearch === '' && $collabStage === '')
    ? $allCollabsPipeline
    : DemoDataService::getAdminCollaborationsPipeline();

$stageCounts = [
    'INVITED' => 0,
    'AWAITING_DEPOSIT' => 0,
    'FUNDS_HELD' => 0,
    'CONTENT_SUBMITTED' => 0,
    'VERIFYING' => 0,
    'READY_FOR_RELEASE' => 0,
    'SETTLED' => 0,
];
foreach ($allPipelineUnfiltered as $cp) {
    $lc = $cp['lifecycle_stage'] ?? '';
    if (isset($stageCounts[$lc])) {
        $stageCounts[$lc]++;
    }
}
$collabPage = admPaginate($allCollabsPipeline, 'page', 12);
$stageStepNum = static function (string $lc): int {
    return match ($lc) {
        'INVITED' => 1,
        'AWAITING_DEPOSIT' => 2,
        'FUNDS_HELD' => 3,
        'CONTENT_SUBMITTED' => 4,
        'VERIFYING' => 5,
        'READY_FOR_RELEASE' => 6,
        'SETTLED' => 7,
        default => 0,
    };
};
?>
<div class="adm-module-banner">
    <div class="adm-module-banner-left">
        <div class="adm-doodle-badge" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
        </div>
        <div>
            <h2>Active Brand–Creator Collaborations</h2>
            <p>Full live collaboration lifecycle connecting Brand invitations, Creator acceptances, simulated escrow, verification, and payouts</p>
        </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
        <span class="adm-pill navy"><?= count($allPipelineUnfiltered) ?> Collaborations</span>
        <a href="<?= BASE_URL ?>/admin.php?tab=escrow" class="adm-btn adm-btn-outline adm-btn-sm">Escrow Ledger</a>
        <a href="<?= BASE_URL ?>/admin.php?tab=verification" class="adm-btn adm-btn-gold adm-btn-sm">Verification Monitor &rarr;</a>
    </div>
</div>

<!-- Lifecycle Pipeline Strip -->
<section class="adm-lifecycle-strip" aria-label="Collaboration Lifecycle Stages">
    <?php
        $stagePills = [
            'INVITED' => '1. Invitation Sent',
            'AWAITING_DEPOSIT' => '2. Awaiting Deposit',
            'FUNDS_HELD' => '3. Funds Held',
            'CONTENT_SUBMITTED' => '4. Content Submitted',
            'VERIFYING' => '5. Verifying',
            'READY_FOR_RELEASE' => '6. Ready For Release',
            'SETTLED' => '7. Settled',
        ];
        foreach ($stagePills as $sKey => $sTitle):
            $isAct = ($collabStage === $sKey);
    ?>
    <a href="<?= BASE_URL ?>/admin.php?tab=collaborations&amp;collab_stage=<?= $isAct ? '' : urlencode($sKey) ?>" class="adm-stage-chip <?= $isAct ? 'active' : '' ?>">
        <span class="adm-stage-chip-label"><?= htmlspecialchars($sTitle) ?></span>
        <strong class="adm-stage-chip-cnt"><?= (int)($stageCounts[$sKey] ?? 0) ?></strong>
    </a>
    <?php endforeach; ?>
</section>

<div class="adm-card">
    <form method="GET" action="" class="adm-filter-bar">
        <input type="hidden" name="tab" value="collaborations">
        <input type="text" name="collab_search" value="<?= htmlspecialchars($collabSearch) ?>" placeholder="Search by campaign, brand, creator, or escrow reference..." class="adm-input" style="flex:1;min-width:220px;">
        <select name="collab_stage" class="adm-select">
            <option value="">All Lifecycle Stages</option>
            <?php foreach ($stagePills as $sKey => $sTitle): ?>
                <option value="<?= $sKey ?>" <?= $collabStage === $sKey ? 'selected' : '' ?>><?= htmlspecialchars($sTitle) ?></option>
            <?php endforeach; ?>
            <option value="CANCELLED" <?= $collabStage === 'CANCELLED' ? 'selected' : '' ?>>Cancelled / Refunded</option>
        </select>
        <button type="submit" class="adm-btn adm-btn-gold adm-btn-sm">Filter</button>
        <?php if ($collabSearch !== '' || $collabStage !== ''): ?>
            <a href="<?= BASE_URL ?>/admin.php?tab=collaborations" class="adm-btn adm-btn-outline adm-btn-sm">Reset</a>
        <?php endif; ?>
    </form>

    <?php if (empty($collabPage['items'])): ?>
        <div class="adm-empty">
            <h3>No Collaborations Match Filter</h3>
            <p>Collaborations appear here automatically when a brand invites a creator or accepts an application.</p>
        </div>
    <?php else: ?>
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Brand Sponsor</th>
                    <th>Creator</th>
                    <th>Fixed Amount</th>
                    <th>Escrow Reference</th>
                    <th>Lifecycle Stage</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($collabPage['items'] as $cl):
                    $cId = (int)$cl['campaign_id'];
                    $lc = (string)($cl['lifecycle_stage'] ?? 'INVITED');
                    $lcLbl = (string)($cl['lifecycle_label'] ?? $lc);
                    $stepNo = $stageStepNum($lc);
                    $badgeCls = match ($lc) {
                        'SETTLED', 'READY_FOR_RELEASE' => 'green',
                        'FUNDS_HELD', 'CONTENT_SUBMITTED', 'VERIFYING' => 'navy',
                        'INVITED', 'AWAITING_DEPOSIT' => 'amber',
                        default => 'red',
                    };
                ?>
                <tr>
                    <td>
                        <strong style="color:var(--adm-navy);"><?= htmlspecialchars((string)$cl['campaign_title']) ?></strong>
                        <div style="font-size:0.74rem;color:var(--adm-muted);">
                            <?= htmlspecialchars(ucfirst((string)($cl['platform'] ?? 'Multi'))) ?> &bull; <?= htmlspecialchars((string)($cl['deliverable_type'] ?? 'Deliverable')) ?>
                        </div>
                    </td>
                    <td>
                        <div style="font-weight:600;"><?= htmlspecialchars((string)$cl['brand_name']) ?></div>
                    </td>
                    <td>
                        <?php if (!empty($cl['creator_name'])): ?>
                            <div style="font-weight:600;"><?= htmlspecialchars((string)$cl['creator_name']) ?></div>
                            <div style="font-size:0.73rem;color:var(--adm-muted);font-family:'JetBrains Mono',monospace;"><?= htmlspecialchars((string)($cl['creator_handle'] ?? '')) ?></div>
                        <?php else: ?>
                            <span style="color:var(--adm-muted);font-size:0.8rem;">Pending Selection</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-family:'JetBrains Mono',monospace;font-weight:700;"><?= formatINR((float)$cl['budget']) ?></td>
                    <td>
                        <?php if (!empty($cl['escrow_reference'])): ?>
                            <span style="font-family:'JetBrains Mono',monospace;font-size:0.76rem;font-weight:700;color:var(--adm-navy);"><?= htmlspecialchars((string)$cl['escrow_reference']) ?></span>
                            <div style="font-size:0.7rem;color:var(--adm-muted);"><?= htmlspecialchars((string)($cl['escrow_status'] ?? '')) ?></div>
                        <?php else: ?>
                            <span style="font-size:0.76rem;color:var(--adm-muted);">Not Deposited</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="adm-pill <?= $badgeCls ?>"><?= htmlspecialchars($lcLbl) ?></span>
                        <?php if ($stepNo > 0): ?>
                        <div style="font-size:0.69rem;color:var(--adm-muted);margin-top:4px;">Stage <?= $stepNo ?> of 7</div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="adm-btn adm-btn-navy adm-btn-xs" onclick="admOpenCollabInspect(<?= $cId ?>)">Inspect</button>
                            <a href="<?= BASE_URL ?>/campaigns/view.php?id=<?= $cId ?>" class="adm-btn adm-btn-outline adm-btn-xs">Campaign</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($collabPage['totalPages'] > 1): ?>
    <div class="adm-pagination">
        <span>Showing page <?= $collabPage['page'] ?> of <?= $collabPage['totalPages'] ?> (<?= $collabPage['total'] ?> collaborations)</span>
        <div class="adm-page-btns">
            <?php for ($p = 1; $p <= $collabPage['totalPages']; $p++): ?>
                <a href="<?= BASE_URL ?>/admin.php?tab=collaborations&amp;collab_stage=<?= urlencode($collabStage) ?>&amp;collab_search=<?= urlencode($collabSearch) ?>&amp;page=<?= $p ?>" class="adm-btn adm-btn-outline adm-btn-sm <?= $p === $collabPage['page'] ? 'active' : '' ?>"><?= $p ?></a>
            <?php endfor; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
