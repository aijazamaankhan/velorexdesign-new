<?php
/**
 * Security Logs API — Admin only
 *
 * GET  ?action=summary   → counts by event type + severity for the last 7 days
 * GET  ?action=list      → paginated log entries (page, limit, type, severity, ip)
 * GET  ?action=stats     → hourly attack counts for the last 24h (chart data)
 * GET  ?action=blocked   → top blocked IPs in the last 7 days
 */
require_once 'db.php';
require_once 'security-lib.php';
session_start();

if (!admin_session_ok()) {
    sendResponse(['error' => 'Unauthorized'], 401);
}

sec_ensure_table($conn);

$action = $_GET['action'] ?? 'summary';

switch ($action) {

    case 'summary':
        $days = max(1, min(90, intval($_GET['days'] ?? 7)));
        $rows = $conn->query("
            SELECT event_type,
                   severity,
                   COUNT(*)        AS cnt,
                   SUM(blocked)    AS blocked_cnt,
                   COUNT(DISTINCT ip) AS unique_ips
            FROM   security_logs
            WHERE  created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)
            GROUP  BY event_type, severity
            ORDER  BY cnt DESC
        ");
        $summary = [];
        while ($r = $rows->fetch_assoc()) $summary[] = $r;

        $totalRow = $conn->query("
            SELECT COUNT(*) AS total,
                   SUM(blocked) AS total_blocked,
                   COUNT(DISTINCT ip) AS unique_ips
            FROM security_logs
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)
        ")->fetch_assoc();

        sendResponse([
            'days'     => $days,
            'total'    => (int) $totalRow['total'],
            'blocked'  => (int) $totalRow['total_blocked'],
            'uniqueIps'=> (int) $totalRow['unique_ips'],
            'breakdown'=> $summary
        ]);
        break;

    case 'list':
        $page     = max(1, intval($_GET['page'] ?? 1));
        $limit    = max(1, min(100, intval($_GET['limit'] ?? 50)));
        $offset   = ($page - 1) * $limit;
        $where    = ['1=1'];
        $params   = [];
        $types    = '';

        if (!empty($_GET['type'])) {
            $where[] = 'event_type = ?';
            $params[] = $_GET['type'];
            $types .= 's';
        }
        if (!empty($_GET['severity'])) {
            $where[] = 'severity = ?';
            $params[] = $_GET['severity'];
            $types .= 's';
        }
        if (!empty($_GET['ip'])) {
            $where[] = 'ip = ?';
            $params[] = $_GET['ip'];
            $types .= 's';
        }

        $wh = implode(' AND ', $where);
        $countStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM security_logs WHERE $wh");
        if ($params) $countStmt->bind_param($types, ...$params);
        $countStmt->execute();
        $total = (int) $countStmt->get_result()->fetch_assoc()['cnt'];
        $countStmt->close();

        $stmt = $conn->prepare("
            SELECT id, created_at, event_type, severity, ip, user_agent, uri, detail, blocked
            FROM   security_logs
            WHERE  $wh
            ORDER  BY created_at DESC
            LIMIT  $limit OFFSET $offset
        ");
        if ($params) $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result();
        $logs = [];
        while ($r = $rows->fetch_assoc()) $logs[] = $r;
        $stmt->close();

        sendResponse([
            'page'  => $page,
            'limit' => $limit,
            'total' => $total,
            'pages' => ceil($total / $limit),
            'logs'  => $logs
        ]);
        break;

    case 'stats':
        $hours = max(1, min(168, intval($_GET['hours'] ?? 24)));
        $rows = $conn->query("
            SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:00') AS hour,
                   COUNT(*) AS cnt,
                   SUM(blocked) AS blocked_cnt
            FROM   security_logs
            WHERE  created_at >= DATE_SUB(NOW(), INTERVAL $hours HOUR)
            GROUP  BY hour
            ORDER  BY hour ASC
        ");
        $stats = [];
        while ($r = $rows->fetch_assoc()) $stats[] = $r;
        sendResponse(['hours' => $hours, 'data' => $stats]);
        break;

    case 'blocked':
        $days = max(1, min(90, intval($_GET['days'] ?? 7)));
        $rows = $conn->query("
            SELECT ip,
                   COUNT(*) AS total_events,
                   SUM(blocked) AS blocked_count,
                   GROUP_CONCAT(DISTINCT event_type) AS event_types,
                   MAX(created_at) AS last_seen
            FROM   security_logs
            WHERE  created_at >= DATE_SUB(NOW(), INTERVAL $days DAY)
            GROUP  BY ip
            HAVING blocked_count > 0
            ORDER  BY blocked_count DESC
            LIMIT  50
        ");
        $ips = [];
        while ($r = $rows->fetch_assoc()) $ips[] = $r;
        sendResponse(['days' => $days, 'ips' => $ips]);
        break;

    default:
        sendResponse(['error' => 'Unknown action'], 400);
}
