<?php
/**
 * Module central des notifications internes CSLMDB.
 * Web Push reste strictement conditionnel à la configuration VAPID sur Vercel.
 */

if (!function_exists('cslmdb_web_push_est_configure')) {
    function cslmdb_web_push_est_configure() {
        $pub  = trim((string) (getenv('VAPID_PUBLIC_KEY') ?: ''));
        $priv = trim((string) (getenv('VAPID_PRIVATE_KEY') ?: ''));
        return ($pub !== '' && $priv !== '');
    }
}

if (!function_exists('cslmdb_notifier')) {
    /**
     * Crée une notification interne pour un membre ou un admin (si ses préférences l'autorisent).
     */
    function cslmdb_notifier($mysqli, $dest_type, $dest_id, $categorie, $titre, $message, $lien = '') {
        if (!$mysqli || (int) $dest_id <= 0) {
            return false;
        }
        $dest_type = ($dest_type === 'admin') ? 'admin' : 'membre';
        $dest_id   = (int) $dest_id;
        try {
            if ($dest_type === 'membre') {
                $stmtPref = $mysqli->prepare("SELECT COALESCE(notif_internes, 1) AS n FROM membres WHERE id = ? LIMIT 1");
                $stmtPref->bind_param("i", $dest_id);
                $stmtPref->execute();
                $rowP = $stmtPref->get_result()->fetch_assoc();
                $stmtPref->close();
                if ($rowP && (int) $rowP['n'] === 0) {
                    return false;
                }
            }

            $cat   = substr((string) $categorie, 0, 40);
            $titre = mb_substr(trim((string) $titre), 0, 160, 'UTF-8');
            $msg   = trim((string) $message);
            $lien  = ($lien !== '') ? substr((string) $lien, 0, 255) : null;

            $stmt = $mysqli->prepare("
                INSERT INTO notifications (destinataire_type, destinataire_id, categorie, titre, message, lien, lu, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 0, NOW())
            ");
            $stmt->bind_param("sissss", $dest_type, $dest_id, $cat, $titre, $msg, $lien);
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            error_log('CSLMDB cslmdb_notifier warning: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('cslmdb_notifier_admins_par_permission')) {
    function cslmdb_notifier_admins_par_permission($mysqli, $permission, $categorie, $titre, $message, $lien = '') {
        if (!$mysqli) {
            return;
        }
        try {
            $res = $mysqli->query("SELECT id, role_admin FROM admins WHERE COALESCE(actif, 1) = 1");
            if (!$res) {
                return;
            }
            while ($adm = $res->fetch_assoc()) {
                if (function_exists('cslmdb_role_a_permission')) {
                    if (cslmdb_role_a_permission((string) ($adm['role_admin'] ?? 'super_admin'), $permission)) {
                        cslmdb_notifier($mysqli, 'admin', (int) $adm['id'], $categorie, $titre, $message, $lien);
                    }
                } else {
                    cslmdb_notifier($mysqli, 'admin', (int) $adm['id'], $categorie, $titre, $message, $lien);
                }
            }
        } catch (Throwable $e) {
            error_log('CSLMDB notifier admins warning: ' . $e->getMessage());
        }
    }
}

if (!function_exists('cslmdb_compter_notifications_non_lues')) {
    function cslmdb_compter_notifications_non_lues($mysqli, $dest_type, $dest_id) {
        if (!$mysqli || (int) $dest_id <= 0) {
            return 0;
        }
        $dest_type = ($dest_type === 'admin') ? 'admin' : 'membre';
        $dest_id   = (int) $dest_id;
        try {
            $stmt = $mysqli->prepare("SELECT COUNT(*) FROM notifications WHERE destinataire_type = ? AND destinataire_id = ? AND lu = 0");
            $stmt->bind_param("si", $dest_type, $dest_id);
            $stmt->execute();
            $cnt = (int) $stmt->get_result()->fetch_row()[0];
            $stmt->close();
            return $cnt;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('cslmdb_lister_notifications')) {
    function cslmdb_lister_notifications($mysqli, $dest_type, $dest_id, $limit = 30) {
        if (!$mysqli || (int) $dest_id <= 0) {
            return [];
        }
        $dest_type = ($dest_type === 'admin') ? 'admin' : 'membre';
        $dest_id   = (int) $dest_id;
        $limit     = max(1, min(100, (int) $limit));
        try {
            $stmt = $mysqli->prepare("
                SELECT id, categorie, titre, message, lien, lu, created_at
                FROM notifications
                WHERE destinataire_type = ? AND destinataire_id = ?
                ORDER BY lu ASC, created_at DESC
                LIMIT ?
            ");
            $stmt->bind_param("sii", $dest_type, $dest_id, $limit);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            return $rows;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('cslmdb_marquer_notifications_lues')) {
    function cslmdb_marquer_notifications_lues($mysqli, $dest_type, $dest_id, $notif_id = null) {
        if (!$mysqli || (int) $dest_id <= 0) {
            return false;
        }
        $dest_type = ($dest_type === 'admin') ? 'admin' : 'membre';
        $dest_id   = (int) $dest_id;
        try {
            if ($notif_id !== null && (int) $notif_id > 0) {
                $nid = (int) $notif_id;
                $stmt = $mysqli->prepare("UPDATE notifications SET lu = 1 WHERE id = ? AND destinataire_type = ? AND destinataire_id = ?");
                $stmt->bind_param("isi", $nid, $dest_type, $dest_id);
            } else {
                $stmt = $mysqli->prepare("UPDATE notifications SET lu = 1 WHERE destinataire_type = ? AND destinataire_id = ? AND lu = 0");
                $stmt->bind_param("si", $dest_type, $dest_id);
            }
            $ok = $stmt->execute();
            $stmt->close();
            return $ok;
        } catch (Throwable $e) {
            return false;
        }
    }
}
