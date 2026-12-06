<?php
/**
 * Audit Log Viewer Partial
 * Displays system-wide or branch-scoped activity logs with detail inspector modal.
 */
$auditLogs = $audit_logs ?? [];
$auditFilters = $audit_filters ?? [];
$auditOpts = $audit_filter_options ?? [];
$auditModules = $auditOpts['modules'] ?? [];
$auditActions = $auditOpts['actions'] ?? [];
$auditPage = max(1, (int)($audit_current_page ?? 1));
$auditTotalPages = max(1, (int)($audit_pages ?? 1));
$auditTotalCount = (int)($audit_total ?? count($auditLogs));

$exportParams = array_filter([
    'section'   => 'audit_log',
    'export'    => 'audit_csv',
    'audit_mod' => $auditFilters['module'] ?? '',
    'audit_act' => $auditFilters['action'] ?? '',
    'audit_usr' => $auditFilters['user'] ?? '',
    'date_from' => $auditFilters['date_from'] ?? '',
    'date_to'   => $auditFilters['date_to'] ?? '',
], static fn($v) => $v !== '');
$auditExportUrl = 'dashboard.php?' . http_build_query($exportParams);
?>

<div class="workspace" style="display: flex; flex-direction: column; gap: 14px;">
    <div class="workspace-header page-header-bar" style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border); padding-bottom: 8px; flex-wrap: wrap; gap: 10px;">
        <div style="display: flex; align-items: center; gap: 12px;">
            <div class="page-header-icon" style="width: 38px; height: 38px; border-radius: 9px; background: rgba(201,168,76,0.14); color: var(--accent); display: flex; align-items: center; justify-content: center; font-size: 17px; flex-shrink: 0;">
                <i class="fa-solid fa-clipboard-list"></i>
            </div>
            <div>
                <h1 class="page-title" style="font-size: var(--font-page-title, 20px); font-weight: 700; color: var(--text); margin: 0;">Audit Log</h1>
                <p class="page-subtitle" style="font-size: var(--font-page-subtitle, 14px); color: var(--text2); margin: 3px 0 0 0;">Chronological security and record-change trail (<?php echo number_format($auditTotalCount); ?> entries)</p>
            </div>
        </div>
        <a href="<?php echo htmlspecialchars($auditExportUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary btn-sm" style="text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
            <i class="fa-solid fa-file-csv"></i> Export CSV
        </a>
    </div>

    <form method="GET" action="dashboard.php" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; background: var(--surface, var(--panel-bg)); border: 1px solid var(--border); border-radius: 10px; padding: 12px;">
        <input type="hidden" name="section" value="audit_log">
        <div style="flex: 1 1 160px;">
            <label style="display:block; font-size:11px; font-weight:600; color:var(--text2); margin-bottom:4px;">User / Actor</label>
            <input type="text" name="audit_usr" value="<?php echo htmlspecialchars((string)($auditFilters['user'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Name or ID..." style="width:100%; padding:6px 10px; border:1px solid var(--border); border-radius:6px; background:var(--bg2); color:var(--text); font-size:12.5px;">
        </div>
        <div style="flex: 1 1 140px;">
            <label style="display:block; font-size:11px; font-weight:600; color:var(--text2); margin-bottom:4px;">Module</label>
            <select name="audit_mod" style="width:100%; padding:6px 10px; border:1px solid var(--border); border-radius:6px; background:var(--bg2); color:var(--text); font-size:12.5px;">
                <option value="">All Modules</option>
                <?php foreach ($auditModules as $m): ?>
                <option value="<?php echo htmlspecialchars($m, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (($auditFilters['module'] ?? '') === $m) ? 'selected' : ''; ?>><?php echo htmlspecialchars($m, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex: 1 1 130px;">
            <label style="display:block; font-size:11px; font-weight:600; color:var(--text2); margin-bottom:4px;">Action</label>
            <select name="audit_act" style="width:100%; padding:6px 10px; border:1px solid var(--border); border-radius:6px; background:var(--bg2); color:var(--text); font-size:12.5px;">
                <option value="">All Actions</option>
                <?php foreach ($auditActions as $actOpt): ?>
                <option value="<?php echo htmlspecialchars($actOpt, ENT_QUOTES, 'UTF-8'); ?>" <?php echo (($auditFilters['action'] ?? '') === $actOpt) ? 'selected' : ''; ?>><?php echo htmlspecialchars($actOpt, ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex: 0 1 140px;">
            <label style="display:block; font-size:11px; font-weight:600; color:var(--text2); margin-bottom:4px;">From Date</label>
            <input type="date" name="date_from" value="<?php echo htmlspecialchars((string)($auditFilters['date_from'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" style="width:100%; padding:6px 10px; border:1px solid var(--border); border-radius:6px; background:var(--bg2); color:var(--text); font-size:12.5px;">
        </div>
        <div style="flex: 0 1 140px;">
            <label style="display:block; font-size:11px; font-weight:600; color:var(--text2); margin-bottom:4px;">To Date</label>
            <input type="date" name="date_to" value="<?php echo htmlspecialchars((string)($auditFilters['date_to'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" style="width:100%; padding:6px 10px; border:1px solid var(--border); border-radius:6px; background:var(--bg2); color:var(--text); font-size:12.5px;">
        </div>
        <div style="display:flex; gap:6px;">
            <button type="submit" class="btn btn-primary btn-sm" style="height: 32px; padding: 0 14px;">Filter</button>
            <a href="dashboard.php?section=audit_log" class="btn btn-ghost btn-sm" style="height: 32px; padding: 0 12px; display:inline-flex; align-items:center; text-decoration:none; border:1px solid var(--border);">Reset</a>
        </div>
    </form>

    <div class="card" style="overflow-x: auto; border: 1px solid var(--border); border-radius: 10px;">
        <?php if (empty($auditLogs)): ?>
            <div style="padding: 36px 20px; text-align: center; color: var(--text2); font-size: 13px;">
                <i class="fa-solid fa-clipboard-check" style="font-size: 28px; opacity: 0.45; margin-bottom: 8px; display: block;"></i>
                No audit entries match your current filter.
            </div>
        <?php else: ?>
            <table style="width: 100%; border-collapse: collapse; font-size: 12.5px;">
                <thead>
                    <tr style="background: var(--bg3); border-bottom: 1px solid var(--border); text-align: left;">
                        <th style="padding: 10px 12px;">Timestamp</th>
                        <th style="padding: 10px 12px;">Action</th>
                        <th style="padding: 10px 12px;">Module</th>
                        <th style="padding: 10px 12px;">Actor</th>
                        <th style="padding: 10px 12px;">Description</th>
                        <th style="padding: 10px 12px; text-align:center;">Inspect</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditLogs as $logRow): ?>
                    <tr style="border-bottom: 1px solid var(--border);">
                        <td style="padding: 9px 12px; white-space: nowrap; color: var(--text2); font-size: 11.5px;"><?php echo htmlspecialchars((string)($logRow['created_at'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td style="padding: 9px 12px;"><span class="badge" style="font-size:11px;"><?php echo htmlspecialchars((string)($logRow['action'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span></td>
                        <td style="padding: 9px 12px; font-weight:600;"><?php echo htmlspecialchars((string)($logRow['module'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td style="padding: 9px 12px;">
                            <div style="font-weight:600;"><?php echo htmlspecialchars((string)($logRow['performed_by_name'] ?? 'System'), ENT_QUOTES, 'UTF-8'); ?></div>
                            <div style="font-size:11px; color:var(--text2);"><?php echo htmlspecialchars((string)($logRow['performed_by_role'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></div>
                        </td>
                        <td style="padding: 9px 12px; max-width: 420px; word-break: break-word;"><?php echo htmlspecialchars((string)($logRow['target_description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td style="padding: 9px 12px; text-align:center;">
                            <button type="button" class="btn btn-ghost btn-sm"
                                    onclick="openAuditDetail(JSON.parse(this.getAttribute('data-log')))"
                                    data-log="<?php echo htmlspecialchars(json_encode($logRow, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                                    title="Inspect Diff">
                                <i class="fa-solid fa-eye"></i>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <?php if ($auditTotalPages > 1):
        $pgBase = 'dashboard.php?' . http_build_query(array_filter([
            'section'   => 'audit_log',
            'audit_mod' => $auditFilters['module'] ?? '',
            'audit_act' => $auditFilters['action'] ?? '',
            'audit_usr' => $auditFilters['user'] ?? '',
            'date_from' => $auditFilters['date_from'] ?? '',
            'date_to'   => $auditFilters['date_to'] ?? '',
        ], static fn($v) => $v !== ''));
    ?>
    <div style="display:flex; justify-content:center; align-items:center; gap:8px;">
        <?php if ($auditPage > 1): ?>
            <a class="btn btn-ghost btn-sm" href="<?php echo htmlspecialchars($pgBase . '&audit_page=' . ($auditPage - 1), ENT_QUOTES, 'UTF-8'); ?>">Prev</a>
        <?php endif; ?>
        <span style="font-size:12px; color:var(--text2);">Page <?php echo $auditPage; ?> of <?php echo $auditTotalPages; ?></span>
        <?php if ($auditPage < $auditTotalPages): ?>
            <a class="btn btn-ghost btn-sm" href="<?php echo htmlspecialchars($pgBase . '&audit_page=' . ($auditPage + 1), ENT_QUOTES, 'UTF-8'); ?>">Next</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
