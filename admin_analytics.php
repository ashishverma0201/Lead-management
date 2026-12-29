<?php
require_once __DIR__ . "/admin_auth.php";
require_once __DIR__ . "/db.php";

$conn = db_connect();
$summary = $conn->query(
    "SELECT COUNT(*) AS total,
            COALESCE(SUM(created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY), 0) AS today_new,
            COALESCE(SUM(status IN ('New', 'Contacted', 'Qualified')), 0) AS pending_followups,
            COALESCE(SUM(status = 'Converted'), 0) AS converted
     FROM leads"
)->fetch_assoc();
$totalLeads = (int) $summary["total"];
$convertedLeads = (int) $summary["converted"];
$conversionRate = $totalLeads === 0 ? 0 : round(($convertedLeads / $totalLeads) * 100, 1);

$teamResult = $conn->query(
    "SELECT s.id, s.name, s.username,
            COUNT(l.id) AS assigned_count,
            COALESCE(SUM(l.status = 'Converted'), 0) AS converted_count,
            COALESCE(SUM(l.id IS NOT NULL AND l.status NOT IN ('Converted', 'Lost')), 0) AS pending_count
     FROM signup s
     LEFT JOIN leads l ON l.assigned_to = s.id
     WHERE s.role = 'user' AND s.is_verified = 1
     GROUP BY s.id, s.name, s.username
     ORDER BY converted_count DESC, assigned_count DESC, s.name ASC"
);
$teamRows = $teamResult->fetch_all(MYSQLI_ASSOC);
$teamResult->free();
$maxHandled = $teamRows ? max(array_map(static fn($row) => (int) $row["assigned_count"], $teamRows)) : 0;
$maxWon = $teamRows ? max(array_map(static fn($row) => (int) $row["converted_count"], $teamRows)) : 0;

$sourceResult = $conn->query(
    "SELECT source, COUNT(*) AS lead_count,
            COALESCE(SUM(status = 'Converted'), 0) AS won_count
     FROM leads
     GROUP BY source
     ORDER BY won_count DESC, lead_count DESC, source ASC"
);
$sourceRows = $sourceResult->fetch_all(MYSQLI_ASSOC);
$sourceResult->free();
$maxSourceLeads = $sourceRows ? max(array_map(static fn($row) => (int) $row["lead_count"], $sourceRows)) : 0;

