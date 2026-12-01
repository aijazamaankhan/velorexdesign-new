<?php
/**
 * Security Logging — Velorex Design
 *
 * Logs suspicious requests, failed logins, SQL injection attempts, XSS probes,
 * directory traversal and other attack patterns to a `security_logs` DB table.
 * The admin dashboard reads this table via security-logs.php.
 *
 * Usage:  require_once 'security-lib.php';
 *         sec_log($conn, 'login_failed', 'Bad password for admin@example.com');
 *         sec_check_request($conn);   // auto-detect common attack patterns
 */

if (!function_exists('sec_ensure_table')) {
    function sec_ensure_table($conn) {
        if (!$conn) return;
        $conn->query("CREATE TABLE IF NOT EXISTS security_logs (
            id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            event_type VARCHAR(50)  NOT NULL,
            severity   ENUM('low','medium','high','critical') NOT NULL DEFAULT 'medium',
            ip         VARCHAR(45)  NOT NULL,
            user_agent VARCHAR(500) NOT NULL DEFAULT '',
            uri        VARCHAR(2000) NOT NULL DEFAULT '',
            detail     TEXT,
            blocked    TINYINT(1)   NOT NULL DEFAULT 0,
            INDEX idx_created (created_at),
            INDEX idx_event   (event_type),
            INDEX idx_ip      (ip),
            INDEX idx_severity(severity)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('sec_log')) {
    function sec_log($conn, $eventType, $detail = '', $severity = 'medium', $blocked = false) {
        if (!$conn) return;
        static $ensured = false;
        if (!$ensured) { sec_ensure_table($conn); $ensured = true; }

        $ip = sec_client_ip();
        $ua = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
        $uri = substr(($_SERVER['REQUEST_URI'] ?? ''), 0, 2000);
        $detail = substr((string) $detail, 0, 5000);

        $stmt = $conn->prepare(
            'INSERT INTO security_logs (event_type, severity, ip, user_agent, uri, detail, blocked)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $b = $blocked ? 1 : 0;
        $stmt->bind_param('ssssssi', $eventType, $severity, $ip, $ua, $uri, $detail, $b);
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('sec_client_ip')) {
    function sec_client_ip() {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $h) {
            $v = $_SERVER[$h] ?? '';
            if ($v !== '') {
                $ip = trim(explode(',', $v)[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}

if (!function_exists('sec_check_request')) {
    /**
     * Scan the current request for common attack patterns.
     * Call early in any public-facing endpoint.
     */
    function sec_check_request($conn) {
        if (!$conn) return;

        $uri   = $_SERVER['REQUEST_URI'] ?? '';
        $qs    = $_SERVER['QUERY_STRING'] ?? '';
        $body  = file_get_contents('php://input') ?: '';
        $input = $uri . ' ' . $qs . ' ' . $body;

        // SQL injection patterns
        $sqlPatterns = [
            '/(\bunion\b\s+\bselect\b)/i',
            '/(\'|\"|;)\s*(DROP|ALTER|DELETE|UPDATE|INSERT)\b/i',
            '/(\bOR\b|\bAND\b)\s+\d+\s*=\s*\d+/i',
            '/\/\*.*\*\//s',
            '/\bSLEEP\s*\(\d+\)/i',
            '/\bBENCHMARK\s*\(/i',
            '/\bLOAD_FILE\s*\(/i',
            '/\bINTO\s+OUTFILE\b/i',
        ];
        foreach ($sqlPatterns as $p) {
            if (preg_match($p, $input)) {
                sec_log($conn, 'sqli_attempt', "Pattern: $p matched in request", 'critical', true);
                return;
            }
        }

        // XSS probes
        $xssPatterns = [
            '/<script[\s>]/i',
            '/javascript\s*:/i',
            '/on(error|load|click|mouseover)\s*=/i',
            '/<iframe[\s>]/i',
            '/<object[\s>]/i',
            '/<embed[\s>]/i',
            '/\balert\s*\(/i',
            '/\bdocument\.cookie\b/i',
        ];
        foreach ($xssPatterns as $p) {
            if (preg_match($p, $input)) {
                sec_log($conn, 'xss_attempt', "Pattern: $p matched in request", 'high', true);
                return;
            }
        }

        // Directory traversal
        if (preg_match('/\.\.(\/|\\\\)/', $input) || preg_match('/\/etc\/(passwd|shadow)/i', $input)) {
            sec_log($conn, 'traversal_attempt', 'Directory traversal detected', 'high', true);
            return;
        }

        // Known scanner / bot paths
        $scannerPaths = [
            '/wp-login.php', '/wp-admin', '/xmlrpc.php',
            '/phpmyadmin', '/pma/', '/adminer',
            '/.env', '/.git', '/config.php',
            '/shell.php', '/cmd.php', '/c99.php', '/r57.php',
            '/eval-stdin.php', '/vendor/phpunit',
        ];
        $lowerUri = strtolower($uri);
        foreach ($scannerPaths as $sp) {
            if (strpos($lowerUri, $sp) !== false) {
                sec_log($conn, 'scanner_probe', "Probe for: $sp", 'medium', true);
                return;
            }
        }

        // Excessively long query strings (overflow attempts)
        if (strlen($qs) > 4000) {
            sec_log($conn, 'overflow_attempt', 'Query string length: ' . strlen($qs), 'medium', true);
        }
    }
}

if (!function_exists('sec_log_login_failed')) {
    function sec_log_login_failed($conn, $identifier) {
        $masked = strlen($identifier) > 3
            ? substr($identifier, 0, 3) . str_repeat('*', min(strlen($identifier) - 3, 10))
            : '***';
        sec_log($conn, 'login_failed', "Failed login for: $masked", 'high');
    }
}

if (!function_exists('sec_log_login_success')) {
    function sec_log_login_success($conn, $identifier) {
        sec_log($conn, 'login_success', "Admin login: $identifier", 'low');
    }
}

if (!function_exists('sec_log_brute_force')) {
    function sec_log_brute_force($conn, $identifier) {
        sec_log($conn, 'brute_force', "Rate limit hit for: $identifier", 'critical', true);
    }
}
