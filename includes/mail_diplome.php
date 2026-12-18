<?php
/**
 * Module d'envoi d'e-mails officiels aux Alumni pour leurs attestations et diplômes — CSLMDB.
 */

require_once __DIR__ . '/config_mail.php';
require_once __DIR__ . '/SMTPMailer.php';
require_once __DIR__ . '/modules/diplomes.php';

if (!function_exists('cslmdb_construire_mail_diplomes_alumni')) {
    /**
     * Construit le sujet et le corps HTML de l'e-mail informant un Alumni
     * de la disponibilité de ses attestations et diplômes officiels.
     */
    function cslmdb_construire_mail_diplomes_alumni(array $alumni, array $distinctions) {
        $catalogue = cslmdb_catalogue_distinctions();
        $prenom = trim((string) ($alumni['prenom'] ?? ''));
        $nom = trim((string) ($alumni['nom'] ?? ''));
        $nomComplet = trim($prenom . ' ' . $nom) ?: 'Cher(e) Alumni';
        $safeNom = htmlspecialchars(html_entity_decode($nomComplet, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');

        $baseUrl = function_exists('cslmdb_base_url') ? rtrim(cslmdb_base_url(), '/') : 'https://cslmdb.vercel.app';
        $editToken = trim((string) ($alumni['edit_token'] ?? ''));
        $espaceUrl = $baseUrl . '/alumni-diplomes.php' . ($editToken !== '' ? ('?access_token=' . urlencode($editToken)) : '');
        $safeEspaceUrl = htmlspecialchars($espaceUrl, ENT_QUOTES, 'UTF-8');

        $lignesDocs = '';
        foreach ($distinctions as $d) {
            $type = $d['type_diplome'] ?? 'participation';
            $titre = $catalogue[$type]['titre'] ?? $type;
            $ref = $d['reference_numero'] ?? '';
            $docUrl = $baseUrl . '/diplome.php?token=' . urlencode((string) ($d['jeton_acces'] ?? '')) . ($editToken !== '' ? ('&access=' . urlencode($editToken)) : '');
            $lignesDocs .= "
                <tr>
                    <td style=\"padding:10px 12px;border-bottom:1px solid #e2e8f0;font-weight:700;color:#0b1d3a;\">" . htmlspecialchars($titre, ENT_QUOTES, 'UTF-8') . "</td>
                    <td style=\"padding:10px 12px;border-bottom:1px solid #e2e8f0;font-family:monospace;font-size:12px;color:#475569;\">" . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . "</td>
                    <td style=\"padding:10px 12px;border-bottom:1px solid #e2e8f0;text-align:right;\">
                        <a href=\"" . htmlspecialchars($docUrl, ENT_QUOTES, 'UTF-8') . "\" style=\"display:inline-block;background:#0b1d3a;color:#64ffda;text-decoration:none;padding:6px 12px;border-radius:6px;font-size:12px;font-weight:600;\">Ouvrir / PDF</a>
                    </td>
                </tr>
            ";
        }

        $nbDocs = count($distinctions);
        $subject = "Vos distinctions & attestations officielles sont disponibles | CSLMDB Alumni";

        $html = "<!DOCTYPE html>
<html lang=\"fr\">
<head>
<meta charset=\"UTF-8\">
<meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
<title>" . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . "</title>
</head>
<body style=\"margin:0;padding:0;background-color:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1e293b;\">
  <table role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"background-color:#f1f5f9;padding:24px 12px;\">
    <tr>
      <td align=\"center\">
        <table role=\"presentation\" width=\"620\" cellspacing=\"0\" cellpadding=\"0\" style=\"max-width:620px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;border:1px solid #cbd5e1;\">
          <tr>
            <td style=\"background:linear-gradient(135deg,#071428 0%,#0f294a 100%);padding:26px 28px;text-align:center;border-bottom:3px solid #d4af37;\">
              <div style=\"font-size:12px;letter-spacing:2px;text-transform:uppercase;color:#d4af37;font-weight:700;margin-bottom:6px;\">Club Scientifique • Lycée Maba Diakhou Ba</div>
              <h1 style=\"margin:0;font-size:21px;line-height:1.3;color:#ffffff;font-weight:700;\">Vos Attestations &amp; Diplômes Alumni</h1>
              <div style=\"margin-top:6px;font-size:12px;color:#94a3b8;\">Observer • Imaginer • Construire • Partager</div>
            </td>
          </tr>
          <tr>
            <td style=\"padding:28px;\">
              <p style=\"margin:0 0 14px 0;font-size:15px;line-height:1.6;\">Bonjour <strong>{$safeNom}</strong>,</p>
              <p style=\"margin:0 0 16px 0;font-size:15px;line-height:1.6;\">
                En reconnaissance de votre parcours et de votre contribution au sein du <strong>Club Scientifique du Lycée Maba Diakhou Ba (CSLMDB)</strong>, l'administration a le plaisir de mettre à votre disposition <strong>{$nbDocs} document(s) officiel(s)</strong> au format A4 paysage :
              </p>

              <table role=\"presentation\" width=\"100%\" cellspacing=\"0\" cellpadding=\"0\" style=\"border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;margin:18px 0;font-size:13px;\">
                <thead>
                  <tr style=\"background:#f8fafc;\">
                    <th align=\"left\" style=\"padding:10px 12px;border-bottom:1px solid #cbd5e1;color:#334155;\">Distinction</th>
                    <th align=\"left\" style=\"padding:10px 12px;border-bottom:1px solid #cbd5e1;color:#334155;\">Référence</th>
                    <th align=\"right\" style=\"padding:10px 12px;border-bottom:1px solid #cbd5e1;color:#334155;\">Accès</th>
                  </tr>
                </thead>
                <tbody>
                  {$lignesDocs}
                </tbody>
              </table>

              <div style=\"text-align:center;margin:26px 0 18px 0;\">
                <a href=\"{$safeEspaceUrl}\" style=\"display:inline-block;background:#0b1d3a;color:#64ffda;text-decoration:none;padding:13px 24px;border-radius:999px;font-weight:700;font-size:14px;border:1px solid #d4af37;\">
                  Accéder à mon espace &amp; tout télécharger (PDF / ZIP)
                </a>
              </div>

              <p style=\"margin:0;font-size:12.5px;line-height:1.5;color:#64748b;\">
                Ce lien personnel est strictement réservé à votre profil. Vous pouvez également retrouver vos documents à tout moment depuis votre espace membre si votre compte est relié.
              </p>
            </td>
          </tr>
          <tr>
            <td style=\"background:#f8fafc;padding:16px 24px;text-align:center;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;\">
              Club Scientifique du Lycée Maba Diakhou Ba — Nioro du Rip, Sénégal<br>
              Contact : " . htmlspecialchars(CLUB_CONTACT_EMAIL, ENT_QUOTES, 'UTF-8') . "
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>";

        return ['subject' => $subject, 'html' => $html];
    }
}

if (!function_exists('cslmdb_envoyer_mail_diplomes_alumni')) {
    /**
     * Envoie l'e-mail officiel des diplômes à un Alumni et met à jour `mail_envoye_at`.
     */
    function cslmdb_envoyer_mail_diplomes_alumni($mysqli, $alumni_id, $admin_id = null, $admin_nom = null) {
        cslmdb_assurer_schema_diplomes($mysqli);
        $aid = (int) $alumni_id;

        if (!defined('SMTP_USER') || !defined('SMTP_PASS') || trim((string) SMTP_USER) === '' || trim((string) SMTP_PASS) === '') {
            return ['ok' => false, 'error' => 'Configuration SMTP non renseignée (SMTP_USER / SMTP_PASS).'];
        }

        $stmtAl = $mysqli->prepare("SELECT * FROM alumni_profiles WHERE id = ? LIMIT 1");
        $stmtAl->bind_param("i", $aid);
        $stmtAl->execute();
        $alumni = $stmtAl->get_result()->fetch_assoc();
        $stmtAl->close();

        if (!$alumni) {
            return ['ok' => false, 'error' => 'Profil Alumni introuvable.'];
        }

        $email = trim((string) ($alumni['email'] ?? ''));
        if ($email === '' && !empty($alumni['membre_id'])) {
            $mid = (int) $alumni['membre_id'];
            $stmtM = $mysqli->prepare("SELECT email FROM membres WHERE id = ? LIMIT 1");
            $stmtM->bind_param("i", $mid);
            $stmtM->execute();
            if ($rm = $stmtM->get_result()->fetch_assoc()) {
                $email = trim((string) ($rm['email'] ?? ''));
            }
            $stmtM->close();
        }

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Aucune adresse e-mail valide pour cet Alumni.'];
        }

        // Garantir un edit_token pour le lien personnel sécurisé
        if (empty($alumni['edit_token'])) {
            $newTok = bin2hex(random_bytes(24));
            $stmtTk = $mysqli->prepare("UPDATE alumni_profiles SET edit_token = ? WHERE id = ?");
            $stmtTk->bind_param("si", $newTok, $aid);
            $stmtTk->execute();
            $stmtTk->close();
            $alumni['edit_token'] = $newTok;
        }

        $distinctions = cslmdb_lister_distinctions_alumni($mysqli, $aid, true);
        if (empty($distinctions)) {
            return ['ok' => false, 'error' => 'Aucun document PDF généré pour cet Alumni. Cliquez d\'abord sur « Générer les documents PDF ».'];
        }

        $contenu = cslmdb_construire_mail_diplomes_alumni($alumni, $distinctions);

        try {
            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $ok = $mailer->send($email, $contenu['subject'], $contenu['html'], [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);

            if ($ok) {
                $stmtUp = $mysqli->prepare("UPDATE alumni_distinctions SET mail_envoye_at = NOW() WHERE alumni_id = ? AND genere = 1");
                if ($stmtUp) {
                    $stmtUp->bind_param("i", $aid);
                    $stmtUp->execute();
                    $stmtUp->close();
                }
                cslmdb_journaliser_distinction($mysqli, $aid, 'all', 'mail_envoye', $admin_id, $admin_nom, 'E-mail envoyé à ' . $email . ' (' . count($distinctions) . ' document(s))');
                return ['ok' => true, 'error' => '', 'email' => $email, 'count' => count($distinctions)];
            }

            return ['ok' => false, 'error' => $mailer->getLastError() ?: 'Échec d\'envoi SMTP.'];
        } catch (Throwable $e) {
            error_log('CSLMDB mail diplomes alumni error: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('cslmdb_envoyer_lot_attestations_participation')) {
    /**
     * Envoie automatiquement l'Attestation de participation par e-mail à tous les Alumni validés
     * qui ne l'ont pas encore reçue (les autres distinctions restent sous distribution admin).
     */
    function cslmdb_envoyer_lot_attestations_participation($mysqli, $admin_id = null, $admin_nom = null) {
        cslmdb_synchroniser_attestations_tous_alumni($mysqli);

        if (!defined('SMTP_USER') || !defined('SMTP_PASS') || trim((string) SMTP_USER) === '' || trim((string) SMTP_PASS) === '') {
            return ['sent' => 0, 'failed' => 0, 'error' => 'Configuration SMTP non renseignée (SMTP_USER / SMTP_PASS).'];
        }

        $sql = "
            SELECT a.*, m.email AS membre_email,
                   d.id AS dist_id, d.type_diplome, d.reference_numero, d.jeton_acces, d.genere, d.mail_envoye_at
            FROM alumni_profiles a
            INNER JOIN alumni_distinctions d
              ON d.alumni_id = a.id AND d.type_diplome = 'participation'
            LEFT JOIN membres m ON m.id = a.membre_id
            WHERE a.statut = 'valide'
              AND d.genere = 1
              AND d.mail_envoye_at IS NULL
        ";
        $res = $mysqli->query($sql);
        $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

        $items = [];
        $metaByAid = [];
        foreach ($rows as $row) {
            $aid = (int) $row['id'];
            $email = trim((string) ($row['email'] ?? ''));
            if ($email === '') {
                $email = trim((string) ($row['membre_email'] ?? ''));
            }
            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            if (empty($row['edit_token'])) {
                $newTok = bin2hex(random_bytes(24));
                $stTk = $mysqli->prepare("UPDATE alumni_profiles SET edit_token = ? WHERE id = ?");
                if ($stTk) {
                    $stTk->bind_param("si", $newTok, $aid);
                    $stTk->execute();
                    $stTk->close();
                    $row['edit_token'] = $newTok;
                }
            }
            // Envoyer uniquement les documents déjà générés de cet Alumni (incluant obligatoirement participation)
            $docs = cslmdb_lister_distinctions_alumni($mysqli, $aid, true);
            if (empty($docs)) {
                continue;
            }
            $contenu = cslmdb_construire_mail_diplomes_alumni($row, $docs);
            $items[] = [
                'id'      => $aid,
                'to'      => $email,
                'subject' => $contenu['subject'],
                'message' => $contenu['html'],
            ];
            $metaByAid[$aid] = ['email' => $email, 'count' => count($docs)];
        }

        if (empty($items)) {
            return ['sent' => 0, 'failed' => 0, 'error' => 'Aucun Alumni validé en attente d\'e-mail avec une adresse valide.'];
        }

        try {
            $mailer = new SMTPMailer(SMTP_USER, SMTP_PASS);
            $batchRes = $mailer->sendPersonalizedBatch($items, [
                'From'     => SMTP_FROM . ' <' . SMTP_USER . '>',
                'Reply-To' => CLUB_CONTACT_EMAIL,
            ]);

            if (!empty($batchRes['sent_ids'])) {
                $stUp = $mysqli->prepare("UPDATE alumni_distinctions SET mail_envoye_at = NOW() WHERE alumni_id = ? AND genere = 1");
                foreach ($batchRes['sent_ids'] as $sid) {
                    $aid = (int) $sid;
                    if ($aid > 0 && $stUp) {
                        $stUp->bind_param("i", $aid);
                        $stUp->execute();
                        $info = $metaByAid[$aid] ?? ['email' => '', 'count' => 1];
                        cslmdb_journaliser_distinction($mysqli, $aid, 'participation', 'mail_envoye', $admin_id, $admin_nom, 'Envoi groupé attestation à ' . $info['email']);
                    }
                }
                if ($stUp) {
                    $stUp->close();
                }
            }

            return [
                'sent'   => (int) ($batchRes['sent'] ?? 0),
                'failed' => (int) ($batchRes['failed'] ?? 0),
                'error'  => (string) ($batchRes['error'] ?? ''),
            ];
        } catch (Throwable $e) {
            error_log('CSLMDB batch mail attestations error: ' . $e->getMessage());
            return ['sent' => 0, 'failed' => count($items), 'error' => $e->getMessage()];
        }
    }
}