function admin_analytics_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics &amp; Reporting | Speed Technolabs</title>
    <link rel="stylesheet" href="site.css?v=admin-dashboard-theme-20261229">
    <style>
        body.admin-dashboard { background: #f5f3ff; }
        .analytics-main { padding: 34px 0 64px; }
        .analytics-hero { display: flex; align-items: flex-end; justify-content: space-between; gap: 20px; margin-bottom: 25px; padding: 26px 30px; border: 1px solid #ddd6fe; border-radius: 18px; color: #fff; background: linear-gradient(120deg, #312e81, #6d28d9 62%, #a855f7); box-shadow: 0 16px 34px rgba(76, 29, 149, .16); }
        .analytics-hero h1 { margin: 5px 0 7px; color: #fff; font-size: clamp(2rem, 4vw, 2.7rem); }
        .analytics-hero p { margin: 0; color: #ede9fe; }
        .analytics-eyebrow { color: #c4b5fd; font-size: .74rem; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
        .analytics-hero .button { flex: 0 0 auto; color: #4c1d95; background: #fff; }
        .analytics-hero .button:hover { background: #ede9fe; }
        .analytics-group { display: flex; flex-direction: column; gap: 25px; padding: 24px; border: 1px solid #ddd6fe; border-radius: 20px; background: linear-gradient(145deg, #faf9ff, #f5f3ff); box-shadow: 0 12px 30px rgba(76, 29, 149, .07); }
        .analytics-group-heading { margin-bottom: -12px; }
        .analytics-group-heading h2 { margin: 4px 0; color: #312e81; font-size: 1.8rem; }
        .analytics-group-heading p { margin: 0; color: #64748b; }
        .analytics-subsection h3 { margin: 0 0 5px; color: #4c1d95; font-size: 1.25rem; }
        .analytics-subsection > p { margin: 0 0 12px; color: #64748b; }
        .kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
        .kpi { position: relative; overflow: hidden; min-height: 120px; padding: 21px; border: 1px solid #e7e5f4; border-top: 4px solid var(--kpi-color); border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        .kpi::after { position: absolute; right: -18px; bottom: -34px; width: 96px; height: 96px; border-radius: 50%; background: var(--kpi-tint); content: ""; }
        .kpi-total { --kpi-color: #0891b2; --kpi-tint: #cffafe; }
        .kpi-today { --kpi-color: #d97706; --kpi-tint: #fef3c7; }
        .kpi-pending { --kpi-color: #2563eb; --kpi-tint: #dbeafe; }
        .kpi-rate { --kpi-color: #7c3aed; --kpi-tint: #ede9fe; }
        .kpi-label { color: #64748b; font-size: .88rem; font-weight: 700; }
        .kpi-value { position: relative; z-index: 1; margin-top: 8px; color: #1e1b4b; font-size: 2.05rem; font-weight: 800; line-height: 1.1; }
        .panel { overflow-x: auto; padding: 0; border: 1px solid #e7e5f4; border-radius: 14px; background: #fff; box-shadow: 0 8px 22px rgba(49, 46, 129, .055); }
        table { width: 100%; border-collapse: collapse; background: #fff; }
        th, td { padding: 13px 14px; border-bottom: 1px solid #edeaf6; text-align: left; vertical-align: middle; }
        th { color: #4c1d95; background: #f5f3ff; font-size: .8rem; white-space: nowrap; }
        .leaderboard-table tr.leaderboard-top { background: #fffbeb; }
        .rank-badge { display: inline-grid; width: 34px; height: 34px; place-items: center; border: 1px solid #ddd6fe; border-radius: 50%; color: #5b21b6; background: #ede9fe; font-weight: 800; }
        .leaderboard-top .rank-badge { border-color: #fcd34d; color: #92400e; background: #fef3c7; }
        .leaderboard-metric { min-width: 120px; }
        .leaderboard-count { display: block; margin-bottom: 5px; color: #312e81; font-weight: 800; }
        .leaderboard-track,.source-chart-track { height: 8px; overflow: hidden; border-radius: 999px; background: #e9e7f2; }
        .leaderboard-track span,.source-chart-track span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #22d3ee, #4f46e5); }
        .leaderboard-metric.won .leaderboard-track span,.source-chart-metric.won .source-chart-track span { background: linear-gradient(90deg, #6ee7b7, #059669); }
        .leaderboard-rate,.source-conversion { color: #6d28d9; font-weight: 800; white-space: nowrap; }
        .empty-state { padding: 24px; color: #64748b; text-align: center; }
        .source-chart-panel { display: grid; gap: 16px; padding: 20px; }
        .source-chart-legend { display: flex; gap: 18px; flex-wrap: wrap; color: #64748b; font-size: .86rem; }
        .source-legend-key { display: inline-flex; align-items: center; gap: 7px; }
        .source-legend-dot { width: 10px; height: 10px; border-radius: 50%; background: #6366f1; }
        .source-legend-dot.won { background: #10b981; }
        .source-chart-row { display: grid; grid-template-columns: minmax(125px, .8fr) minmax(150px, 1.2fr) minmax(150px, 1.2fr) 70px; align-items: center; gap: 14px; padding: 12px 0; border-bottom: 1px solid #edeaf6; }
        .source-chart-row:last-child { border-bottom: 0; }
        .source-chart-name { color: #312e81; font-weight: 800; }
        .source-chart-metric { display: grid; gap: 6px; color: #64748b; font-size: .8rem; }
        .source-chart-metric strong { color: #312e81; }
        .source-chart-track span { background: linear-gradient(90deg, #818cf8, #4f46e5); }
        .source-conversion { font-size: 1rem; text-align: right; }
        @media(max-width:900px) { .kpis { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media(max-width:700px) { .source-chart-row { grid-template-columns: 1fr 1fr; gap: 10px 14px; } .source-chart-name { grid-column: 1; } .source-conversion { grid-column: 2; grid-row: 1; } }
        @media(max-width:600px) { .analytics-hero { align-items: flex-start; flex-direction: column; padding: 22px; } .analytics-group { padding: 17px; } .kpis { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="admin-layout admin-dashboard">
<?php require __DIR__ . "/admin_nav.php"; ?>
<main class="wrap analytics-main">
    <header class="analytics-hero">
        <div>
            <div class="analytics-eyebrow">Business insights</div>
            <h1>Analytics &amp; Reporting</h1>
            <p>Lead activity, employee results, and source conversions.</p>
        </div>
        <a class="button" href="add_lead.php">+ Add Lead</a>
    </header>

    <section class="analytics-group">
        <div class="analytics-group-heading">
            <div class="analytics-eyebrow">Performance report</div>
            <h2>Company Overview</h2>
            <p>Track new leads, follow-up workload, wins, and lead sources.</p>
        </div>

        <section class="analytics-subsection" aria-labelledby="kpi-title">
            <h3 id="kpi-title">KPI Summary</h3>
            <div class="kpis">
                <article class="kpi kpi-total"><div class="kpi-label">Total Leads</div><div class="kpi-value"><?= $totalLeads ?></div></article>
                <article class="kpi kpi-today"><div class="kpi-label">Today's New Leads</div><div class="kpi-value"><?= (int) $summary["today_new"] ?></div></article>
                <article class="kpi kpi-pending"><div class="kpi-label">Pending Follow-ups</div><div class="kpi-value"><?= (int) $summary["pending_followups"] ?></div></article>
                <article class="kpi kpi-rate"><div class="kpi-label">Conversion Rate</div><div class="kpi-value"><?= $conversionRate ?>%</div></article>
            </div>
        </section>

        <section class="analytics-subsection" aria-labelledby="leaderboard-title">
            <h3 id="leaderboard-title">Employee Performance Leaderboard</h3>
            <p>Ranked by Won leads, then total assigned leads.</p>
            <div class="panel">
                <table class="leaderboard-table">
                    <thead><tr><th>Rank</th><th>Employee</th><th>Leads Handled</th><th>Won</th><th>Win Rate</th><th>Pending</th></tr></thead>
                    <tbody>
                    <?php if (!$teamRows): ?>
                        <tr><td class="empty-state" colspan="6">No employees are available yet.</td></tr>
                    <?php else: foreach ($teamRows as $index => $employee): ?>
                        <?php
                        $handledCount = (int) $employee["assigned_count"];
                        $wonCount = (int) $employee["converted_count"];
                        $winRate = $handledCount === 0 ? 0 : round(($wonCount / $handledCount) * 100, 1);
                        $handledWidth = $maxHandled === 0 ? 0 : round(($handledCount / $maxHandled) * 100);
                        $wonWidth = $maxWon === 0 ? 0 : round(($wonCount / $maxWon) * 100);
                        ?>
                        <tr class="<?= $index === 0 ? "leaderboard-top" : "" ?>">
                            <td><span class="rank-badge">#<?= $index + 1 ?></span></td>
                            <td><strong><?= admin_analytics_h($employee["name"]) ?></strong><br><span class="muted"><?= admin_analytics_h($employee["username"]) ?></span></td>
                            <td><div class="leaderboard-metric"><span class="leaderboard-count"><?= $handledCount ?></span><div class="leaderboard-track"><span style="width: <?= $handledWidth ?>%"></span></div></div></td>
                            <td><div class="leaderboard-metric won"><span class="leaderboard-count"><?= $wonCount ?></span><div class="leaderboard-track"><span style="width: <?= $wonWidth ?>%"></span></div></div></td>
                            <td><span class="leaderboard-rate"><?= $winRate ?>%</span></td>
                            <td><?= (int) $employee["pending_count"] ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="analytics-subsection" aria-labelledby="source-title">
            <h3 id="source-title">Source-Wise ROI Chart</h3>
            <p>Compare total leads and Won conversions by source. Source spend is not tracked yet.</p>
            <div class="panel source-chart-panel">
                <div class="source-chart-legend" aria-label="Chart legend">
                    <span class="source-legend-key"><i class="source-legend-dot"></i>Total leads</span>
                    <span class="source-legend-key"><i class="source-legend-dot won"></i>Won leads</span>
                </div>
                <?php if (!$sourceRows): ?>
                    <p class="muted">No source data is available yet.</p>
                <?php else: foreach ($sourceRows as $sourceRow): ?>
                    <?php
                    $sourceLeadCount = (int) $sourceRow["lead_count"];
                    $sourceWonCount = (int) $sourceRow["won_count"];
                    $sourceRate = $sourceLeadCount === 0 ? 0 : round(($sourceWonCount / $sourceLeadCount) * 100, 1);
                    $sourceTotalWidth = $maxSourceLeads === 0 ? 0 : round(($sourceLeadCount / $maxSourceLeads) * 100);
                    $sourceWonWidth = $maxSourceLeads === 0 ? 0 : round(($sourceWonCount / $maxSourceLeads) * 100);
                    ?>
                    <div class="source-chart-row">
                        <strong class="source-chart-name"><?= admin_analytics_h($sourceRow["source"]) ?></strong>
                        <div class="source-chart-metric"><span>Total leads <strong><?= $sourceLeadCount ?></strong></span><div class="source-chart-track"><span style="width: <?= $sourceTotalWidth ?>%"></span></div></div>
                        <div class="source-chart-metric won"><span>Won leads <strong><?= $sourceWonCount ?></strong></span><div class="source-chart-track"><span style="width: <?= $sourceWonWidth ?>%"></span></div></div>
                        <strong class="source-conversion"><?= $sourceRate ?>%</strong>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </section>
    </section>
</main>
</body>
</html>
