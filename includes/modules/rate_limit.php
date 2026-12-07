<?php
/**
 * Limitation de fréquence (rate-limiting) côté serveur basée sur TiDB/MySQL.
 * Fail-open contrôlé (logué sans bloquer tout le site en cas d'erreur transitoire).
 */

if (!function_exists('cslmdb_client_ip')) {
    function cslmdb_client_ip() {
        $ip = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
        if (strpos($ip, ',') !== false) {
            $ip = trim(explode(',', $ip)[0]);
        }
        return substr($ip !== '' ? $ip : '0.0.0.0', 0, 64);
    }
}

if (!function_exists('cslmdb_rate_limit_check')) {
    /**
     * Vérifie et incrémente le compteur de requêtes pour un couple (IP + identifiant éventuel, action).
     *
     * @return array ['ok' => bool, 'retry_after' => int]
     */
    function cslmdb_rate_limit_check($mysqli, $action, $extra = '', $max_hits = 10, $window_sec = 900) {
        if (!$mysqli) {
            return ['ok' => true, 'retry_after' => 0];
        }
        try {
            $action = substr((string) $action, 0, 50);
            $raw_key = cslmdb_client_ip() . '|' . strtolower(trim((string) $extra));
            $cle_hash = hash('sha256', $raw_key);
            $now = time();

            $stmt = $mysqli->prepare("SELECT id, hits, window_start, blocked_until FROM rate_limits WHERE cle_hash = ? AND action = ? LIMIT 1");
            $stmt->bind_param("ss", $cle_hash, $action);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($row) {
                if (!empty($row['blocked_until'])) {
                    $blocked_ts = strtotime($row['blocked_until']);
                    if ($blocked_ts !== false && $blocked_ts > $now) {
                        return ['ok' => false, 'retry_after' => max(1, $blocked_ts - $now)];
                    }
                }
                $win_ts = strtotime($row['window_start']) ?: 0;
                if (($now - $win_ts) > $window_sec) {
                    $stmtUpd = $mysqli->prepare("UPDATE rate_limits SET hits = 1, window_start = NOW(), blocked_until = NULL WHERE id = ?");
                    $rid = (int) $row['id'];
                    $stmtUpd->bind_param("i", $rid);
                    $stmtUpd->execute();
                    $stmtUpd->close();
                    return ['ok' => true, 'retry_after' => 0];
                }

                $new_hits = (int) $row['hits'] + 1;
                if ($new_hits > $max_hits) {
                    $blocked_dt = date('Y-m-d H:i:s', $now + $window_sec);
                    $stmtBlk = $mysqli->prepare("UPDATE rate_limits SET hits = ?, blocked_until = ? WHERE id = ?");
                    $rid = (int) $row['id'];
                    $stmtBlk->bind_param("isi", $new_hits, $blocked_dt, $rid);
                    $stmtBlk->execute();
                    $stmtBlk->close();
                    return ['ok' => false, 'retry_after' => $window_sec];
                }

                $stmtInc = $mysqli->prepare("UPDATE rate_limits SET hits = ? WHERE id = ?");
                $rid = (int) $row['id'];
                $stmtInc->bind_param("ii", $new_hits, $rid);
                $stmtInc->execute();
                $stmtInc->close();
                return ['ok' => true, 'retry_after' => 0];
            }

            $stmtIns = $mysqli->prepare("
                INSERT INTO rate_limits (cle_hash, action, hits, window_start, blocked_until)
                VALUES (?, ?, 1, NOW(), NULL)
                ON DUPLICATE KEY UPDATE hits = hits + 1
            ");
            $stmtIns->bind_param("ss", $cle_hash, $action);
            $stmtIns->execute();
            $stmtIns->close();
            return ['ok' => true, 'retry_after' => 0];
        } catch (Throwable $e) {
            error_log('CSLMDB rate_limit warning: ' . $e->getMessage());
            return ['ok' => true, 'retry_after' => 0];
        }
    }
}

if (!function_exists('cslmdb_rate_limit_reset')) {
    function cslmdb_rate_limit_reset($mysqli, $action, $extra = '') {
        if (!$mysqli) {
            return;
        }
        try {
            $action = substr((string) $action, 0, 50);
            $cle_hash = hash('sha256', cslmdb_client_ip() . '|' . strtolower(trim((string) $extra)));
            $stmt = $mysqli->prepare("DELETE FROM rate_limits WHERE cle_hash = ? AND action = ?");
            $stmt->bind_param("ss", $cle_hash, $action);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            error_log('CSLMDB rate_limit reset warning: ' . $e->getMessage());
        }
    }
}
